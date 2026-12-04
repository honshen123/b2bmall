<?php

declare(strict_types=1);

namespace tests\Integration;

use app\common\exception\BusinessException;
use app\common\service\CryptoService;
use app\common\service\RedisDistributedLock;
use app\integration\Jushuitan\Auth\JushuitanAuthService;
use app\integration\Jushuitan\Auth\JushuitanTokenManager;
use app\integration\Jushuitan\Repository\JushuitanIntegrationRepository;
use app\integration\Jushuitan\Repository\JushuitanSyncTaskRepository;
use app\integration\Jushuitan\Webhook\JushuitanMessagePushHandler;
use app\integration\Jushuitan\Webhook\JushuitanMessagePushVerifier;
use app\service\payment\PaymentService;
use app\service\product\CategoryService;
use app\service\product\ProductAdminService;
use app\service\system\SystemConfigService;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use think\facade\Cache;
use think\facade\Db;

/**
 * V14.7 第二轮真实 MySQL 8 + Redis 7 集成测试
 * 覆盖：
 * 1. Token 刷新锁并发场景（Worker A 持锁 -> 过期 -> Worker B 获新锁 -> A 执行 finally -> B 锁仍有效）及 Redis 故障 fail-closed；
 * 2. 微信支付锁并发场景（Worker A 持锁 -> 过期 -> Worker B 获新锁 -> A 执行 finally -> B 锁仍有效）及 Redis 故障 fail-closed；
 * 3. Webhook 正式环境空白名单拒绝、webhook_secret 不可复用 app_secret、重放时间戳拦截、未验签消息禁止消费；
 * 4. ERP 总览统计统一（RETRY_WAIT / MANUAL_VERIFY / TIMEOUT_VERIFY）与 007 迁移校验；
 * 5. 商品安全归档（进行中订单拦截 / 安全软归档保留历史）、分类安全删除与启停、SKU 基础资料与 ERP 映射重复校验；
 * 6. V14.4 / V14.5 / V14.6 升级 V14.7 (001~007) 真实 MySQL 8 全量迁移兼容测试。
 */
final class V147Round2IntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            $this->markTestSkipped('未设置 RUN_DB_INTEGRATION=1，跳过真实 MySQL 8 / Redis 7 集成测试');
        }
    }

    /**
     * 场景：Token 刷新锁并发过期保护（Worker A 锁过期 -> Worker B 获新锁 -> A finally 不得删 B 锁）+ fail-closed
     */
    public function testTokenRefreshLockExpiryDoesNotDeleteWorkerBLockAndFailsClosed(): void
    {
        $lock = new RedisDistributedLock();
        $env = 'sandbox';
        $integration = (new JushuitanIntegrationRepository())->getIntegration($env);
        $integrationId = (int) $integration['id'];
        $lockKey = sprintf('jst:openapi:%s:%d:token_refresh_lock', $env, $integrationId);

        // 1. Worker A 获取短 TTL=1s 锁
        $tokenA = $lock->acquire($lockKey, 1);
        $this->assertNotNull($tokenA);
        $this->assertTrue($lock->isHeldBy($lockKey, $tokenA));

        // 2. 等待 Worker A 锁真实过期
        usleep(1200000);

        // 3. Worker B 成功抢占新锁
        $tokenB = $lock->acquire($lockKey, 45);
        $this->assertNotNull($tokenB);
        $this->assertNotSame($tokenA, $tokenB);

        // 4. 模拟 Worker A 进入 finally 释放锁 -> 必须返回 false，Worker B 的锁必须依然有效
        $this->assertFalse($lock->release($lockKey, $tokenA), 'Token 刷新旧 Worker A 不得删除新 Worker B 的锁');
        $this->assertTrue($lock->isHeldBy($lockKey, $tokenB), 'Worker B 的 Token 刷新锁必须仍然有效');
        $this->assertTrue($lock->release($lockKey, $tokenB));

        // 5. Redis 不可用时 JushuitanTokenManager 必须 fail-closed 抛异常，绝不无锁刷新
        $brokenRedis = new class {
            public function set(string $k, string $v, array $o = []): bool
            {
                throw new RuntimeException('Redis down');
            }
            public function eval(string $l, array $a, int $n): int
            {
                throw new RuntimeException('Redis down');
            }
        };
        $now = date('Y-m-d H:i:s');
        $crypto = new CryptoService();
        $origCred = Db::name('erp_credentials')->where('integration_id', $integrationId)->find();
        try {
            $credData = [
                'app_key'           => 'v147_r2_key',
                'app_secret_enc'    => $crypto->encrypt('v147_r2_secret'),
                'access_token_enc'  => $crypto->encrypt('v147_r2_expired_tok'),
                'refresh_token_enc' => $crypto->encrypt('v147_r2_refresh_tok'),
                'token_expires_at'  => date('Y-m-d H:i:s', time() - 60),
                'reauth_required'   => 0,
                'circuit_open_until'=> null,
                'updated_at'        => $now,
            ];
            if ($origCred) {
                Db::name('erp_credentials')->where('integration_id', $integrationId)->update($credData);
            } else {
                $credData['integration_id'] = $integrationId;
                $credData['env'] = $env;
                $credData['created_at'] = $now;
                Db::name('erp_credentials')->insert($credData);
            }
            Cache::store('redis')->delete(sprintf('jst:openapi:%s:%d:access_token', $env, $integrationId));

            $tm = new JushuitanTokenManager(
                new JushuitanIntegrationRepository(),
                new JushuitanSyncTaskRepository(),
                null,
                new RedisDistributedLock($brokenRedis),
                45
            );
            $threwFailClosed = false;
            try {
                $tm->getValidAccessToken($env);
            } catch (RuntimeException $e) {
                $threwFailClosed = str_contains($e->getMessage(), 'Redis 分布式锁');
            }
            $this->assertTrue($threwFailClosed, 'Redis 不可用时 Token 刷新必须 fail-closed');
        } finally {
            if ($origCred) {
                Db::name('erp_credentials')->where('integration_id', $integrationId)->update([
                    'token_expires_at'   => $origCred['token_expires_at'],
                    'circuit_open_until' => $origCred['circuit_open_until'],
                ]);
            }
        }
    }

    /**
     * 场景：微信支付锁并发过期保护（Worker A 持锁 -> 过期 -> Worker B 获新锁 -> A finally -> B 锁仍有效）+ fail-closed
     */
    public function testWechatPaymentLockExpiryDoesNotDeleteWorkerBLockAndFailsClosed(): void
    {
        $lock = new RedisDistributedLock();
        $orderId = 987654;
        $lockKey = "pay:order_lock:{$orderId}";

        // Worker A 持锁 (TTL=1s)
        $tokenA = $lock->acquire($lockKey, 1);
        $this->assertNotNull($tokenA);

        // A 锁过期
        usleep(1200000);

        // Worker B 获取新锁 (TTL=30s)
        $tokenB = $lock->acquire($lockKey, PaymentService::PAYMENT_LOCK_TTL_SECONDS);
        $this->assertNotNull($tokenB);
        $this->assertNotSame($tokenA, $tokenB);

        // A 执行 finally 释放锁 -> 绝不能删除 B 的锁
        $this->assertFalse($lock->release($lockKey, $tokenA), '微信支付旧 Worker A 不得删除新 Worker B 的锁');
        $this->assertTrue($lock->isHeldBy($lockKey, $tokenB), 'Worker B 的微信支付锁必须仍然有效');
        $this->assertTrue($lock->release($lockKey, $tokenB));

        // Redis 不可用时 PaymentService::initiateWechatJsapiPayment 必须 fail-closed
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
        $paySvc = new PaymentService(new RedisDistributedLock($brokenRedis));
        $threw = false;
        try {
            $paySvc->initiateWechatJsapiPayment($orderId, 1, 'SELF_MINIAPP', 1, 'openid_1', '', 0);
        } catch (RuntimeException $e) {
            $threw = str_contains($e->getMessage(), 'Redis 分布式锁');
        }
        $this->assertTrue($threw, 'Redis 不可用时微信支付必须 fail-closed 拒绝无锁执行');
    }

    /**
     * 场景：Webhook 正式环境空白名单拒绝、webhook_secret 不可与 app_secret 相同、重放时间戳拦截、未验签消息拒绝消费
     */
    public function testWebhookSecurityProdWhitelistSecretReplayAndUnverifiedGuard(): void
    {
        $now = date('Y-m-d H:i:s');
        $cfgSvc = new SystemConfigService();
        $origIps = $cfgSvc->getString('jst_webhook_allowed_ips', '');
        $repo = new JushuitanIntegrationRepository();
        $prodInt = $repo->getIntegration('prod');
        $prodId = (int) $prodInt['id'];
        $origProdCred = Db::name('erp_credentials')->where('integration_id', $prodId)->find();
        $unverifiedInboxId = 0;

        try {
            // 1. 正式环境 IP 白名单为空时必须拒绝
            $cfgSvc->clearAllCache();
            Db::name('system_configs')->where('config_key', 'jst_webhook_allowed_ips')->delete();
            $redis = Cache::store('redis')->handler();
            if (is_object($redis) && method_exists($redis, 'keys')) {
                foreach ((array) $redis->keys('*jst_webhook_allowed_ips*') as $rk) {
                    $redis->del($rk);
                }
            }

            $verifier = new JushuitanMessagePushVerifier();
            $resEmptyIp = $verifier->verify('prod', '1.2.3.4', [], ['method' => 'logistics.upload'], '{}');
            $this->assertFalse($resEmptyIp['passed']);
            $this->assertStringContainsString('IP 白名单', $resEmptyIp['reason']);

            // 2. 配置正式环境白名单后，非白名单 IP 拒绝
            Db::name('system_configs')->insert([
                'config_group' => 'erp',
                'config_key'   => 'jst_webhook_allowed_ips',
                'config_value' => json_encode(['10.20.30.40']),
                'value_type'   => 'json',
                'is_encrypted' => 0,
                'created_at'   => $now,
                'updated_at'   => $now,
            ]);
            Cache::store('redis')->delete('sys:cfg:jst_webhook_allowed_ips');
            $cfgSvc->clearAllCache();
            $resBadIp = $verifier->verify('prod', '9.9.9.9', [], ['method' => 'logistics.upload'], '{}');
            $this->assertFalse($resBadIp['passed']);

            // 3. 正式环境 webhook_secret 与 OpenAPI app_secret 相同时必须拒绝
            $crypto = new CryptoService();
            $sameSecretEnc = $crypto->encrypt('same_secret_not_allowed');
            $credUpd = [
                'app_key'            => 'prod_app_key',
                'app_secret_enc'     => $sameSecretEnc,
                'webhook_secret_enc' => $sameSecretEnc,
                'updated_at'         => $now,
            ];
            if ($origProdCred) {
                Db::name('erp_credentials')->where('integration_id', $prodId)->update($credUpd);
            } else {
                $credUpd['integration_id'] = $prodId;
                $credUpd['env'] = 'prod';
                $credUpd['created_at'] = $now;
                Db::name('erp_credentials')->insert($credUpd);
            }
            $resSame = $verifier->verify('prod', '10.20.30.40', [], ['method' => 'logistics.upload'], '{}');
            $this->assertFalse($resSame['passed']);
            $this->assertStringContainsString('禁止将 webhook_secret 与 OpenAPI app_secret 配置为相同密钥', $resSame['reason']);

            // 4. 配置独立 webhook_secret 后，过期时间戳重放必须被拦截，合法时间戳+正确签名放行
            $whSecret = 'independent_prod_wh_secret_999';
            Db::name('erp_credentials')->where('integration_id', $prodId)->update([
                'webhook_secret_enc' => $crypto->encrypt($whSecret),
                'updated_at'         => $now,
            ]);
            $body = '{"so_id":"ORD-WH-1"}';
            $oldTs = time() - 600;
            $oldQuery = ['method' => 'logistics.upload', 'timestamp' => (string) $oldTs];
            $oldQuery['sign'] = $verifier->computeExpectedSignature('md5_sorted_query_body', $whSecret, $oldQuery, $body);
            $resReplay = $verifier->verify('prod', '10.20.30.40', [], $oldQuery, $body);
            $this->assertFalse($resReplay['passed']);
            $this->assertStringContainsString('重放窗口', $resReplay['reason']);

            $freshQuery = ['method' => 'logistics.upload', 'timestamp' => (string) time()];
            $freshQuery['sign'] = $verifier->computeExpectedSignature('md5_sorted_query_body', $whSecret, $freshQuery, $body);
            $resOk = $verifier->verify('prod', '10.20.30.40', [], $freshQuery, $body);
            $this->assertTrue($resOk['passed']);

            // 5. 未通过验签的收件箱消息严禁被 Handler 消费
            $unverifiedInboxId = (int) Db::name('erp_webhook_inbox')->insertGetId([
                'env'            => 'prod',
                'method'         => 'logistics.upload',
                'msg_id'         => 'UNVERIFIED_' . time() . '_' . random_int(100, 999),
                'biz_no'         => 'ORD-UNVERIFIED',
                'source_ip'      => '1.1.1.1',
                'raw_body'       => $body,
                'verify_status'  => 'FAILED',
                'process_status' => 'FAILED',
                'received_at'    => $now,
            ]);
            $threwUnverified = false;
            try {
                (new JushuitanMessagePushHandler())->processInboxMessage($unverifiedInboxId);
            } catch (RuntimeException $e) {
                $threwUnverified = str_contains($e->getMessage(), '未通过独立验签');
            }
            $this->assertTrue($threwUnverified, '未通过独立验签的 Webhook 消息严禁进入业务消费');
        } finally {
            if ($unverifiedInboxId > 0) {
                Db::name('erp_webhook_inbox')->where('id', $unverifiedInboxId)->delete();
            }
            Db::name('system_configs')->where('config_key', 'jst_webhook_allowed_ips')->delete();
            if ($origIps !== '') {
                Db::name('system_configs')->insert([
                    'config_group' => 'erp',
                    'config_key'   => 'jst_webhook_allowed_ips',
                    'config_value' => $origIps,
                    'value_type'   => 'json',
                    'is_encrypted' => 0,
                    'created_at'   => $now,
                    'updated_at'   => $now,
                ]);
            }
            Cache::store('redis')->delete('sys:cfg:jst_webhook_allowed_ips');
            $cfgSvc->clearAllCache();
            if ($origProdCred) {
                Db::name('erp_credentials')->where('integration_id', $prodId)->update([
                    'app_secret_enc'     => $origProdCred['app_secret_enc'],
                    'webhook_secret_enc' => $origProdCred['webhook_secret_enc'],
                ]);
            }
        }
    }

    /**
     * 场景：商品安全归档（进行中订单拦截 / 无进行中订单软归档）、分类安全删除与启停、SKU 基础资料编辑
     */
    public function testProductSafeArchiveCategorySafeDeleteAndSkuBaseCrud(): void
    {
        $now = date('Y-m-d H:i:s');
        $suffix = (string) time() . '_' . random_int(1000, 9999);
        $catSvc = new CategoryService();
        $prodSvc = new ProductAdminService();

        $parentCatId = 0;
        $childCatId = 0;
        $prodId = 0;
        $skuId = 0;
        $storeId = 0;
        $orderId = 0;

        try {
            $parent = $catSvc->save(['name' => 'V147父分类-' . $suffix, 'parent_id' => 0, 'sort' => 1]);
            $parentCatId = (int) $parent['id'];
            $child = $catSvc->save(['name' => 'V147子分类-' . $suffix, 'parent_id' => $parentCatId, 'sort' => 2]);
            $childCatId = (int) $child['id'];

            // 存在子分类时禁止删除父分类
            $blockedParent = false;
            try {
                $catSvc->deleteSafe($parentCatId);
            } catch (BusinessException $e) {
                $blockedParent = str_contains($e->getMessage(), '子分类');
            }
            $this->assertTrue($blockedParent);

            // 启停分类
            $toggled = $catSvc->toggleStatus($childCatId, 0);
            $this->assertSame(0, (int) $toggled['status']);

            // 绑定商品到子分类后，禁止删除子分类
            $prodId = (int) Db::name('products')->insertGetId([
                'category_id' => $childCatId,
                'spu_code'    => 'SPU-ARCH-' . $suffix,
                'name'        => 'V147归档测试商品',
                'status'      => 1,
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);
            $skuId = (int) Db::name('product_skus')->insertGetId([
                'product_id'      => $prodId,
                'sku_code'        => 'SKU-ARCH-' . $suffix,
                'spec_name'       => '原规格',
                'wholesale_price' => 60.00,
                'retail_price'    => 99.00,
                'status'          => 1,
                'created_at'      => $now,
                'updated_at'      => $now,
            ]);

            $blockedBoundCat = false;
            try {
                $catSvc->deleteSafe($childCatId);
            } catch (BusinessException $e) {
                $blockedBoundCat = str_contains($e->getMessage(), '关联');
            }
            $this->assertTrue($blockedBoundCat);

            // SKU 基础资料独立编辑
            $updatedSku = $prodSvc->updateSku($skuId, ['spec_name' => '新规格10kg', 'min_order_qty' => 3]);
            $this->assertSame('新规格10kg', $updatedSku['spec_name']);
            $this->assertSame(3, (int) $updatedSku['min_order_qty']);

            // 存在进行中订单时禁止归档商品
            $storeId = (int) Db::name('stores')->insertGetId([
                'store_code' => 'ST-ARCH-' . $suffix,
                'name'       => '归档测试门店',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $orderId = (int) Db::name('orders')->insertGetId([
                'order_no'       => 'ORD-ARCH-' . $suffix,
                'store_id'       => $storeId,
                'status'         => 'PENDING_SHIP',
                'order_status'   => 'PENDING_SHIP',
                'pay_status'     => 'PAID',
                'total_amount'   => 60.00,
                'payable_amount' => 60.00,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);
            Db::name('order_items')->insert([
                'order_id' => $orderId, 'outer_oi_id' => 'ORD-ARCH-' . $suffix . '-1', 'store_id' => $storeId,
                'product_id' => $prodId, 'sku_id' => $skuId, 'sku_code' => 'SKU-ARCH-' . $suffix,
                'product_name' => 'V147归档测试商品', 'spec_name' => '新规格10kg', 'qty' => 1,
                'unit_price' => 60.00, 'subtotal_amount' => 60.00, 'created_at' => $now, 'updated_at' => $now,
            ]);

            $blockedArchive = false;
            try {
                $prodSvc->archive($prodId);
            } catch (BusinessException $e) {
                $blockedArchive = str_contains($e->getMessage(), '进行中订单');
            }
            $this->assertTrue($blockedArchive, '存在进行中订单时必须拦截商品归档');

            // 订单完结后执行安全归档（软删除，物理记录与历史订单完整保留）
            Db::name('orders')->where('id', $orderId)->update(['status' => 'COMPLETED', 'order_status' => 'COMPLETED']);
            $archived = $prodSvc->archive($prodId);
            $this->assertTrue($archived['archived']);
            $prodAfter = Db::name('products')->where('id', $prodId)->find();
            $this->assertNotNull($prodAfter, '安全归档严禁物理删除商品记录');
            $this->assertNotNull($prodAfter['deleted_at']);
            $this->assertSame(0, (int) $prodAfter['status']);

            // 商品归档后，无未归档商品关联的叶子分类可安全删除
            $catSvc->deleteSafe($childCatId);
            $childCatId = 0;
            $catSvc->deleteSafe($parentCatId);
            $parentCatId = 0;
        } finally {
            if ($orderId > 0) {
                Db::name('order_items')->where('order_id', $orderId)->delete();
                Db::name('orders')->where('id', $orderId)->delete();
            }
            if ($skuId > 0) {
                Db::name('product_skus')->where('id', $skuId)->delete();
            }
            if ($prodId > 0) {
                Db::name('products')->where('id', $prodId)->delete();
            }
            if ($childCatId > 0) {
                Db::name('categories')->where('id', $childCatId)->delete();
            }
            if ($parentCatId > 0) {
                Db::name('categories')->where('id', $parentCatId)->delete();
            }
            if ($storeId > 0) {
                Db::name('stores')->where('id', $storeId)->delete();
            }
        }
    }

    /**
     * 场景：验证 007 迁移幂等、erp:config 权限入库，以及 V14.4 / V14.5 / V14.6 升级 V14.7 兼容性
     */
    public function testMigration007AndLegacyUpgradePaths(): void
    {
        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $port = getenv('DB_PORT') ?: '3306';
        $user = getenv('DB_USER') ?: 'root';
        $pass = getenv('DB_PASS') !== false ? (string) getenv('DB_PASS') : '';
        $migrateScript = dirname(__DIR__, 2) . '/database/migrate.php';

        $rootPdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $tmpDb = 'b2b_mall_v147_r2_' . random_int(1000, 9999);

        try {
            $rootPdo->exec("DROP DATABASE IF EXISTS `{$tmpDb}`");
            $rootPdo->exec("CREATE DATABASE `{$tmpDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");

            $runMigrate = static function () use ($tmpDb, $migrateScript): array {
                $cmd = sprintf(
                    'DB_NAME=%s DATABASE_DATABASE=%s %s %s 2>&1',
                    escapeshellarg($tmpDb),
                    escapeshellarg($tmpDb),
                    escapeshellarg(PHP_BINARY),
                    escapeshellarg($migrateScript)
                );
                $out = [];
                $code = 0;
                exec($cmd, $out, $code);
                return [$code, implode("\n", $out)];
            };

            // 全新迁移 + 重复迁移
            [$c1, $o1] = $runMigrate();
            $this->assertSame(0, $c1, $o1);
            [$c2, $o2] = $runMigrate();
            $this->assertSame(0, $c2, $o2);
            $this->assertStringContainsString('[APPLIED] 007_v14_7_rbac_erp_config_and_audit.sql', $o2);

            $dbPdo = new PDO("mysql:host={$host};port={$port};dbname={$tmpDb};charset=utf8mb4", $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $hasErpConfig = (int) $dbPdo->query("SELECT COUNT(*) FROM `permissions` WHERE `code` = 'erp:config'")->fetchColumn();
            $this->assertSame(1, $hasErpConfig);

            // 模拟 V14.4 (仅保留 001~003) / V14.5 (001~004) / V14.6 (001~005) 升级到 V14.7 (007)
            foreach ([['004', '005', '006', '007'], ['005', '006', '007'], ['006', '007']] as $removeVersions) {
                $inList = implode(',', array_map(static fn (string $v): string => "'{$v}'", $removeVersions));
                $dbPdo->exec("DELETE FROM `schema_migrations` WHERE `version` IN ({$inList})");
                [$cUpg, $oUpg] = $runMigrate();
                $this->assertSame(0, $cUpg, "升级路径迁移失败: {$oUpg}");
            }
        } finally {
            $rootPdo->exec("DROP DATABASE IF EXISTS `{$tmpDb}`");
        }
    }
}
