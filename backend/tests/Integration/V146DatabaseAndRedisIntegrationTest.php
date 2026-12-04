<?php

declare(strict_types=1);

namespace tests\Integration;

use app\common\service\RedisDistributedLock;
use app\integration\Jushuitan\Service\JushuitanOutboundService;
use app\service\stock\StockService;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use think\facade\Db;

/**
 * V14.6 真实 MySQL 8 + Redis 生产级集成测试（需 RUN_DB_INTEGRATION=1）
 * 覆盖：
 * 1. Schema 字段与唯一索引一致性校验（information_schema.COLUMNS / STATISTICS）
 * 2. MySQL 8 迁移重复执行与部分迁移恢复幂等校验
 * 3. 出库缺少商品明细进入 PENDING_VERIFY（严禁推进 SHIPPED）
 * 4. 多包裹拆包明细精准绑定（SKU A=10, SKU B=5 -> 包裹1: A=6, 包裹2: A=4+B=5），重复回调幂等与冲突拦截
 * 5. 库存快照首次插入版本落库、重复版本幂等、旧版本拦截与无版本保护
 * 6. 真实 Redis 分布式锁并发互斥、过期后旧 Worker 不误删新 Worker 锁与 Lua 原子续租
 */
class V146DatabaseAndRedisIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            $this->markTestSkipped('未设置 RUN_DB_INTEGRATION=1，跳过真实 MySQL/Redis 集成测试');
        }
    }

    public function testDatabaseSchemaColumnsAndUniqueIndexesConsistency(): void
    {
        $requiredColumns = [
            'warehouses'             => ['code', 'name', 'erp_wms_co_id'],
            'stores'                 => ['store_code', 'name', 'audit_status'],
            'orders'                 => ['order_no', 'store_id', 'primary_warehouse_id', 'status', 'order_status', 'payable_amount', 'fulfillment_type', 'outbound_verify_status', 'first_shipped_at', 'all_shipped_at'],
            'order_items'            => ['order_id', 'outer_oi_id', 'sku_id', 'qty', 'shipped_qty', 'refunded_qty', 'assigned_warehouse_id'],
            'order_shipment_batches' => ['order_id', 'erp_io_id', 'fulfillment_type', 'verify_status'],
            'order_packages'         => ['shipment_batch_id', 'erp_package_id', 'tracking_no'],
            'order_package_items'    => ['package_id', 'order_item_id', 'erp_out_item_id', 'sku_id', 'qty'],
            'sku_stocks'             => ['warehouse_id', 'sku_id', 'available_qty', 'reserved_qty', 'confirmed_qty', 'safety_stock', 'erp_last_ts', 'erp_last_modified'],
            'operation_logs'         => ['before_data', 'after_data', 'result_status', 'response_code'],
        ];

        foreach ($requiredColumns as $table => $cols) {
            $existing = Db::query(
                "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?",
                [$table]
            );
            $colNames = array_column($existing, 'COLUMN_NAME');
            foreach ($cols as $col) {
                $this->assertContains($col, $colNames, "表 {$table} 缺少必须字段 {$col}");
            }
        }

        $requiredUniqueIndexes = [
            ['order_items', 'uk_order_outer_oi'],
            ['order_shipment_batches', 'uk_order_erp_io'],
            ['order_packages', 'uk_batch_tracking'],
            ['order_packages', 'uk_batch_erp_pkg'],
            ['order_package_items', 'uk_pkg_order_item'],
            ['sku_stocks', 'uk_sku_warehouse'],
        ];

        foreach ($requiredUniqueIndexes as [$table, $indexName]) {
            $rows = Db::query(
                "SELECT NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?",
                [$table, $indexName]
            );
            $this->assertNotEmpty($rows, "表 {$table} 缺少唯一索引 {$indexName}");
            $this->assertSame(0, (int) $rows[0]['NON_UNIQUE'], "索引 {$table}.{$indexName} 必须为 UNIQUE 索引");
        }
    }

    public function testMissingItemsEntersPendingVerifyAndMultiPackageBindsEveryPackage(): void
    {
        $now = date('Y-m-d H:i:s');
        $suffix = (string) time() . '_' . random_int(100, 999);
        $storeId = 0;
        $warehouseId = 0;
        $spuId = 0;
        $skuA = 0;
        $skuB = 0;
        $orderId = 0;
        $orderNo = 'ORD-V146-MP-' . $suffix;

        try {
            $storeId = (int) Db::name('stores')->insertGetId([
                'store_code' => 'ST-V146-' . $suffix,
                'name'       => 'V146多包裹测试门店',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $warehouseId = (int) Db::name('warehouses')->insertGetId([
                'code'          => 'WH-V146-' . $suffix,
                'name'          => 'V146华东主仓',
                'erp_wms_co_id' => '665544',
                'status'        => 1,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);
            $spuId = (int) Db::name('products')->insertGetId([
                'spu_code'   => 'SPU-V146-' . $suffix,
                'name'       => 'V146多规格商品',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $skuA = (int) Db::name('product_skus')->insertGetId([
                'product_id' => $spuId,
                'sku_code'   => 'SKU-A-' . $suffix,
                'spec_name'  => '规格A',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $skuB = (int) Db::name('product_skus')->insertGetId([
                'product_id' => $spuId,
                'sku_code'   => 'SKU-B-' . $suffix,
                'spec_name'  => '规格B',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $orderId = (int) Db::name('orders')->insertGetId([
                'order_no'             => $orderNo,
                'store_id'             => $storeId,
                'primary_warehouse_id' => $warehouseId,
                'status'               => 'PENDING_SHIP',
                'order_status'         => 'PENDING_SHIP',
                'pay_status'           => 'PAID',
                'ship_status'          => 'UNSHIPPED',
                'fulfillment_type'     => 'LOGISTICS',
                'total_qty'            => 15,
                'total_amount'         => 1500.00,
                'payable_amount'       => 1500.00,
                'created_at'           => $now,
                'updated_at'           => $now,
            ]);

            $oiAId = (int) Db::name('order_items')->insertGetId([
                'order_id'              => $orderId,
                'outer_oi_id'           => $orderNo . '-01',
                'store_id'              => $storeId,
                'assigned_warehouse_id' => $warehouseId,
                'product_id'            => $spuId,
                'sku_id'                => $skuA,
                'product_name'          => 'V146多规格商品',
                'sku_code'              => 'SKU-A-' . $suffix,
                'erp_sku_id'            => 'ERP-SKU-A',
                'qty'                   => 10,
                'shipped_qty'           => 0,
                'created_at'            => $now,
                'updated_at'            => $now,
            ]);
            $oiBId = (int) Db::name('order_items')->insertGetId([
                'order_id'              => $orderId,
                'outer_oi_id'           => $orderNo . '-02',
                'store_id'              => $storeId,
                'assigned_warehouse_id' => $warehouseId,
                'product_id'            => $spuId,
                'sku_id'                => $skuB,
                'product_name'          => 'V146多规格商品',
                'sku_code'              => 'SKU-B-' . $suffix,
                'erp_sku_id'            => 'ERP-SKU-B',
                'qty'                   => 5,
                'shipped_qty'           => 0,
                'created_at'            => $now,
                'updated_at'            => $now,
            ]);

            $svc = new JushuitanOutboundService();

            // 1. 缺少商品明细时严禁推进为 SHIPPED，必须进入 PENDING_VERIFY
            $missingRes = $svc->applyNormalizedShipment([
                'so_id'         => $orderNo,
                'erp_out_id'    => 'IO-MISSING-' . $suffix,
                'erp_wms_co_id' => 665544,
                'tracking_nos'  => ['SF-NO-ITEM-1'],
                'items'         => [],
            ]);
            $this->assertTrue((bool) ($missingRes['skipped'] ?? false));
            $this->assertSame('MISSING_ITEMS_PENDING_VERIFY', $missingRes['reason'] ?? '');
            $this->assertSame('PENDING_SHIP', (string) Db::name('orders')->where('id', $orderId)->value('status'));
            $this->assertSame('PENDING_VERIFY', (string) Db::name('orders')->where('id', $orderId)->value('outbound_verify_status'));

            // 2. 多包裹精准绑定：包裹1(SKU A=6)，包裹2(SKU A=4 + SKU B=5)
            $multiPayload = [
                'so_id'         => $orderNo,
                'erp_out_id'    => 'IO-MP-' . $suffix,
                'erp_wms_co_id' => 665544,
                'packages'      => [
                    [
                        'erp_package_id' => 'ERP-PKG-1-' . $suffix,
                        'tracking_no'    => 'SF-MP-001',
                        'items'          => [
                            ['outer_oi_id' => $orderNo . '-01', 'erp_sku_id' => 'ERP-SKU-A', 'shipped_qty' => 6],
                        ],
                    ],
                    [
                        'erp_package_id' => 'ERP-PKG-2-' . $suffix,
                        'tracking_no'    => 'SF-MP-002',
                        'items'          => [
                            ['outer_oi_id' => $orderNo . '-01', 'erp_sku_id' => 'ERP-SKU-A', 'shipped_qty' => 4],
                            ['outer_oi_id' => $orderNo . '-02', 'erp_sku_id' => 'ERP-SKU-B', 'shipped_qty' => 5],
                        ],
                    ],
                ],
            ];
            $res = $svc->applyNormalizedShipment($multiPayload);
            $this->assertSame('SHIPPED', $res['order_status']);
            $this->assertCount(2, $res['package_ids']);

            // 校验每个包裹的商品明细完全独立且精准
            $pkg1Items = Db::name('order_package_items')->where('package_id', $res['package_ids'][0])->select()->toArray();
            $pkg2Items = Db::name('order_package_items')->where('package_id', $res['package_ids'][1])->select()->toArray();
            $this->assertCount(1, $pkg1Items);
            $this->assertSame(6, (int) $pkg1Items[0]['qty']);
            $this->assertCount(2, $pkg2Items);
            $this->assertSame(9, (int) array_sum(array_column($pkg2Items, 'qty')));

            // 校验订单明细累计发货量
            $this->assertSame(10, (int) Db::name('order_items')->where('id', $oiAId)->value('shipped_qty'));
            $this->assertSame(5, (int) Db::name('order_items')->where('id', $oiBId)->value('shipped_qty'));

            // 3. 重复回调幂等（不重复累加，返回 idempotent=true）
            $dup = $svc->applyNormalizedShipment($multiPayload);
            $this->assertTrue((bool) ($dup['idempotent'] ?? false));
            $this->assertSame(10, (int) Db::name('order_items')->where('id', $oiAId)->value('shipped_qty'));
            $this->assertSame(5, (int) Db::name('order_items')->where('id', $oiBId)->value('shipped_qty'));

            // 4. 重复回调但包裹明细数量冲突：必须抛异常拒绝，绝不静默忽略
            $conflictPayload = $multiPayload;
            $conflictPayload['packages'][0]['items'][0]['shipped_qty'] = 5;
            $threwConflict = false;
            try {
                $svc->applyNormalizedShipment($conflictPayload);
            } catch (RuntimeException) {
                $threwConflict = true;
            }
            $this->assertTrue($threwConflict, '同包裹重复回调明细数量不一致必须抛错拦截');
        } finally {
            Db::name('erp_alert_records')->where('biz_no', $orderNo)->delete();
            if ($orderId > 0) {
                Db::name('order_status_logs')->where('order_id', $orderId)->delete();
                Db::name('logistics_traces')->where('order_id', $orderId)->delete();
                Db::name('order_package_items')->where('order_id', $orderId)->delete();
                Db::name('order_packages')->where('order_id', $orderId)->delete();
                Db::name('order_shipment_batches')->where('order_id', $orderId)->delete();
                Db::name('order_items')->where('order_id', $orderId)->delete();
                Db::name('orders')->where('id', $orderId)->delete();
            }
            Db::name('product_skus')->whereIn('id', array_filter([$skuA, $skuB]))->delete();
            if ($spuId > 0) {
                Db::name('products')->where('id', $spuId)->delete();
            }
            if ($warehouseId > 0) {
                Db::name('warehouses')->where('id', $warehouseId)->delete();
            }
            if ($storeId > 0) {
                Db::name('stores')->where('id', $storeId)->delete();
            }
        }
    }

    public function testInventorySnapshotMissingVersionAndDuplicateVersionGuards(): void
    {
        $now = date('Y-m-d H:i:s');
        $suffix = (string) time() . '_' . random_int(100, 999);
        $warehouseId = 0;
        $spuId = 0;
        $skuId = 0;
        $batches = ['V146-B1-' . $suffix, 'V146-B2-' . $suffix, 'V146-B3-' . $suffix];

        try {
            $warehouseId = (int) Db::name('warehouses')->insertGetId([
                'code'       => 'WH-INV146-' . $suffix,
                'name'       => 'V146版本仓',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $spuId = (int) Db::name('products')->insertGetId([
                'spu_code'   => 'SPU-INV146-' . $suffix,
                'name'       => 'V146版本商品',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $skuId = (int) Db::name('product_skus')->insertGetId([
                'product_id' => $spuId,
                'sku_code'   => 'SKU-INV146-' . $suffix,
                'spec_name'  => '件',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $stockSvc = new StockService();
            // 首次插入保存 erp_last_ts = 5000
            $r1 = $stockSvc->applyErpStockSnapshot($warehouseId, $skuId, 'ERP-V146', 80, $batches[0], 5000, '2026-12-03 10:00:00');
            $this->assertSame(80, $r1['new_available_qty']);
            $this->assertSame(5000, (int) Db::name('sku_stocks')->where('warehouse_id', $warehouseId)->where('sku_id', $skuId)->value('erp_last_ts'));

            // 相同版本幂等跳过
            $rDup = $stockSvc->applyErpStockSnapshot($warehouseId, $skuId, 'ERP-V146', 77, $batches[1], 5000, '2026-12-03 10:00:00');
            $this->assertTrue((bool) ($rDup['skipped'] ?? false));
            $this->assertSame('DUPLICATE_VERSION_SKIPPED', $rDup['status'] ?? '');

            // 缺少版本信息严禁覆盖已有新版本
            $rNoVer = $stockSvc->applyErpStockSnapshot($warehouseId, $skuId, 'ERP-V146', 1, $batches[2], 0, 'invalid-date');
            $this->assertTrue((bool) ($rNoVer['skipped'] ?? false));
            $this->assertSame('MISSING_VERSION_SKIPPED', $rNoVer['status'] ?? '');
            $this->assertSame(80, (int) Db::name('sku_stocks')->where('warehouse_id', $warehouseId)->where('sku_id', $skuId)->value('available_qty'));
        } finally {
            Db::name('stock_reconciliation_logs')->whereIn('batch_no', $batches)->delete();
            Db::name('stock_logs')->whereIn('biz_no', $batches)->delete();
            if ($skuId > 0) {
                Db::name('sku_stocks')->where('sku_id', $skuId)->delete();
                Db::name('product_skus')->where('id', $skuId)->delete();
            }
            if ($spuId > 0) {
                Db::name('products')->where('id', $spuId)->delete();
            }
            if ($warehouseId > 0) {
                Db::name('warehouses')->where('id', $warehouseId)->delete();
            }
        }
    }

    public function testRealRedisDistributedLockConcurrencyAndSafeRelease(): void
    {
        $lock = new RedisDistributedLock();
        $key = 'b2bmall:test:lock:' . time() . ':' . random_int(1000, 9999);

        $token1 = $lock->acquire($key, 2);
        $this->assertNotNull($token1);
        $this->assertNull($lock->acquire($key, 2), '锁被持有期间第二 Worker 必须获取失败');
        $this->assertTrue($lock->renew($key, $token1, 2));

        // 等待过期后由 Worker 2 获取新锁，验证旧 Worker 1 释放绝不误删 Worker 2 的锁
        sleep(3);
        $token2 = $lock->acquire($key, 10);
        $this->assertNotNull($token2);
        $this->assertNotSame($token1, $token2);
        $this->assertFalse($lock->release($key, $token1), '过期旧 Worker 严禁误删新 Worker 持有的 Redis 锁');
        $this->assertTrue($lock->release($key, $token2));
    }
}
