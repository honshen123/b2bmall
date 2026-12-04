<?php

declare(strict_types=1);

namespace tests\Unit;

use app\common\service\RedisDistributedLock;
use app\integration\Jushuitan\Mapper\JushuitanInventoryMapper;
use app\integration\Jushuitan\Mapper\JushuitanOutboundMapper;
use app\integration\Jushuitan\Repository\JushuitanSyncTaskRepository;
use app\integration\Jushuitan\Service\JushuitanOrderService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * V14.7 深度修复单元测试套件
 * 覆盖：
 * 1. 订单任务状态机常量完整性与 RUNNING 租约活跃判定；
 * 2. RedisDistributedLock 随机 Token、NX+EX、Lua 原子续租/释放/持锁校验、过期旧 Worker 禁删新锁、Redis 故障 fail-closed；
 * 3. JushuitanOutboundMapper 禁用数组下标生成备用包裹 ID、优先官方稳定包裹 ID/出库明细 ID、缺稳定包裹 ID 标记；
 * 4. 路由 RBAC 权限与 H5 withdraw 独立权限静态契约校验；
 * 5. CI 工作流覆盖 main + master 且无 || true 伪造通过。
 */
final class V147ReleaseFixTest extends TestCase
{
    public function testOrderPushTaskStateMachineConstantsAndLeaseHelper(): void
    {
        $required = ['PENDING', 'RUNNING', 'SUCCESS', 'FAILED', 'TIMEOUT_VERIFY', 'MANUAL_VERIFY'];
        foreach ($required as $st) {
            $this->assertContains($st, JushuitanSyncTaskRepository::ALL_ORDER_TASK_STATUSES);
        }

        $repo = new JushuitanSyncTaskRepository();
        $now = time();

        $this->assertTrue($repo->isTaskLeaseActive([
            'task_status'      => 'RUNNING',
            'lease_expires_at' => date('Y-m-d H:i:s', $now + 30),
        ], $now));

        $this->assertFalse($repo->isTaskLeaseActive([
            'task_status'      => 'RUNNING',
            'lease_expires_at' => date('Y-m-d H:i:s', $now - 5),
        ], $now));

        $this->assertFalse($repo->isTaskLeaseActive([
            'task_status'      => 'PENDING',
            'lease_expires_at' => date('Y-m-d H:i:s', $now + 30),
        ], $now));
    }

    public function testRedisLockRenewSuccessFailureAndOldWorkerCannotDeleteNewLock(): void
    {
        $fakeRedis = new class {
            public array $store = [];
            public array $ttls = [];

            public function set(string $key, string $val, array $opts = []): bool
            {
                if (in_array('nx', $opts, true) && array_key_exists($key, $this->store)) {
                    return false;
                }
                $this->store[$key] = $val;
                $this->ttls[$key] = (int) ($opts['ex'] ?? 60);
                return true;
            }

            public function eval(string $lua, array $args, int $numKeys): int
            {
                $key = (string) ($args[0] ?? '');
                $token = (string) ($args[1] ?? '');
                $current = $this->store[$key] ?? null;

                if (str_contains($lua, 'del')) {
                    if ($current === $token) {
                        unset($this->store[$key], $this->ttls[$key]);
                        return 1;
                    }
                    return 0;
                }
                if (str_contains($lua, 'expire')) {
                    if ($current === $token) {
                        $this->ttls[$key] = (int) ($args[2] ?? 60);
                        return 1;
                    }
                    return 0;
                }
                return ($current === $token) ? 1 : 0;
            }
        };

        $lock = new RedisDistributedLock($fakeRedis);
        $key = 'jst:v147:unit:order:9001';

        $t1 = $lock->acquire($key, 30);
        $this->assertNotNull($t1);
        $this->assertSame(32, strlen($t1));
        $this->assertTrue($lock->isHeldBy($key, $t1));

        // 并发 Worker2 获取同一把锁必须返回 null
        $this->assertNull($lock->acquire($key, 30));

        // 持锁者续租成功，非持锁者续租失败
        $this->assertTrue($lock->renew($key, $t1, 90));
        $this->assertSame(90, $fakeRedis->ttls[$key]);
        $this->assertFalse($lock->renew($key, 'forged_token', 90));

        // 模拟锁过期后 Worker2 抢占新锁
        unset($fakeRedis->store[$key], $fakeRedis->ttls[$key]);
        $t2 = $lock->acquire($key, 60);
        $this->assertNotNull($t2);
        $this->assertNotSame($t1, $t2);

        // 旧 Worker1 续租、持锁核验与释放均必须失败，绝不误删 Worker2 的锁
        $this->assertFalse($lock->isHeldBy($key, $t1));
        $this->assertFalse($lock->renew($key, $t1, 60));
        $this->assertFalse($lock->release($key, $t1));
        $this->assertTrue($lock->isHeldBy($key, $t2));

        // Worker2 正常释放
        $this->assertTrue($lock->release($key, $t2));
        $this->assertFalse($lock->isHeldBy($key, $t2));
    }

    public function testRedisLockFailsClosedWhenRedisUnavailable(): void
    {
        $brokenRedis = new class {
            public function set(string $key, string $val, array $opts = []): bool
            {
                throw new RuntimeException('Connection refused');
            }

            public function eval(string $lua, array $args, int $numKeys): int
            {
                throw new RuntimeException('Connection refused');
            }
        };

        $lock = new RedisDistributedLock($brokenRedis);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Redis 分布式锁获取失败');
        $lock->acquire('jst:v147:unit:broken', 60);
    }

    public function testOutboundMapperNeverGeneratesIndexBasedPackageIdAndMarksMissingStableId(): void
    {
        $mapper = new JushuitanOutboundMapper();

        // 1. 带有官方稳定包裹 ID 与官方稳定出库明细 ID
        $mappedOk = $mapper->mapToNormalizedShipment([
            'so_id'    => 'ORD-V147-PKG',
            'io_id'    => 'IO-V147-01',
            'packages' => [
                [
                    'package_id'  => 'JST_PKG_A',
                    'tracking_no' => 'SF10001',
                    'items'       => [
                        ['ioi_id' => 'IOI-101', 'outer_oi_id' => 'OI-A', 'sku_id' => 'SKU-A', 'qty' => 6],
                    ],
                ],
                [
                    'sub_io_id'   => 'JST_PKG_B',
                    'tracking_no' => 'SF10002',
                    'items'       => [
                        ['ioi_id' => 'IOI-102', 'outer_oi_id' => 'OI-A', 'sku_id' => 'SKU-A', 'qty' => 4],
                        ['ioi_id' => 'IOI-103', 'outer_oi_id' => 'OI-B', 'sku_id' => 'SKU-B', 'qty' => 5],
                    ],
                ],
            ],
        ]);

        $this->assertFalse($mappedOk['has_missing_stable_package_id']);
        $this->assertSame('JST_PKG_A', $mappedOk['packages'][0]['erp_package_id']);
        $this->assertSame('IOI-101', $mappedOk['packages'][0]['items'][0]['erp_out_item_id']);
        $this->assertSame('JST_PKG_B', $mappedOk['packages'][1]['erp_package_id']);
        $this->assertSame('IOI-102', $mappedOk['packages'][1]['items'][0]['erp_out_item_id']);
        $this->assertSame('IOI-103', $mappedOk['packages'][1]['items'][1]['erp_out_item_id']);

        // 2. 缺少官方稳定包裹 ID 时，严禁用数组下标拼接 IO-V147-02_P1，必须标记 has_missing_stable_package_id=true
        $mappedMissing = $mapper->mapToNormalizedShipment([
            'so_id'    => 'ORD-V147-NO-PKG-ID',
            'io_id'    => 'IO-V147-02',
            'packages' => [
                [
                    'tracking_no' => 'SF20001',
                    'items'       => [
                        ['outer_oi_id' => 'OI-A', 'sku_id' => 'SKU-A', 'qty' => 6],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($mappedMissing['has_missing_stable_package_id']);
        $this->assertSame('', $mappedMissing['packages'][0]['erp_package_id']);
        $this->assertFalse($mappedMissing['packages'][0]['has_stable_package_id']);
    }

    public function testRoutesEnforceH5WithdrawPermissionAndAdminFineGrainedRbac(): void
    {
        $routeFile = dirname(__DIR__, 2) . '/route/v1.php';
        $content = (string) file_get_contents($routeFile);

        $this->assertStringContainsString(
            "Route::post('picking-lists/:id/withdraw', 'v1.h5.PickingListController/withdraw')->middleware([[RbacPermissionMiddleware::class, 'h5:picking:withdraw']",
            $content
        );
        $this->assertStringContainsString(
            "Route::get('stores', 'v1.h5.StoreController/index')->middleware([[RbacPermissionMiddleware::class, 'h5:store:view']]);",
            $content
        );
        $this->assertStringContainsString(
            "Route::post('cart/items', 'v1.h5.CartController/addItem')->middleware([[RbacPermissionMiddleware::class, 'h5:cart:edit']]);",
            $content
        );
        $this->assertStringContainsString("RbacPermissionMiddleware::class, 'store:view'", $content);
        $this->assertStringContainsString("RbacPermissionMiddleware::class, 'product:create'", $content);
        $this->assertStringContainsString("RbacPermissionMiddleware::class, 'product:update'", $content);
        $this->assertStringContainsString("RbacPermissionMiddleware::class, 'order:view'", $content);
        $this->assertStringContainsString("RbacPermissionMiddleware::class, 'aftersale:view'", $content);
    }

    public function testCiWorkflowCoversBothMainAndMasterWithoutFakePass(): void
    {
        $ciFile = dirname(__DIR__, 3) . '/.github/workflows/ci.yml';
        $content = (string) file_get_contents($ciFile);

        $this->assertStringContainsString('branches: [main, master]', $content);
        $this->assertStringContainsString('composer audit --locked', $content);
        $this->assertStringContainsString('composer install --no-dev --prefer-dist --optimize-autoloader', $content);
        $this->assertStringNotContainsString('|| true', $content);
        $this->assertFileExists(dirname(__DIR__, 2) . '/composer.lock');
    }

    public function testInventoryMapperPreservesOfficialJushuitanFields(): void
    {
        $mapper = new JushuitanInventoryMapper();
        $row = $mapper->mapInventoryRow([
            'sku_id'        => 'A24125301002485',
            'i_id'          => 'A24125301',
            'qty'           => 1096,
            'order_lock'    => 35,
            'pick_lock'     => 5,
            'lock_qty'      => 10,
            'virtual_qty'   => 0,
            'purchase_qty'  => 20,
            'return_qty'    => 3,
            'in_qty'        => 0,
            'defective_qty' => 1,
            'modified'      => '2026-06-17 16:03:42.970',
            'ts'            => 20541684476,
        ], ['deduct_pick_lock' => true]);

        // 1096 - 35(order_lock) - 10(lock_qty) - 5(pick_lock) = 1046
        $this->assertSame(1046, $row['calc_allocatable_qty']);
        $this->assertSame(20541684476, $row['erp_ts']);
        $this->assertSame('2026-06-17 16:03:42.970', $row['erp_modified']);
    }
}
