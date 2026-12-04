<?php

declare(strict_types=1);

namespace tests\Unit;

use app\common\service\RedisDistributedLock;
use app\integration\Jushuitan\Mapper\JushuitanOutboundMapper;
use app\integration\Jushuitan\Service\JushuitanOrderService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * V14.6 深度修复纯单元测试（无容器依赖）
 * 覆盖：
 * 1. MySQL 8 迁移安全语法（严禁 ADD COLUMN IF NOT EXISTS，必须使用 information_schema 校验）
 * 2. 出库映射器：缺明细严禁默认 is_all_shipped=true，多包裹独立解析 erp_package_id 与 items[]
 * 3. Redis 分布式锁：随机 Token、Lua 原子释放/续租、过期旧 Worker 严禁误删新 Worker 锁
 * 4. 聚水潭推单服务三态常量与安全锁集成契约
 */
class V146ReleaseFixTest extends TestCase
{
    public function testMigrationsAreMySql8CompatibleAndIdempotent(): void
    {
        $sqlDir = dirname(__DIR__, 2) . '/database/sql';
        foreach (['003_rbac_permissions_and_audit.sql', '004_v14_5_outbound_inventory_integrity.sql', '005_v14_6_multi_package_and_idempotency.sql'] as $file) {
            $sql = (string) file_get_contents($sqlDir . '/' . $file);
            $this->assertStringNotContainsString('ADD COLUMN IF NOT EXISTS', strtoupper($sql), "{$file} 严禁使用 MySQL 8 不支持的 ADD COLUMN IF NOT EXISTS");
            $this->assertStringContainsString('information_schema.COLUMNS', $sql, "{$file} 必须通过 information_schema.COLUMNS 检查字段");
        }
    }

    public function testOutboundMapperMissingItemsNeverDefaultsAllShippedAndParsesMultiPackage(): void
    {
        $mapper = new JushuitanOutboundMapper();

        // 缺少商品明细时严禁默认 is_all_shipped = true
        $noItems = $mapper->mapToNormalizedShipment([
            'so_id' => 'B2B-NO-ITEMS',
            'io_id' => 'IO-NO-ITEMS',
            'l_id'  => 'SF0001',
        ]);
        $this->assertFalse($noItems['has_items']);
        $this->assertFalse($noItems['is_all_shipped']);

        // 多包裹独立商品明细与 erp_package_id 解析
        $multi = $mapper->mapToNormalizedShipment([
            'so_id'    => 'B2B-MULTI-1',
            'io_id'    => 'IO-MULTI-1',
            'packages' => [
                [
                    'erp_package_id' => 'PKG-ERP-1',
                    'tracking_no'    => 'SF1001',
                    'items'          => [
                        ['outer_oi_id' => 'B2B-MULTI-1-01', 'sku_id' => 'SKU-A', 'qty' => 6],
                    ],
                ],
                [
                    'erp_package_id' => 'PKG-ERP-2',
                    'tracking_no'    => 'SF1002',
                    'items'          => [
                        ['outer_oi_id' => 'B2B-MULTI-1-01', 'sku_id' => 'SKU-A', 'qty' => 4],
                        ['outer_oi_id' => 'B2B-MULTI-1-02', 'sku_id' => 'SKU-B', 'qty' => 5],
                    ],
                ],
            ],
        ]);
        $this->assertTrue($multi['has_items']);
        $this->assertCount(2, $multi['packages']);
        $this->assertSame('PKG-ERP-1', $multi['packages'][0]['erp_package_id']);
        $this->assertSame(6, $multi['packages'][0]['items'][0]['shipped_qty']);
        $this->assertSame('PKG-ERP-2', $multi['packages'][1]['erp_package_id']);
        $this->assertCount(2, $multi['packages'][1]['items']);
    }

    public function testRedisDistributedLockTokenSafetyAndLuaProtection(): void
    {
        // 内存仿真原生 Redis set/eval 行为，验证随机 Token、并发互斥、过期后旧 Worker 无法释放新 Worker 锁与续租
        $fakeRedis = new class {
            /** @var array<string, string> */
            public array $store = [];
            /** @var array<string, int> */
            public array $ttl = [];

            public function set(string $key, string $val, array $opts = []): bool
            {
                if (in_array('nx', $opts, true) && isset($this->store[$key])) {
                    return false;
                }
                $this->store[$key] = $val;
                $this->ttl[$key] = (int) ($opts['ex'] ?? 60);
                return true;
            }

            public function eval(string $script, array $args, int $numKeys): int
            {
                $key = (string) $args[0];
                $token = (string) $args[1];
                if (($this->store[$key] ?? null) !== $token) {
                    return 0;
                }
                if (str_contains($script, 'del')) {
                    unset($this->store[$key], $this->ttl[$key]);
                    return 1;
                }
                if (str_contains($script, 'expire')) {
                    $this->ttl[$key] = (int) $args[2];
                    return 1;
                }
                return 0;
            }
        };

        $lock = new RedisDistributedLock($fakeRedis);
        $key = 'jst:order_push:1001';

        // 1. Worker A 获取随机 Token 锁，Worker B 并发获取失败
        $tokenA = $lock->acquire($key, 30);
        $this->assertNotNull($tokenA);
        $this->assertSame(32, strlen($tokenA));
        $this->assertNull($lock->acquire($key, 30));

        // 2. Worker A 安全续租成功，错误 Token 续租失败
        $this->assertTrue($lock->renew($key, $tokenA, 90));
        $this->assertSame(90, $fakeRedis->ttl[$key]);
        $this->assertFalse($lock->renew($key, 'wrong_token', 90));

        // 3. 模拟 Worker A 锁过期后 Worker B 获取新锁，旧 Worker A 迟到释放绝不能删除 Worker B 的锁
        unset($fakeRedis->store[$key]);
        $tokenB = $lock->acquire($key, 30);
        $this->assertNotNull($tokenB);
        $this->assertNotSame($tokenA, $tokenB);

        $this->assertFalse($lock->release($key, $tokenA), '旧 Worker A 严禁误删新 Worker B 的锁');
        $this->assertSame($tokenB, $fakeRedis->store[$key]);

        // 4. Worker B 正常释放成功
        $this->assertTrue($lock->release($key, $tokenB));
        $this->assertArrayNotHasKey($key, $fakeRedis->store);
    }

    public function testOrderServiceDefinesThreeStateVerifyConstants(): void
    {
        $this->assertSame('FOUND', JushuitanOrderService::VERIFY_FOUND);
        $this->assertSame('NOT_FOUND_CONFIRMED', JushuitanOrderService::VERIFY_NOT_FOUND_CONFIRMED);
        $this->assertSame('UNKNOWN', JushuitanOrderService::VERIFY_UNKNOWN);

        $code = (string) file_get_contents(dirname(__DIR__, 2) . '/app/integration/Jushuitan/Service/JushuitanOrderService.php');
        $this->assertStringContainsString('RedisDistributedLock', $code);
        $this->assertStringNotContainsString("set(\$lockKey, '1'", $code);
    }
}
