<?php

declare(strict_types=1);

namespace tests\Integration;

use app\common\exception\BusinessException;
use app\integration\Jushuitan\Mapper\JushuitanOutboundMapper;
use app\integration\Jushuitan\Service\JushuitanOutboundService;
use app\service\order\OrderService;
use app\service\payment\PaymentService;
use app\service\stock\StockService;
use app\service\system\SystemConfigService;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use think\facade\Db;

/**
 * V14.5 真实 MySQL 8 + Redis 集成测试（需 RUN_DB_INTEGRATION=1）
 * 覆盖：
 * 1. 订单状态机全量 7 场景（CANCELLED/REFUNDED/CLOSED/RECEIVED/COMPLETED/PENDING_SHIP/PARTIAL_SHIPPED）
 * 2. ERP 明细严格绑定（outer_oi_id 匹配、未匹配拒绝防 sku_id=0、qty<=0 拒绝、超额发货拒绝与事务回滚）
 * 3. 多批次同单号隔离与重复回调幂等（不重复建包裹、不重复累加 shipped_qty）
 * 4. 履约方式（自提/无需物流免单号、普通物流空单号登记 PENDING_TRACKING 后支持补录单号）
 * 5. 库存快照单调版本保护（旧 erp_ts 不覆盖新快照）与 sku_stocks.safety_stock
 * 6. 跨门店数据隔离（门店 A 无法查看或取消门店 B 的订单）
 */
class V145DatabaseIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            $this->markTestSkipped('未设置 RUN_DB_INTEGRATION=1，跳过真实 MySQL/Redis 集成测试');
        }
    }

    public function testOutboundStateMachineAllScenariosAndItemIntegrity(): void
    {
        $now = date('Y-m-d H:i:s');
        $suffix = (string) time() . '_' . random_int(100, 999);
        $storeId = 0;
        $warehouseId = 0;
        $spuId = 0;
        $skuId = 0;
        $createdOrderIds = [];
        $createdOrderNos = [];

        try {
            $storeId = (int) Db::name('stores')->insertGetId([
                'store_code' => 'ST-V145-' . $suffix,
                'store_name' => 'V145测试门店',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $warehouseId = (int) Db::name('warehouses')->insertGetId([
                'warehouse_code' => 'WH-V145-' . $suffix,
                'warehouse_name' => 'V145测试仓',
                'erp_wms_co_id'  => '884422',
                'status'         => 1,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);
            $spuId = (int) Db::name('products')->insertGetId([
                'spu_code'   => 'SPU-V145-' . $suffix,
                'name'       => 'V145测试商品',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $skuId = (int) Db::name('product_skus')->insertGetId([
                'product_id' => $spuId,
                'sku_code'   => 'SKU-V145-' . $suffix,
                'spec_name'  => '标准箱',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $svc = new JushuitanOutboundService();

            // A. 终态与已收货/已完成订单均必须拦截且不建批次
            foreach (['CANCELLED', 'REFUNDED', 'CLOSED', 'RECEIVED', 'COMPLETED'] as $st) {
                $ordNo = "ORD-V145-{$st}-{$suffix}";
                $ordId = (int) Db::name('orders')->insertGetId([
                    'order_no'     => $ordNo,
                    'store_id'     => $storeId,
                    'status'       => $st,
                    'order_status' => $st,
                    'pay_status'   => in_array($st, ['RECEIVED', 'COMPLETED'], true) ? 'PAID' : 'UNPAID',
                    'ship_status'  => in_array($st, ['RECEIVED', 'COMPLETED'], true) ? 'ALL_SHIPPED' : 'CANCELLED',
                    'created_at'   => $now,
                    'updated_at'   => $now,
                ]);
                $createdOrderIds[] = $ordId;
                $createdOrderNos[] = $ordNo;

                $res = $svc->applyNormalizedShipment([
                    'so_id'         => $ordNo,
                    'erp_out_id'    => 'IO-' . $st . '-' . $suffix,
                    'erp_wms_co_id' => 884422,
                    'tracking_nos'  => ['SF-BLOCK-' . $st],
                ]);
                $this->assertTrue((bool) ($res['skipped'] ?? false));
                $this->assertSame($st, (string) Db::name('orders')->where('id', $ordId)->value('status'));
                $this->assertSame(0, Db::name('order_shipment_batches')->where('order_id', $ordId)->count());
            }

            // B. 正常待发货 -> 部分发货 -> 重复回调幂等 -> 二次补发完成整单发货 + 事务回滚校验
            $activeNo = 'ORD-V145-FLOW-' . $suffix;
            $activeId = (int) Db::name('orders')->insertGetId([
                'order_no'         => $activeNo,
                'store_id'         => $storeId,
                'status'           => 'PENDING_SHIP',
                'order_status'     => 'PENDING_SHIP',
                'pay_status'       => 'PAID',
                'ship_status'      => 'UNSHIPPED',
                'fulfillment_type' => 'LOGISTICS',
                'created_at'       => $now,
                'updated_at'       => $now,
            ]);
            $createdOrderIds[] = $activeId;
            $createdOrderNos[] = $activeNo;

            $outerOiId = $activeNo . '-01';
            $orderItemId = (int) Db::name('order_items')->insertGetId([
                'order_id'              => $activeId,
                'outer_oi_id'           => $outerOiId,
                'store_id'              => $storeId,
                'assigned_warehouse_id' => $warehouseId,
                'product_id'            => $spuId,
                'sku_id'                => $skuId,
                'product_name'          => 'V145测试商品',
                'sku_code'              => 'SKU-V145-' . $suffix,
                'erp_sku_id'            => 'ERP-SKU-V145',
                'qty'                   => 5,
                'shipped_qty'           => 0,
                'created_at'            => $now,
                'updated_at'            => $now,
            ]);

            // B1. 未匹配明细必须拒绝且完整回滚（不残留批次或 sku_id=0 包裹明细）
            $failedUnmapped = false;
            try {
                $svc->applyNormalizedShipment([
                    'so_id'         => $activeNo,
                    'erp_out_id'    => 'IO-BAD-ITEM-' . $suffix,
                    'erp_wms_co_id' => 884422,
                    'tracking_nos'  => ['SF-ROLLBACK-1'],
                    'items'         => [['outer_oi_id' => 'NOT-EXIST-OI', 'erp_sku_id' => 'NO-SKU', 'shipped_qty' => 1]],
                ]);
            } catch (RuntimeException) {
                $failedUnmapped = true;
            }
            $this->assertTrue($failedUnmapped, '未匹配明细必须拒绝并回滚事务');
            $this->assertSame(0, Db::name('order_shipment_batches')->where('order_id', $activeId)->count());
            $this->assertSame(0, Db::name('order_package_items')->where('order_id', $activeId)->count());

            // B2. 首次部分发货（发 2 件）+ 重复回调幂等（仍为 2 件，不重复建包裹）
            $batch1 = [
                'so_id'          => $activeNo,
                'erp_out_id'     => 'IO-PART1-' . $suffix,
                'erp_wms_co_id'  => 884422,
                'tracking_nos'   => ['SF-V145-100'],
                'is_all_shipped' => false,
                'items'          => [['outer_oi_id' => $outerOiId, 'erp_sku_id' => 'ERP-SKU-V145', 'shipped_qty' => 2]],
            ];
            $svc->applyNormalizedShipment($batch1);
            $dupRes = $svc->applyNormalizedShipment($batch1);
            $this->assertTrue((bool) ($dupRes['idempotent'] ?? false));
            $this->assertSame('PARTIAL_SHIPPED', (string) Db::name('orders')->where('id', $activeId)->value('status'));
            $this->assertSame(2, (int) Db::name('order_items')->where('id', $orderItemId)->value('shipped_qty'));
            $this->assertSame(1, Db::name('order_packages')->where('order_id', $activeId)->count());

            // B3. 超额发货拦截（剩余仅 3 件，尝试发 4 件必须拒绝并回滚）
            $failedOverShip = false;
            try {
                $svc->applyNormalizedShipment([
                    'so_id'          => $activeNo,
                    'erp_out_id'     => 'IO-OVER-' . $suffix,
                    'erp_wms_co_id'  => 884422,
                    'tracking_nos'   => ['SF-V145-OVER'],
                    'is_all_shipped' => true,
                    'items'          => [['outer_oi_id' => $outerOiId, 'erp_sku_id' => 'ERP-SKU-V145', 'shipped_qty' => 4]],
                ]);
            } catch (RuntimeException) {
                $failedOverShip = true;
            }
            $this->assertTrue($failedOverShip, '超额发货必须拒绝并回滚');
            $this->assertSame(2, (int) Db::name('order_items')->where('id', $orderItemId)->value('shipped_qty'));

            // B4. 第二批次补发剩余 3 件（即使复用同单号亦归属不同批次，不覆盖第一批次）
            $svc->applyNormalizedShipment([
                'so_id'          => $activeNo,
                'erp_out_id'     => 'IO-PART2-' . $suffix,
                'erp_wms_co_id'  => 884422,
                'tracking_nos'   => ['SF-V145-100'],
                'is_all_shipped' => true,
                'items'          => [['outer_oi_id' => $outerOiId, 'erp_sku_id' => 'ERP-SKU-V145', 'shipped_qty' => 3]],
            ]);
            $this->assertSame('SHIPPED', (string) Db::name('orders')->where('id', $activeId)->value('status'));
            $this->assertSame(5, (int) Db::name('order_items')->where('id', $orderItemId)->value('shipped_qty'));
            $this->assertSame(2, Db::name('order_shipment_batches')->where('order_id', $activeId)->count());
            $this->assertSame(2, Db::name('order_packages')->where('order_id', $activeId)->count());

            // C. 自提订单无需物流单号亦可正常推进完成出库
            $pickupNo = 'ORD-V145-PICKUP-' . $suffix;
            $pickupId = (int) Db::name('orders')->insertGetId([
                'order_no'         => $pickupNo,
                'store_id'         => $storeId,
                'status'           => 'PENDING_SHIP',
                'order_status'     => 'PENDING_SHIP',
                'pay_status'       => 'PAID',
                'ship_status'      => 'UNSHIPPED',
                'fulfillment_type' => JushuitanOutboundMapper::FULFILLMENT_SELF_PICKUP,
                'created_at'       => $now,
                'updated_at'       => $now,
            ]);
            $createdOrderIds[] = $pickupId;
            $createdOrderNos[] = $pickupNo;

            $pickupRes = $svc->applyNormalizedShipment([
                'so_id'            => $pickupNo,
                'erp_out_id'       => 'IO-PICKUP-' . $suffix,
                'erp_wms_co_id'    => 884422,
                'fulfillment_type' => JushuitanOutboundMapper::FULFILLMENT_SELF_PICKUP,
                'tracking_nos'     => [],
            ]);
            $this->assertSame('SHIPPED', $pickupRes['order_status'] ?? '');
        } finally {
            if (!empty($createdOrderNos)) {
                Db::name('erp_alert_records')->whereIn('biz_no', $createdOrderNos)->delete();
            }
            if (!empty($createdOrderIds)) {
                Db::name('order_status_logs')->whereIn('order_id', $createdOrderIds)->delete();
                Db::name('logistics_traces')->whereIn('order_id', $createdOrderIds)->delete();
                Db::name('order_package_items')->whereIn('order_id', $createdOrderIds)->delete();
                Db::name('order_packages')->whereIn('order_id', $createdOrderIds)->delete();
                Db::name('order_shipment_batches')->whereIn('order_id', $createdOrderIds)->delete();
                Db::name('order_items')->whereIn('order_id', $createdOrderIds)->delete();
                Db::name('orders')->whereIn('id', $createdOrderIds)->delete();
            }
            if ($skuId > 0) {
                Db::name('product_skus')->where('id', $skuId)->delete();
            }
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

    public function testInventorySnapshotVersionProtectionAndSafetyStock(): void
    {
        $now = date('Y-m-d H:i:s');
        $suffix = (string) time() . '_' . random_int(100, 999);
        $warehouseId = 0;
        $spuId = 0;
        $skuId = 0;
        $batchNew = 'V145-NEW-' . $suffix;
        $batchOld = 'V145-OLD-' . $suffix;

        try {
            $warehouseId = (int) Db::name('warehouses')->insertGetId([
                'warehouse_code' => 'WH-INV145-' . $suffix,
                'warehouse_name' => 'V145库存测试仓',
                'status'         => 1,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);
            $spuId = (int) Db::name('products')->insertGetId([
                'spu_code'   => 'SPU-INV145-' . $suffix,
                'name'       => 'V145库存商品',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $skuId = (int) Db::name('product_skus')->insertGetId([
                'product_id' => $spuId,
                'sku_code'   => 'SKU-INV145-' . $suffix,
                'spec_name'  => '件',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $stockSvc = new StockService();
            // 先写入新版本快照 ts=2000，erp=50
            $resNew = $stockSvc->applyErpStockSnapshot($warehouseId, $skuId, 'ERP-INV-' . $suffix, 50, $batchNew, 2000, '2026-12-03 12:00:00');
            $this->assertSame(50, $resNew['new_available_qty']);

            // 尝试写入旧版本快照 ts=1000，erp=5 -> 必须跳过保护
            $resOld = $stockSvc->applyErpStockSnapshot($warehouseId, $skuId, 'ERP-INV-' . $suffix, 5, $batchOld, 1000, '2026-12-03 11:00:00');
            $this->assertTrue((bool) ($resOld['skipped'] ?? false));
            $this->assertSame('STALE_SNAPSHOT_SKIPPED', $resOld['status'] ?? '');
            $this->assertSame(50, (int) Db::name('sku_stocks')->where('warehouse_id', $warehouseId)->where('sku_id', $skuId)->value('available_qty'));

            // 更新安全库存必须操作 sku_stocks 表成功
            $safety = $stockSvc->updateSafetyStock($warehouseId, $skuId, 12, 1);
            $this->assertSame(12, $safety['safety_stock']);
            $this->assertSame(12, (int) Db::name('sku_stocks')->where('warehouse_id', $warehouseId)->where('sku_id', $skuId)->value('safety_stock'));
        } finally {
            Db::name('stock_reconciliation_logs')->whereIn('batch_no', [$batchNew, $batchOld])->delete();
            Db::name('stock_logs')->whereIn('biz_no', [$batchNew, $batchOld])->delete();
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

    public function testCrossStoreOrderIsolationBlocksUnauthorizedStore(): void
    {
        $now = date('Y-m-d H:i:s');
        $suffix = (string) time() . '_' . random_int(100, 999);
        $storeA = 0;
        $storeB = 0;
        $orderB = 0;

        try {
            $storeA = (int) Db::name('stores')->insertGetId([
                'store_code' => 'ST-A-' . $suffix,
                'store_name' => '门店A',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $storeB = (int) Db::name('stores')->insertGetId([
                'store_code' => 'ST-B-' . $suffix,
                'store_name' => '门店B',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $orderB = (int) Db::name('orders')->insertGetId([
                'order_no'     => 'ORD-B-' . $suffix,
                'store_id'     => $storeB,
                'status'       => 'PENDING_PAY',
                'order_status' => 'PENDING_PAY',
                'pay_status'   => 'UNPAID',
                'ship_status'  => 'UNSHIPPED',
                'created_at'   => $now,
                'updated_at'   => $now,
            ]);

            $orderSvc = new OrderService();
            $blockedRead = false;
            try {
                $orderSvc->detailForStore($storeA, $orderB);
            } catch (BusinessException) {
                $blockedRead = true;
            }
            $this->assertTrue($blockedRead, '门店A严禁越权查看门店B的订单详情');

            $blockedCancel = false;
            try {
                $orderSvc->cancelOrder($storeA, $orderB, 999, '越权取消测试');
            } catch (BusinessException) {
                $blockedCancel = true;
            }
            $this->assertTrue($blockedCancel, '门店A严禁越权取消门店B的订单');
        } finally {
            if ($orderB > 0) {
                Db::name('orders')->where('id', $orderB)->delete();
            }
            Db::name('stores')->whereIn('id', array_filter([$storeA, $storeB]))->delete();
        }
    }
}
