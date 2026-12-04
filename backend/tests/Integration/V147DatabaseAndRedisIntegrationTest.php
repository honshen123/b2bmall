<?php

declare(strict_types=1);

namespace tests\Integration;

use app\common\service\RedisDistributedLock;
use app\integration\Jushuitan\Client\JushuitanOpenApiClient;
use app\integration\Jushuitan\Client\JushuitanRateLimiter;
use app\integration\Jushuitan\Client\JushuitanSigner;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use app\integration\Jushuitan\Mapper\JushuitanOrderMapper;
use app\integration\Jushuitan\Mapper\JushuitanOutboundMapper;
use app\integration\Jushuitan\Repository\JushuitanIntegrationRepository;
use app\integration\Jushuitan\Repository\JushuitanSyncTaskRepository;
use app\integration\Jushuitan\Service\JushuitanInventoryService;
use app\integration\Jushuitan\Service\JushuitanOrderService;
use app\integration\Jushuitan\Service\JushuitanOutboundService;
use app\service\stock\StockService;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use think\facade\Db;

/**
 * V14.7 真实 MySQL 8 + Redis 7 生产级验收集成测试
 * 严格覆盖任务清单全部 18 项核心场景中的后端与数据库/Redis 集成项：
 * 1. RUNNING 任务未超时，第二个 Worker 不得重复推单；
 * 2. RUNNING 任务过期后必须先转 TIMEOUT_VERIFY 并查 ERP；
 * 3. 查单 FOUND 回写 o_id 标记 SUCCESS，不得重复上传；
 * 4. 查单 NOT_FOUND_CONFIRMED 使用原始固定 so_id 重推成功；
 * 5. 查单 UNKNOWN 转 MANUAL_VERIFY，禁止自动重推；
 * 6. 真实 Redis 7 锁过期后旧 Worker 不得删除新 Worker 的锁；
 * 7. 真实 Redis 7 锁续租成功与失败；
 * 8. Redis 不可用时 fail-closed 拒绝无锁执行；
 * 9. 多包裹乱序回调（SKU A 10件 + SKU B 5件；包裹1: A 6件；包裹2: A 4件 + B 5件）；
 * 10. 多包裹重复回调幂等通过；
 * 11. 多包裹商品数量冲突、已退款超发拦截、缺少稳定包裹 ID 转 PENDING_VERIFY；
 * 12. 出库缺少商品明细进入 PENDING_VERIFY，严禁推进 SHIPPED；
 * 13. 首次库存插入保存 ERP 版本信息，旧快照不覆盖新版本，且不重复扣减已推 ERP 的锁定库存；
 * 14. 两个库存任务并发更新同一 SKU（并发全量/增量竞争，旧快照不覆盖新版本）；
 * 15. 数据库迁移重复执行、唯一索引前重复数据检测（不自动删历史数据）以及 V14.4/V14.5/V14.6 升级与中断恢复。
 */
final class V147DatabaseAndRedisIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            $this->markTestSkipped('未设置 RUN_DB_INTEGRATION=1，跳过真实 MySQL 8 / Redis 7 集成测试');
        }
    }

    /**
     * 场景 1~5 & 8：真实 MySQL 8 + Redis 7 验证订单推送状态机、RUNNING 租约未超时/超时恢复、
     * FOUND / NOT_FOUND_CONFIRMED(原 so_id) / UNKNOWN(MANUAL_VERIFY) 及 Redis 故障 fail-closed
     */
    public function testOrderPushConcurrencyLeaseRecoveryAndThreeStateVerify(): void
    {
        $now = date('Y-m-d H:i:s');
        $suffix = (string) time() . '_' . random_int(1000, 9999);
        $env = 'sandbox';

        $storeId = 0;
        $productId = 0;
        $skuId = 0;
        $integrationId = 0;
        $orderIds = [];
        $orderNos = [];

        try {
            $storeId = (int) Db::name('stores')->insertGetId([
                'store_code' => 'ST-V147-OP-' . $suffix,
                'name'       => 'V147推单并发测试门店',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $productId = (int) Db::name('products')->insertGetId([
                'spu_code'   => 'SPU-V147-OP-' . $suffix,
                'name'       => 'V147推单商品',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $skuId = (int) Db::name('product_skus')->insertGetId([
                'product_id' => $productId,
                'sku_code'   => 'SKU-V147-OP-' . $suffix,
                'spec_name'  => '标准箱',
                'wholesale_price' => 100.00,
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            Db::name('erp_sku_mappings')->insert([
                'erp_platform' => 'JUSHUITAN',
                'sku_id'       => $skuId,
                'erp_sku_id'   => 'JST-SKU-V147-' . $suffix,
                'sync_status'  => 1,
                'created_at'   => $now,
                'updated_at'   => $now,
            ]);

            $crypto = new \app\common\service\CryptoService();
            $encSecret = $crypto->encrypt('v147_test_app_secret_0001');
            $encToken = $crypto->encrypt('v147_test_access_token_0001');
            $tokenExp = date('Y-m-d H:i:s', time() + 86400);
            $existingInt = Db::name('erp_integrations')->where('provider', 'JUSHUITAN')->where('env', $env)->find();
            if ($existingInt) {
                $integrationId = (int) $existingInt['id'];
                Db::name('erp_integrations')->where('id', $integrationId)->update([
                    'shop_id'    => (string) max(108899, (int) ($existingInt['shop_id'] ?? 0)),
                    'base_url'   => 'https://dev-api.jushuitan.com',
                    'is_active'  => 1,
                    'updated_at' => $now,
                ]);
            } else {
                $integrationId = (int) Db::name('erp_integrations')->insertGetId([
                    'provider'   => 'JUSHUITAN',
                    'driver'     => 'openapi',
                    'env'        => $env,
                    'base_url'   => 'https://dev-api.jushuitan.com',
                    'shop_id'    => '108899',
                    'is_active'  => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            $existingCred = Db::name('erp_credentials')->where('integration_id', $integrationId)->find();
            if ($existingCred) {
                Db::name('erp_credentials')->where('integration_id', $integrationId)->update([
                    'app_key'          => 'v147_test_app_key',
                    'app_secret_enc'   => $encSecret,
                    'access_token_enc' => $encToken,
                    'token_expires_at' => $tokenExp,
                    'reauth_required'  => 0,
                    'updated_at'       => $now,
                ]);
            } else {
                Db::name('erp_credentials')->insert([
                    'integration_id'   => $integrationId,
                    'env'              => $env,
                    'app_key'          => 'v147_test_app_key',
                    'app_secret_enc'   => $encSecret,
                    'access_token_enc' => $encToken,
                    'token_expires_at' => $tokenExp,
                    'reauth_required'  => 0,
                    'created_at'       => $now,
                    'updated_at'       => $now,
                ]);
            }

            $makeClient = static function (array $responses, array &$history): JushuitanOpenApiClient {
                $mock = new MockHandler($responses);
                $stack = HandlerStack::create($mock);
                $stack->push(Middleware::history($history));
                $guzzle = new Client(['handler' => $stack]);
                return new JushuitanOpenApiClient(
                    new JushuitanIntegrationRepository(),
                    new JushuitanSyncTaskRepository(),
                    new JushuitanSigner(),
                    new JushuitanRateLimiter(),
                    null,
                    $guzzle
                );
            };

            $createPaidOrder = function (string $tag) use ($storeId, $productId, $skuId, $suffix, $now, &$orderIds, &$orderNos): array {
                $orderNo = "ORD-V147-{$tag}-{$suffix}";
                $oid = (int) Db::name('orders')->insertGetId([
                    'order_no'          => $orderNo,
                    'store_id'          => $storeId,
                    'status'            => 'PENDING_SHIP',
                    'order_status'      => 'PENDING_SHIP',
                    'pay_status'        => 'PAID',
                    'ship_status'       => 'UNSHIPPED',
                    'total_amount'      => 200.00,
                    'payable_amount'    => 200.00,
                    'paid_amount'       => 200.00,
                    'paid_at'           => $now,
                    'receiver_province' => '上海市',
                    'receiver_city'     => '上海市',
                    'receiver_district' => '浦东新区',
                    'receiver_address'  => '张江路1号',
                    'receiver_name'     => '测试店长',
                    'receiver_mobile'   => '13800138000',
                    'created_at'        => $now,
                    'updated_at'        => $now,
                ]);
                Db::name('order_items')->insert([
                    'order_id'        => $oid,
                    'outer_oi_id'     => $orderNo . '-1',
                    'store_id'        => $storeId,
                    'product_id'      => $productId,
                    'sku_id'          => $skuId,
                    'sku_code'        => 'SKU-V147-OP-' . $suffix,
                    'erp_sku_id'      => 'JST-SKU-V147-' . $suffix,
                    'product_name'    => 'V147推单商品',
                    'spec_name'       => '标准箱',
                    'qty'             => 2,
                    'unit_price'      => 100.00,
                    'subtotal_amount' => 200.00,
                    'created_at'      => $now,
                    'updated_at'      => $now,
                ]);
                $orderIds[] = $oid;
                $orderNos[] = $orderNo;
                return [$oid, $orderNo];
            };

            $taskRepo = new JushuitanSyncTaskRepository();

            // --- 1. RUNNING 任务未超时，第二个 Worker 不得重复推单 ---
            [$o1, $no1] = $createPaidOrder('ACTIVE');
            $t1 = $taskRepo->upsertTask($integrationId, $env, 'ORDER_PUSH', $o1, $no1, "{$env}:ORDER_PUSH:{$o1}");
            $claimed = $taskRepo->claimTaskForRunning((int) $t1['id'], 'worker-1', 'tok-active-1', 60);
            $this->assertTrue($claimed, 'Worker1 原子抢占 RUNNING 必须成功');
            // 再次原子抢占同一 RUNNING 任务必须失败
            $this->assertFalse($taskRepo->claimTaskForRunning((int) $t1['id'], 'worker-2', 'tok-active-2', 60));

            $hist1 = [];
            $svc1 = new JushuitanOrderService($makeClient([], $hist1));
            $res1 = $svc1->uploadOrderBatch([$o1], $env);
            $this->assertSame('SKIPPED_RUNNING_LEASE_ACTIVE', $res1['results'][$o1]['status'] ?? '');
            $this->assertCount(0, $hist1, 'RUNNING 未超时严禁向 ERP 发起任何请求');

            // --- 2 & 3. RUNNING 任务过期 -> 必须先查 ERP -> FOUND 不得重复上传，回写 o_id 标记 SUCCESS ---
            [$o2, $no2] = $createPaidOrder('FOUND');
            $t2 = $taskRepo->upsertTask($integrationId, $env, 'ORDER_PUSH', $o2, $no2, "{$env}:ORDER_PUSH:{$o2}");
            Db::name('erp_sync_tasks')->where('id', $t2['id'])->update([
                'task_status'      => 'RUNNING',
                'lease_owner'      => 'crashed-worker',
                'lease_token'      => 'stale-tok-2',
                'lease_expires_at' => date('Y-m-d H:i:s', time() - 120),
                'updated_at'       => $now,
            ]);

            $hist2 = [];
            $svc2 = new JushuitanOrderService($makeClient([
                new Psr7Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
                    'code' => 0,
                    'msg'  => '执行成功',
                    'data' => ['orders' => [['so_id' => $no2, 'o_id' => '998877002']]],
                ])),
            ], $hist2));
            $res2 = $svc2->uploadOrderBatch([$o2], $env);
            $this->assertCount(1, $hist2, 'FOUND 仅应调用一次查单接口，严禁重复上传');
            $this->assertStringContainsString(JushuitanOrderService::PATH_ORDERS_SINGLE_QUERY, (string) $hist2[0]['request']->getUri());
            $this->assertSame('RECOVERED_FROM_TIMEOUT_VERIFY', $res2['results'][$o2]['status'] ?? '');
            $this->assertSame('998877002', $res2['results'][$o2]['o_id'] ?? '');
            $this->assertSame('SUCCESS', Db::name('erp_sync_tasks')->where('id', $t2['id'])->value('task_status'));
            $this->assertSame('998877002', Db::name('orders')->where('id', $o2)->value('erp_order_id'));

            // --- 4. RUNNING 任务过期 -> 查单 NOT_FOUND_CONFIRMED -> 使用原始固定 so_id 重推成功 ---
            [$o3, $no3] = $createPaidOrder('REUPLOAD');
            $t3 = $taskRepo->upsertTask($integrationId, $env, 'ORDER_PUSH', $o3, $no3, "{$env}:ORDER_PUSH:{$o3}");
            Db::name('erp_sync_tasks')->where('id', $t3['id'])->update([
                'task_status'      => 'RUNNING',
                'lease_owner'      => 'crashed-worker',
                'lease_token'      => 'stale-tok-3',
                'lease_expires_at' => date('Y-m-d H:i:s', time() - 120),
                'updated_at'       => $now,
            ]);

            $hist3 = [];
            $svc3 = new JushuitanOrderService($makeClient([
                new Psr7Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
                    'code' => 0,
                    'msg'  => '执行成功',
                    'data' => ['orders' => []],
                ])),
                new Psr7Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
                    'code' => 0,
                    'msg'  => '执行成功',
                    'data' => ['datas' => [['so_id' => $no3, 'o_id' => '998877003', 'issuccess' => true, 'msg' => '执行成功']]],
                ])),
            ], $hist3));
            $res3 = $svc3->uploadOrderBatch([$o3], $env);
            $this->assertCount(2, $hist3, '应先查单再重推: ' . json_encode($res3, JSON_UNESCAPED_UNICODE));
            $this->assertStringContainsString(JushuitanOrderService::PATH_ORDERS_SINGLE_QUERY, (string) $hist3[0]['request']->getUri());
            $this->assertStringContainsString(JushuitanOrderService::PATH_ORDERS_UPLOAD, (string) $hist3[1]['request']->getUri());
            parse_str((string) $hist3[1]['request']->getBody(), $uploadForm);
            $uploadBiz = json_decode((string) ($uploadForm['biz'] ?? '[]'), true);
            $this->assertSame($no3, (string) ($uploadBiz[0]['so_id'] ?? ''), 'NOT_FOUND_CONFIRMED 重推必须严格使用原始固定商城订单号 so_id');
            $this->assertSame('SUCCESS', $res3['results'][$o3]['status'] ?? '');
            $this->assertSame('998877003', Db::name('orders')->where('id', $o3)->value('erp_order_id'));

            // --- 5. RUNNING 任务过期 -> 查单 UNKNOWN -> 进入 MANUAL_VERIFY，严禁自动重推 ---
            [$o4, $no4] = $createPaidOrder('UNKNOWN');
            $t4 = $taskRepo->upsertTask($integrationId, $env, 'ORDER_PUSH', $o4, $no4, "{$env}:ORDER_PUSH:{$o4}");
            Db::name('erp_sync_tasks')->where('id', $t4['id'])->update([
                'task_status'      => 'RUNNING',
                'lease_owner'      => 'crashed-worker',
                'lease_token'      => 'stale-tok-4',
                'lease_expires_at' => date('Y-m-d H:i:s', time() - 120),
                'updated_at'       => $now,
            ]);

            $hist4 = [];
            $svc4 = new JushuitanOrderService($makeClient([
                new ConnectException('Read timed out', new Psr7Request('POST', 'https://dev-api.jushuitan.com/open/orders/single/query')),
            ], $hist4));
            $res4 = $svc4->uploadOrderBatch([$o4], $env);
            $this->assertCount(1, $hist4, 'UNKNOWN 查单异常后严禁自动重推');
            $this->assertSame('MANUAL_VERIFY_REQUIRED', $res4['results'][$o4]['status'] ?? '');
            $this->assertSame('MANUAL_VERIFY', Db::name('erp_sync_tasks')->where('id', $t4['id'])->value('task_status'));

            // 再次自动触发 MANUAL_VERIFY 任务必须被拦截，不得调用任何 ERP 接口
            $hist4b = [];
            $res4b = (new JushuitanOrderService($makeClient([], $hist4b)))->uploadOrderBatch([$o4], $env, false);
            $this->assertSame('MANUAL_VERIFY_BLOCKED', $res4b['results'][$o4]['status'] ?? '');
            $this->assertCount(0, $hist4b);

            // --- 8. Redis 不可用时必须 fail-closed 拒绝无锁执行 ---
            $brokenRedis = new class {
                public function set(string $k, string $v, array $o = []): bool
                {
                    throw new RuntimeException('Redis connection refused');
                }
                public function eval(string $l, array $a, int $n): int
                {
                    throw new RuntimeException('Redis connection refused');
                }
            };
            $histBroken = [];
            $svcBroken = new JushuitanOrderService(
                $makeClient([], $histBroken),
                new JushuitanOrderMapper(),
                new JushuitanIntegrationRepository(),
                $taskRepo,
                new RedisDistributedLock($brokenRedis)
            );
            $threwFailClosed = false;
            try {
                $svcBroken->uploadOrderBatch([$o1], $env);
            } catch (RuntimeException $e) {
                $threwFailClosed = str_contains($e->getMessage(), 'Redis 分布式锁');
            }
            $this->assertTrue($threwFailClosed, 'Redis 不可用时必须 fail-closed 抛出异常拒绝无锁推单');
        } finally {
            if (!empty($orderNos)) {
                Db::name('erp_alert_records')->whereIn('biz_no', $orderNos)->delete();
                Db::name('erp_sync_logs')->whereIn('biz_no', $orderNos)->delete();
            }
            if (!empty($orderIds)) {
                Db::name('erp_sync_tasks')->whereIn('biz_id', $orderIds)->delete();
                Db::name('order_items')->whereIn('order_id', $orderIds)->delete();
                Db::name('orders')->whereIn('id', $orderIds)->delete();
            }
            if ($skuId > 0) {
                Db::name('erp_sku_mappings')->where('sku_id', $skuId)->delete();
                Db::name('product_skus')->where('id', $skuId)->delete();
            }
            if ($productId > 0) {
                Db::name('products')->where('id', $productId)->delete();
            }
            if ($storeId > 0) {
                Db::name('stores')->where('id', $storeId)->delete();
            }
        }
    }

    /**
     * 场景 6 & 7：真实 Redis 7 集成测试（锁过期后旧 Worker 不得删新锁、续租成功与失败）
     */
    public function testRealRedis7LockExpiryRenewalAndNoStaleDelete(): void
    {
        $lock = new RedisDistributedLock();
        $key = 'jst:v147:it:lock:' . time() . '_' . random_int(1000, 9999);

        $t1 = $lock->acquire($key, 1);
        $this->assertNotNull($t1);
        $this->assertTrue($lock->renew($key, $t1, 1), '持锁者续租必须成功');
        $this->assertFalse($lock->renew($key, 'wrong_token', 5), '非持锁者续租必须失败');

        // 等待 TTL=1 秒真实过期
        usleep(1200000);

        $t2 = $lock->acquire($key, 30);
        $this->assertNotNull($t2, '旧锁真实过期后新 Worker 应成功加锁');
        $this->assertNotSame($t1, $t2);

        // 旧 Worker 尝试释放与续租均必须失败，不能影响新 Worker 的锁
        $this->assertFalse($lock->release($key, $t1), '旧 Worker 不得删除新 Worker 的锁');
        $this->assertFalse($lock->renew($key, $t1, 30), '旧 Worker 不得续租新 Worker 的锁');
        $this->assertTrue($lock->isHeldBy($key, $t2), '新 Worker 的锁必须保持有效');

        $this->assertTrue($lock->release($key, $t2));
    }

    /**
     * 场景 9~12：真实 MySQL 8 多包裹乱序回调、重复回调、数量冲突、已退款超发拦截、缺稳定包裹 ID、缺明细 PENDING_VERIFY
     * 严格按需求用例：SKU A 10 件、SKU B 5 件；包裹1: A 6 件；包裹2: A 4 件 + B 5 件
     */
    public function testMultiPackageOutOfOrderDuplicateConflictRefundAndMissingItems(): void
    {
        $now = date('Y-m-d H:i:s');
        $suffix = (string) time() . '_' . random_int(1000, 9999);

        $storeId = 0;
        $whId = 0;
        $prodId = 0;
        $skuAId = 0;
        $skuBId = 0;
        $orderIds = [];
        $orderNos = [];

        try {
            $storeId = (int) Db::name('stores')->insertGetId([
                'store_code' => 'ST-V147-MP-' . $suffix,
                'name'       => 'V147多包裹测试门店',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $whId = (int) Db::name('warehouses')->insertGetId([
                'code'          => 'WH-V147-MP-' . $suffix,
                'name'          => 'V147多包裹仓',
                'erp_wms_co_id' => '997766',
                'status'        => 1,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);
            $prodId = (int) Db::name('products')->insertGetId([
                'spu_code'   => 'SPU-V147-MP-' . $suffix,
                'name'       => 'V147多包裹商品',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $skuAId = (int) Db::name('product_skus')->insertGetId([
                'product_id' => $prodId,
                'sku_code'   => 'SKU-A-' . $suffix,
                'spec_name'  => 'A规格',
                'wholesale_price' => 50.00,
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $skuBId = (int) Db::name('product_skus')->insertGetId([
                'product_id' => $prodId,
                'sku_code'   => 'SKU-B-' . $suffix,
                'spec_name'  => 'B规格',
                'wholesale_price' => 80.00,
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $orderNo = 'ORD-V147-MP-' . $suffix;
            $orderNos[] = $orderNo;
            $orderId = (int) Db::name('orders')->insertGetId([
                'order_no'       => $orderNo,
                'store_id'       => $storeId,
                'status'         => 'PENDING_SHIP',
                'order_status'   => 'PENDING_SHIP',
                'pay_status'     => 'PAID',
                'ship_status'    => 'UNSHIPPED',
                'total_amount'   => 900.00,
                'payable_amount' => 900.00,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);
            $orderIds[] = $orderId;

            $outerA = $orderNo . '-A';
            $outerB = $orderNo . '-B';
            $oiAId = (int) Db::name('order_items')->insertGetId([
                'order_id' => $orderId, 'outer_oi_id' => $outerA, 'store_id' => $storeId,
                'product_id' => $prodId, 'sku_id' => $skuAId, 'sku_code' => 'SKU-A-' . $suffix, 'erp_sku_id' => 'ERP-SKU-A',
                'product_name' => '商品A', 'spec_name' => 'A', 'qty' => 10, 'shipped_qty' => 0, 'refunded_qty' => 0,
                'unit_price' => 50.00, 'subtotal_amount' => 500.00, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $oiBId = (int) Db::name('order_items')->insertGetId([
                'order_id' => $orderId, 'outer_oi_id' => $outerB, 'store_id' => $storeId,
                'product_id' => $prodId, 'sku_id' => $skuBId, 'sku_code' => 'SKU-B-' . $suffix, 'erp_sku_id' => 'ERP-SKU-B',
                'product_name' => '商品B', 'spec_name' => 'B', 'qty' => 5, 'shipped_qty' => 0, 'refunded_qty' => 0,
                'unit_price' => 80.00, 'subtotal_amount' => 400.00, 'created_at' => $now, 'updated_at' => $now,
            ]);

            $mapper = new JushuitanOutboundMapper();
            $svc = new JushuitanOutboundService();
            $ioId = 'IO-V147-MP-' . $suffix;

            // 12. 缺少商品明细 -> PENDING_VERIFY，严禁推进 SHIPPED
            $rMissing = $svc->applyNormalizedShipment($mapper->mapToNormalizedShipment([
                'so_id'     => $orderNo,
                'io_id'     => $ioId . '-NOITEM',
                'wms_co_id' => 997766,
                'l_id'      => 'SF-NOITEM-' . $suffix,
            ]));
            $this->assertSame('MISSING_ITEMS_PENDING_VERIFY', $rMissing['reason'] ?? '');
            $this->assertSame('PENDING_SHIP', Db::name('orders')->where('id', $orderId)->value('status'));

            // 缺少稳定包裹 ID -> PENDING_VERIFY，严禁数组下标兜底
            $rNoPkgId = $svc->applyNormalizedShipment($mapper->mapToNormalizedShipment([
                'so_id'     => $orderNo,
                'io_id'     => $ioId . '-NOPKGID',
                'wms_co_id' => 997766,
                'packages'  => [
                    [
                        'tracking_no' => 'SF-NOPKGID-' . $suffix,
                        'items'       => [['outer_oi_id' => $outerA, 'sku_id' => 'ERP-SKU-A', 'qty' => 6]],
                    ],
                ],
            ]));
            $this->assertSame('MISSING_STABLE_PACKAGE_ID', $rNoPkgId['reason'] ?? '');
            $this->assertSame('PENDING_SHIP', Db::name('orders')->where('id', $orderId)->value('status'));

            // 9. 乱序部分回调：先收到包裹2 (A 4件 + B 5件) -> PARTIAL_SHIPPED
            $pkg2Raw = [
                'package_id'  => 'JST-PKG-2-' . $suffix,
                'tracking_no' => 'SF-PKG2-' . $suffix,
                'items'       => [
                    ['ioi_id' => 'IOI-2A-' . $suffix, 'outer_oi_id' => $outerA, 'sku_id' => 'ERP-SKU-A', 'qty' => 4],
                    ['ioi_id' => 'IOI-2B-' . $suffix, 'outer_oi_id' => $outerB, 'sku_id' => 'ERP-SKU-B', 'qty' => 5],
                ],
            ];
            $pkg1Raw = [
                'package_id'  => 'JST-PKG-1-' . $suffix,
                'tracking_no' => 'SF-PKG1-' . $suffix,
                'items'       => [
                    ['ioi_id' => 'IOI-1A-' . $suffix, 'outer_oi_id' => $outerA, 'sku_id' => 'ERP-SKU-A', 'qty' => 6],
                ],
            ];

            $rPkg2 = $svc->applyNormalizedShipment($mapper->mapToNormalizedShipment([
                'so_id'     => $orderNo,
                'io_id'     => $ioId,
                'wms_co_id' => 997766,
                'packages'  => [$pkg2Raw],
            ]));
            $this->assertSame('PARTIAL_SHIPPED', $rPkg2['order_status']);
            $this->assertSame(4, (int) Db::name('order_items')->where('id', $oiAId)->value('shipped_qty'));
            $this->assertSame(5, (int) Db::name('order_items')->where('id', $oiBId)->value('shipped_qty'));

            // 再收到 [包裹1, 包裹2]（顺序变化 + 包裹2重复）：包裹1新入库，包裹2幂等核对通过，整单 SHIPPED
            $rBoth = $svc->applyNormalizedShipment($mapper->mapToNormalizedShipment([
                'so_id'     => $orderNo,
                'io_id'     => $ioId,
                'wms_co_id' => 997766,
                'packages'  => [$pkg1Raw, $pkg2Raw],
            ]));
            $this->assertSame('SHIPPED', $rBoth['order_status']);
            $this->assertSame(10, (int) Db::name('order_items')->where('id', $oiAId)->value('shipped_qty'));
            $this->assertSame(5, (int) Db::name('order_items')->where('id', $oiBId)->value('shipped_qty'));

            // 10. 颠倒顺序重复回调 [包裹2, 包裹1]：完全幂等，不重复累加
            $rRepeat = $svc->applyNormalizedShipment($mapper->mapToNormalizedShipment([
                'so_id'     => $orderNo,
                'io_id'     => $ioId,
                'wms_co_id' => 997766,
                'packages'  => [$pkg2Raw, $pkg1Raw],
            ]));
            $this->assertTrue((bool) ($rRepeat['idempotent'] ?? false));
            $this->assertSame(10, (int) Db::name('order_items')->where('id', $oiAId)->value('shipped_qty'));
            $this->assertSame(5, (int) Db::name('order_items')->where('id', $oiBId)->value('shipped_qty'));
            $this->assertSame(2, Db::name('order_packages')->where('order_id', $orderId)->count());

            // 11a. 多包裹重复回调商品数量冲突（包裹1 A 改成 5 件）：必须抛错并写告警，绝不静默跳过
            $pkg1Conflict = $pkg1Raw;
            $pkg1Conflict['items'][0]['qty'] = 5;
            $threwQtyConflict = false;
            try {
                $svc->applyNormalizedShipment($mapper->mapToNormalizedShipment([
                    'so_id'     => $orderNo,
                    'io_id'     => $ioId,
                    'wms_co_id' => 997766,
                    'packages'  => [$pkg1Conflict],
                ]));
            } catch (RuntimeException $e) {
                $threwQtyConflict = str_contains($e->getMessage(), '冲突');
            }
            $this->assertTrue($threwQtyConflict, '多包裹明细数量变化必须抛错拒绝，不得静默跳过');

            // 11b. 已退款数量纳入可发数量核对：订单 SKU A 10件、已退款 2件 -> 可发 8件；包裹1发6件 + 包裹2发4件=10件必须拦截
            $orderNoRef = 'ORD-V147-REF-' . $suffix;
            $orderNos[] = $orderNoRef;
            $orderRefId = (int) Db::name('orders')->insertGetId([
                'order_no'       => $orderNoRef,
                'store_id'       => $storeId,
                'status'         => 'PENDING_SHIP',
                'order_status'   => 'PENDING_SHIP',
                'pay_status'     => 'PAID',
                'ship_status'    => 'UNSHIPPED',
                'total_amount'   => 500.00,
                'payable_amount' => 500.00,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);
            $orderIds[] = $orderRefId;
            Db::name('order_items')->insert([
                'order_id' => $orderRefId, 'outer_oi_id' => $orderNoRef . '-A', 'store_id' => $storeId,
                'product_id' => $prodId, 'sku_id' => $skuAId, 'sku_code' => 'SKU-A-' . $suffix, 'erp_sku_id' => 'ERP-SKU-A',
                'product_name' => '商品A', 'spec_name' => 'A', 'qty' => 10, 'shipped_qty' => 0, 'refunded_qty' => 2,
                'unit_price' => 50.00, 'subtotal_amount' => 500.00, 'created_at' => $now, 'updated_at' => $now,
            ]);

            $threwOverShip = false;
            try {
                $svc->applyNormalizedShipment($mapper->mapToNormalizedShipment([
                    'so_id'     => $orderNoRef,
                    'io_id'     => 'IO-V147-REF-' . $suffix,
                    'wms_co_id' => 997766,
                    'packages'  => [
                        [
                            'package_id'  => 'REF-PKG-1-' . $suffix,
                            'tracking_no' => 'SF-REF-1-' . $suffix,
                            'items'       => [['outer_oi_id' => $orderNoRef . '-A', 'sku_id' => 'ERP-SKU-A', 'qty' => 6]],
                        ],
                        [
                            'package_id'  => 'REF-PKG-2-' . $suffix,
                            'tracking_no' => 'SF-REF-2-' . $suffix,
                            'items'       => [['outer_oi_id' => $orderNoRef . '-A', 'sku_id' => 'ERP-SKU-A', 'qty' => 4]],
                        ],
                    ],
                ]));
            } catch (RuntimeException $e) {
                $threwOverShip = str_contains($e->getMessage(), '超过订单明细允许发货数量');
            }
            $this->assertTrue($threwOverShip, '已退款数量必须纳入可发数量校验，超发必须拦截回滚');
        } finally {
            if (!empty($orderNos)) {
                Db::name('erp_alert_records')->whereIn('biz_no', $orderNos)->delete();
            }
            if (!empty($orderIds)) {
                Db::name('order_status_logs')->whereIn('order_id', $orderIds)->delete();
                Db::name('logistics_traces')->whereIn('order_id', $orderIds)->delete();
                Db::name('order_package_items')->whereIn('order_id', $orderIds)->delete();
                Db::name('order_packages')->whereIn('order_id', $orderIds)->delete();
                Db::name('order_shipment_batches')->whereIn('order_id', $orderIds)->delete();
                Db::name('order_items')->whereIn('order_id', $orderIds)->delete();
                Db::name('orders')->whereIn('id', $orderIds)->delete();
            }
            if ($skuAId > 0 || $skuBId > 0) {
                Db::name('product_skus')->whereIn('id', array_filter([$skuAId, $skuBId]))->delete();
            }
            if ($prodId > 0) {
                Db::name('products')->where('id', $prodId)->delete();
            }
            if ($whId > 0) {
                Db::name('warehouses')->where('id', $whId)->delete();
            }
            if ($storeId > 0) {
                Db::name('stores')->where('id', $storeId)->delete();
            }
        }
    }

    /**
     * 场景 13~15：首次库存插入保存版本、旧快照不覆盖新版本、不重复扣减已推 ERP 的锁定库存、两个库存任务并发更新同一 SKU
     */
    public function testInventoryVersionProtectionNoDoubleDeductAndConcurrentUpdates(): void
    {
        $now = date('Y-m-d H:i:s');
        $suffix = (string) time() . '_' . random_int(1000, 9999);
        $whId = 0;
        $prodId = 0;
        $skuId = 0;
        $storeId = 0;
        $pushedOrderId = 0;

        try {
            $storeId = (int) Db::name('stores')->insertGetId([
                'store_code' => 'ST-V147-INV-' . $suffix,
                'name'       => 'V147库存测试门店',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $whId = (int) Db::name('warehouses')->insertGetId([
                'code'       => 'WH-V147-INV-' . $suffix,
                'name'       => 'V147库存仓',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $prodId = (int) Db::name('products')->insertGetId([
                'spu_code'   => 'SPU-V147-INV-' . $suffix,
                'name'       => 'V147库存商品',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $skuId = (int) Db::name('product_skus')->insertGetId([
                'product_id' => $prodId,
                'sku_code'   => 'SKU-V147-INV-' . $suffix,
                'spec_name'  => '标准',
                'wholesale_price' => 30.00,
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $stockSvc = new StockService();

            // 13. 首次插入保存 ERP 版本信息
            $r1 = $stockSvc->applyErpStockSnapshot($whId, $skuId, 'ERP-INV-' . $suffix, 100, 'B1-' . $suffix, 2000, '2026-12-03 10:00:00');
            $this->assertSame(100, $r1['new_available_qty']);
            $row1 = Db::name('sku_stocks')->where('warehouse_id', $whId)->where('sku_id', $skuId)->find();
            $this->assertSame(2000, (int) $row1['erp_last_ts']);
            $this->assertSame('2026-12-03 10:00:00', (string) $row1['erp_last_modified']);

            // 14. 旧快照不得覆盖新版本
            $rStale = $stockSvc->applyErpStockSnapshot($whId, $skuId, 'ERP-INV-' . $suffix, 10, 'B2-' . $suffix, 1500, '2026-12-03 09:00:00');
            $this->assertSame('STALE_SNAPSHOT_SKIPPED', $rStale['status']);
            $this->assertSame(100, (int) Db::name('sku_stocks')->where('warehouse_id', $whId)->where('sku_id', $skuId)->value('available_qty'));

            // 不重复扣减已推送至 ERP 的订单锁定库存：
            // 本地 reserved=5(待支付未推单) + confirmed=12(其中 10 件已推 ERP 计入 order_lock，仅 2 件未推 ERP)
            $pushedOrderId = (int) Db::name('orders')->insertGetId([
                'order_no'       => 'ORD-V147-PUSHED-' . $suffix,
                'store_id'       => $storeId,
                'status'         => 'PENDING_SHIP',
                'order_status'   => 'PENDING_SHIP',
                'pay_status'     => 'PAID',
                'erp_order_id'   => 'JST-OID-' . $suffix,
                'erp_push_status'=> 'SUCCESS',
                'total_amount'   => 300.00,
                'payable_amount' => 300.00,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);
            Db::name('stock_reservations')->insert([
                'order_id'     => $pushedOrderId,
                'order_no'     => 'ORD-V147-PUSHED-' . $suffix,
                'store_id'     => $storeId,
                'sku_id'       => $skuId,
                'warehouse_id' => $whId,
                'qty'          => 10,
                'status'       => 'CONFIRMED',
                'expire_at'    => $now,
                'confirmed_at' => $now,
                'created_at'   => $now,
                'updated_at'   => $now,
            ]);
            Db::name('sku_stocks')->where('warehouse_id', $whId)->where('sku_id', $skuId)->update([
                'reserved_qty'  => 5,
                'confirmed_qty' => 12,
            ]);

            // ERP 扣减 order_lock 后上报可配货 90 -> 仅应再扣本地未推单的 5(reserved) + 2(unpushed confirmed) = 7 -> 83，严禁扣 17 变成 73
            $rNoDouble = $stockSvc->applyErpStockSnapshot($whId, $skuId, 'ERP-INV-' . $suffix, 90, 'B3-' . $suffix, 2500, '2026-12-03 10:05:00');
            $this->assertSame(83, $rNoDouble['new_available_qty'], '已推 ERP 订单的锁定库存不得重复扣减');

            // 15. 两个真实并发进程同时更新同一 SKU（新版本 ts=3000 与旧版本 ts=2800 并发竞争）
            $scriptPath = dirname(__DIR__, 2) . '/runtime/v147_concurrent_stock_worker.php';
            @mkdir(dirname($scriptPath), 0777, true);
            file_put_contents($scriptPath, <<<'PHP'
<?php
require dirname(__DIR__) . '/tests/bootstrap.php';
$whId = (int) $argv[1];
$skuId = (int) $argv[2];
$qty = (int) $argv[3];
$ts = (int) $argv[4];
$mod = (string) $argv[5];
$res = (new \app\service\stock\StockService())->applyErpStockSnapshot($whId, $skuId, 'ERP-CONC', $qty, 'CONC-' . $ts, $ts, $mod);
echo json_encode($res);
PHP);

            $phpBin = PHP_BINARY;
            $cmdNew = sprintf('%s %s %d %d %d %d %s', escapeshellarg($phpBin), escapeshellarg($scriptPath), $whId, $skuId, 77, 3000, escapeshellarg('2026-12-03 10:10:00'));
            $cmdOld = sprintf('%s %s %d %d %d %d %s', escapeshellarg($phpBin), escapeshellarg($scriptPath), $whId, $skuId, 20, 2800, escapeshellarg('2026-12-03 10:08:00'));

            $p1 = proc_open($cmdNew, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
            $p2 = proc_open($cmdOld, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
            $this->assertIsResource($p1);
            $this->assertIsResource($p2);

            $out1 = stream_get_contents($pipes1[1]);
            $err1 = stream_get_contents($pipes1[2]);
            $out2 = stream_get_contents($pipes2[1]);
            $err2 = stream_get_contents($pipes2[2]);
            fclose($pipes1[1]);
            fclose($pipes1[2]);
            fclose($pipes2[1]);
            fclose($pipes2[2]);
            $code1 = proc_close($p1);
            $code2 = proc_close($p2);
            @unlink($scriptPath);

            $this->assertSame(0, $code1, '并发新版本进程退出异常: ' . $err1);
            $this->assertSame(0, $code2, '并发旧版本进程退出异常: ' . $err2);
            $this->assertNotEmpty($out1);
            $this->assertNotEmpty($out2);

            // 无论谁先抢到锁，最终数据库一定停留在新版本 ts=3000、erp_stock_qty=77、available_qty=70(77-5-2)
            $finalRow = Db::name('sku_stocks')->where('warehouse_id', $whId)->where('sku_id', $skuId)->find();
            $this->assertSame(3000, (int) $finalRow['erp_last_ts'], '并发竞争后最终版本必须是最新 ts=3000');
            $this->assertSame(77, (int) $finalRow['erp_stock_qty'], '并发竞争后旧快照(20)严禁覆盖新版本(77)');
            $this->assertSame(70, (int) $finalRow['available_qty']);
        } finally {
            if ($pushedOrderId > 0) {
                Db::name('stock_reservations')->where('order_id', $pushedOrderId)->delete();
                Db::name('orders')->where('id', $pushedOrderId)->delete();
            }
            if ($skuId > 0) {
                Db::name('stock_reconciliation_logs')->where('sku_id', $skuId)->delete();
                Db::name('stock_logs')->where('sku_id', $skuId)->delete();
                Db::name('sku_stocks')->where('sku_id', $skuId)->delete();
                Db::name('product_skus')->where('id', $skuId)->delete();
            }
            if ($prodId > 0) {
                Db::name('products')->where('id', $prodId)->delete();
            }
            if ($whId > 0) {
                Db::name('warehouses')->where('id', $whId)->delete();
            }
            if ($storeId > 0) {
                Db::name('stores')->where('id', $storeId)->delete();
            }
        }
    }

    /**
     * 场景 16 & 17：数据库迁移重复执行、唯一索引前重复数据检测（不自动删除历史数据）、V14.5/V14.6 升级兼容性与部分迁移恢复
     */
    public function testMigrationRepeatLegacyUpgradeAndDuplicateConflictGuard(): void
    {
        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $port = getenv('DB_PORT') ?: '3306';
        $user = getenv('DB_USER') ?: 'root';
        $pass = getenv('DB_PASS') !== false ? (string) getenv('DB_PASS') : '';
        $tmpDb = 'b2b_mall_v147_mig_' . random_int(1000, 9999);
        $migrateScript = dirname(__DIR__, 2) . '/database/migrate.php';

        $rootPdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        try {
            $rootPdo->exec("DROP DATABASE IF EXISTS `{$tmpDb}`");
            $rootPdo->exec("CREATE DATABASE `{$tmpDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");

            $runMigrate = static function (string $extraArgs = '') use ($tmpDb, $migrateScript): array {
                $cmd = sprintf(
                    'DB_NAME=%s DATABASE_DATABASE=%s %s %s %s 2>&1',
                    escapeshellarg($tmpDb),
                    escapeshellarg($tmpDb),
                    escapeshellarg(PHP_BINARY),
                    escapeshellarg($migrateScript),
                    $extraArgs
                );
                $output = [];
                $exitCode = 0;
                exec($cmd, $output, $exitCode);
                return [$exitCode, implode("\n", $output)];
            };

            // 1. 全新迁移 + 重复迁移
            [$c1, $o1] = $runMigrate();
            $this->assertSame(0, $c1, "全新迁移失败: {$o1}");
            [$c2, $o2] = $runMigrate();
            $this->assertSame(0, $c2, "重复迁移失败: {$o2}");
            $this->assertStringContainsString('[APPLIED] 006_v14_7_order_push_lease_and_integrity.sql', $o2);

            // 2. 模拟 V14.6 -> V14.7 升级 + 唯一索引前历史重复数据冲突拦截（绝不自动删除业务数据）
            $dbPdo = new PDO("mysql:host={$host};port={$port};dbname={$tmpDb};charset=utf8mb4", $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $dbPdo->exec("ALTER TABLE `erp_sync_tasks` DROP INDEX `uk_env_type_biz`");
            $dbPdo->exec("DELETE FROM `schema_migrations` WHERE `version` = '006'");
            $dbPdo->exec("INSERT INTO `erp_sync_tasks` (`integration_id`, `env`, `task_type`, `biz_id`, `biz_no`, `idempotency_key`, `task_status`) VALUES (1, 'sandbox', 'ORDER_PUSH', 88888, 'ORD-DUP-1', 'sandbox:ORDER_PUSH:88888:a', 'PENDING'), (1, 'sandbox', 'ORDER_PUSH', 88888, 'ORD-DUP-1', 'sandbox:ORDER_PUSH:88888:b', 'PENDING')");

            [$cDup, $oDup] = $runMigrate();
            $this->assertSame(3, $cDup, '存在历史重复数据时必须在建唯一索引前中止并返回退出码 3');
            $this->assertStringContainsString('[DUPLICATE_CONFLICT]', $oDup);
            $this->assertStringContainsString('uk_env_type_biz', $oDup);
            // 严禁自动删除业务历史数据：两条重复记录必须完好保留
            $remaining = (int) $dbPdo->query("SELECT COUNT(*) FROM `erp_sync_tasks` WHERE `biz_id` = 88888")->fetchColumn();
            $this->assertSame(2, $remaining, '迁移器严禁自动删除业务历史数据');

            // 人工清理冲突后再次执行 V14.6 -> V14.7 迁移必须成功，且同时覆盖部分迁移恢复（004/005/006 已存在字段与索引）
            $dbPdo->exec("DELETE FROM `erp_sync_tasks` WHERE `idempotency_key` = 'sandbox:ORDER_PUSH:88888:b'");
            $dbPdo->exec("DELETE FROM `schema_migrations` WHERE `version` IN ('004', '005', '006')");
            [$cRec, $oRec] = $runMigrate();
            $this->assertSame(0, $cRec, "冲突人工修复及部分迁移恢复失败: {$oRec}");
        } finally {
            $rootPdo->exec("DROP DATABASE IF EXISTS `{$tmpDb}`");
        }
    }
}
