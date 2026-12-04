<?php

declare(strict_types=1);

namespace tests\Integration;

use app\integration\Jushuitan\Service\JushuitanOutboundService;
use app\service\payment\PaymentService;
use app\service\stock\StockService;
use app\service\system\SystemConfigService;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use think\facade\Db;

/**
 * V14.4 真实数据库集成测试（需在 RUN_DB_INTEGRATION=1 且连接 MySQL 8 + Redis 测试库时运行）
 * 覆盖：
 * 1. ERP 库存快照重算 (available = max(0, erp_reported - reserved - confirmed)) 与对账/库存流水落库
 * 2. 聚水潭出库回传幂等性、终态拦截、空 erp_out_id / 空物流单号拦截、未映射仓库严禁回退 1 号仓
 * 3. 已取消终态订单收到延迟微信支付成功通知时：严禁复活订单，标记 MANUAL_CHECK 并写入 CRITICAL 告警
 */
class V144DatabaseIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            $this->markTestSkipped('未设置 RUN_DB_INTEGRATION=1，跳过真实 MySQL/Redis 集成测试');
        }
    }

    public function testErpStockSnapshotCalibrationWithReservedAndConfirmed(): void
    {
        $now = date('Y-m-d H:i:s');
        $suffix = (string) time() . '_' . random_int(100, 999);
        $warehouseId = 0;
        $spuId = 0;
        $skuId = 0;
        $batchNo = 'V144-BATCH-' . $suffix;

        try {
            $warehouseId = (int) Db::name('warehouses')->insertGetId([
                'code' => 'WH-V144-' . $suffix,
                'name' => 'V144测试仓',
                'status'         => 1,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);
            $spuId = (int) Db::name('products')->insertGetId([
                'spu_code'   => 'SPU-V144-' . $suffix,
                'name'       => 'V144测试商品',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $skuId = (int) Db::name('product_skus')->insertGetId([
                'product_id' => $spuId,
                'sku_code'   => 'SKU-V144-' . $suffix,
                'spec_name'  => '默认规格',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            Db::name('sku_stocks')->insert([
                'warehouse_id'  => $warehouseId,
                'sku_id'        => $skuId,
                'erp_stock_qty' => 15,
                'reserved_qty'  => 3,
                'confirmed_qty' => 2,
                'available_qty' => 10,
                'allow_oversell'=> 0,
                'version'       => 1,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);

            $stockSvc = new StockService();
            $res = $stockSvc->applyErpStockSnapshot($warehouseId, $skuId, 'ERP-SKU-' . $suffix, 20, $batchNo);

            $this->assertSame(15, $res['new_available_qty']);
            $row = Db::name('sku_stocks')->where('warehouse_id', $warehouseId)->where('sku_id', $skuId)->find();
            $this->assertSame(20, (int) $row['erp_stock_qty']);
            $this->assertSame(15, (int) $row['available_qty']);

            $logCount = Db::name('stock_logs')
                ->where('warehouse_id', $warehouseId)
                ->where('sku_id', $skuId)
                ->where('biz_no', $batchNo)
                ->count();
            $this->assertSame(1, $logCount);

            $reconCount = Db::name('stock_reconciliation_logs')
                ->where('batch_no', $batchNo)
                ->where('sku_id', $skuId)
                ->count();
            $this->assertSame(1, $reconCount);
        } finally {
            if ($batchNo !== '') {
                Db::name('stock_reconciliation_logs')->where('batch_no', $batchNo)->delete();
                Db::name('stock_logs')->where('biz_no', $batchNo)->delete();
            }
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

    public function testOutboundGuardsAndIdempotency(): void
    {
        $now = date('Y-m-d H:i:s');
        $suffix = (string) time() . '_' . random_int(100, 999);
        $cancelledOrderNo = 'ORD-V144-CAN-' . $suffix;
        $activeOrderNo = 'ORD-V144-ACT-' . $suffix;
        $cancelledId = 0;
        $activeId = 0;
        $warehouseId = 0;
        $storeId = 0;

        try {
            $storeId = (int) Db::name('stores')->insertGetId([
                'store_code' => 'ST-V144-' . $suffix,
                'name' => 'V144测试门店',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $warehouseId = (int) Db::name('warehouses')->insertGetId([
                'code' => 'WH-V144-O-' . $suffix,
                'name' => 'V144发货测试仓',
                'erp_wms_co_id'  => 998877,
                'status'         => 1,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);
            $cancelledId = (int) Db::name('orders')->insertGetId([
                'order_no'     => $cancelledOrderNo,
                'store_id'             => $storeId,
                'primary_warehouse_id' => $warehouseId,
                'status'       => 'CANCELLED',
                'ship_status'  => 'CANCELLED',
                'pay_status'   => 'UNPAID',
                'total_amount' => 100.00,
                'payable_amount' => 100.00,
                'created_at'   => $now,
                'updated_at'   => $now,
            ]);
            $activeId = (int) Db::name('orders')->insertGetId([
                'order_no'             => $activeOrderNo,
                'store_id'             => $storeId,
                'primary_warehouse_id' => $warehouseId,
                'status'               => 'PENDING_SHIP',
                'order_status'         => 'PENDING_SHIP',
                'ship_status'          => 'UNSHIPPED',
                'pay_status'           => 'PAID',
                'total_amount'         => 200.00,
                'payable_amount'       => 200.00,
                'created_at'           => $now,
                'updated_at'           => $now,
            ]);
            $spuOutId = (int) Db::name('products')->insertGetId([
                'spu_code'   => 'SPU-V144-O-' . $suffix,
                'name'       => 'V144发货商品',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $skuOutId = (int) Db::name('product_skus')->insertGetId([
                'product_id' => $spuOutId,
                'sku_code'   => 'SKU-V144-O-' . $suffix,
                'spec_name'  => '箱',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $outerOiOut = $activeOrderNo . '-01';
            Db::name('order_items')->insert([
                'order_id'              => $activeId,
                'outer_oi_id'           => $outerOiOut,
                'store_id'              => $storeId,
                'assigned_warehouse_id' => $warehouseId,
                'product_id'            => $spuOutId,
                'sku_id'                => $skuOutId,
                'product_name'          => 'V144发货商品',
                'sku_code'              => 'SKU-V144-O-' . $suffix,
                'erp_sku_id'            => 'ERP-V144-OUT',
                'qty'                   => 4,
                'shipped_qty'           => 0,
                'created_at'            => $now,
                'updated_at'            => $now,
            ]);

            $svc = new JushuitanOutboundService();

            // 1. 终态订单拦截
            $r1 = $svc->applyNormalizedShipment([
                'so_id'        => $cancelledOrderNo,
                'erp_out_id'   => 'IO-CAN-1',
                'tracking_nos' => ['SF123456'],
            ]);
            $this->assertTrue((bool) ($r1['skipped'] ?? false));
            $this->assertSame('TERMINAL_ORDER_STATE', $r1['reason'] ?? '');

            // 2. 空 erp_out_id 拒绝
            $threwMissingOut = false;
            try {
                $svc->applyNormalizedShipment([
                    'so_id'        => $activeOrderNo,
                    'erp_out_id'   => '',
                    'tracking_nos' => ['SF123456'],
                ]);
            } catch (RuntimeException $e) {
                $threwMissingOut = true;
            }
            $this->assertTrue($threwMissingOut, '缺少 erp_out_id 必须抛出异常');

            // 3. 空物流单号不得推进为已发货
            $r3 = $svc->applyNormalizedShipment([
                'so_id'         => $activeOrderNo,
                'erp_out_id'    => 'IO-EMPTY-TRK',
                'erp_wms_co_id' => 998877,
                'tracking_nos'  => [],
                'items'         => [['outer_oi_id' => $outerOiOut, 'erp_sku_id' => 'ERP-V144-OUT', 'shipped_qty' => 4]],
            ]);
            $this->assertTrue((bool) ($r3['skipped'] ?? false));
            $this->assertSame('EMPTY_TRACKING_NO', $r3['reason'] ?? '');
            $orderAfterEmpty = Db::name('orders')->where('id', $activeId)->find();
            $this->assertSame('PENDING_SHIP', $orderAfterEmpty['status']);

            // 4. 未映射仓库严禁回退 1 号仓
            $threwUnmappedWh = false;
            try {
                $svc->applyNormalizedShipment([
                    'so_id'         => $activeOrderNo,
                    'erp_out_id'    => 'IO-BAD-WH',
                    'erp_wms_co_id' => 777666555,
                    'tracking_nos'  => ['SF999999'],
                ]);
            } catch (RuntimeException $e) {
                $threwUnmappedWh = true;
            }
            $this->assertTrue($threwUnmappedWh, '未映射 ERP 仓库编码必须抛出异常，严禁默认回退 1 号仓');

            // 5. 合法出库回传与重复回调幂等
            $payload = [
                'so_id'             => $activeOrderNo,
                'erp_out_id'        => 'IO-OK-' . $suffix,
                'erp_wms_co_id'     => 998877,
                'tracking_nos'      => ['SF-V144-001', 'SF-V144-002'],
                'logistics_company' => '顺丰速运',
                'is_all_shipped'    => true,
                'shipped_at'        => $now,
                'items'             => [['outer_oi_id' => $outerOiOut, 'erp_sku_id' => 'ERP-V144-OUT', 'shipped_qty' => 4]],
            ];
            $svc->applyNormalizedShipment($payload);
            $svc->applyNormalizedShipment($payload); // 重复投递

            $this->assertSame(1, Db::name('order_shipment_batches')->where('order_id', $activeId)->where('erp_io_id', 'IO-OK-' . $suffix)->count());
            $this->assertSame(2, Db::name('order_packages')->where('order_id', $activeId)->count());
            $orderShipped = Db::name('orders')->where('id', $activeId)->find();
            $this->assertSame('SHIPPED', $orderShipped['status']);
        } finally {
            Db::name('erp_alert_records')->whereIn('biz_no', [$cancelledOrderNo, $activeOrderNo])->delete();
            if ($activeId > 0) {
                Db::name('order_status_logs')->where('order_id', $activeId)->delete();
                Db::name('logistics_traces')->where('order_id', $activeId)->delete();
                Db::name('order_package_items')->where('order_id', $activeId)->delete();
                Db::name('order_packages')->where('order_id', $activeId)->delete();
                Db::name('order_shipment_batches')->where('order_id', $activeId)->delete();
                Db::name('order_items')->where('order_id', $activeId)->delete();
            }
            if (isset($skuOutId) && $skuOutId > 0) {
                Db::name('product_skus')->where('id', $skuOutId)->delete();
            }
            if (isset($spuOutId) && $spuOutId > 0) {
                Db::name('products')->where('id', $spuOutId)->delete();
            }
            Db::name('orders')->whereIn('id', array_filter([$cancelledId, $activeId]))->delete();
            if ($warehouseId > 0) {
                Db::name('warehouses')->where('id', $warehouseId)->delete();
            }
            if ($storeId > 0) {
                Db::name('stores')->where('id', $storeId)->delete();
            }
        }
    }

    public function testLateWechatPaymentOnCancelledOrderTriggersManualCheckAlert(): void
    {
        $now = date('Y-m-d H:i:s');
        $suffix = (string) time() . '_' . random_int(100, 999);
        $orderNo = 'ORD-V144-LATE-' . $suffix;
        $outTradeNo = 'PAY-V144-LATE-' . $suffix;
        $orderId = 0;
        $paymentId = 0;
        $storeId = 0;

        try {
            $cfg = new SystemConfigService();
            $origMchid = trim($cfg->getString('wxpay_mchid', ''));
            $origAppid = PaymentService::resolveExpectedAppid($cfg);
            $seededWxConfig = false;
            $mchid = $origMchid !== '' ? $origMchid : '1900000109';
            $appid = $origAppid !== '' ? $origAppid : 'wx_test_appid';
            if ($origMchid === '' || $origAppid === '') {
                $seededWxConfig = true;
                foreach (['wxpay_mchid' => $mchid, 'wxpay_appid' => $appid] as $ck => $cv) {
                    $exCfg = Db::name('system_configs')->where('config_key', $ck)->find();
                    if ($exCfg) {
                        Db::name('system_configs')->where('config_key', $ck)->update(['config_value' => $cv, 'updated_at' => $now]);
                    } else {
                        Db::name('system_configs')->insert(['config_group' => 'payment', 'config_key' => $ck, 'config_value' => $cv, 'value_type' => 'string', 'is_encrypted' => 0, 'created_at' => $now, 'updated_at' => $now]);
                    }
                }
                \think\facade\Cache::store('redis')->delete('sys:cfg:' . 'wxpay_mchid');
                \think\facade\Cache::store('redis')->delete('sys:cfg:' . 'wxpay_appid');
                \think\facade\Cache::store('redis')->delete('sys:cfg:' . 'wechat_miniapp_appid');
                $cfg->clearAllCache();
            }

            $storeId = (int) Db::name('stores')->insertGetId([
                'store_code' => 'ST-LATE-' . $suffix,
                'name' => 'V144延迟支付测试门店',
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $orderId = (int) Db::name('orders')->insertGetId([
                'order_no'     => $orderNo,
                'store_id'     => $storeId,
                'status'       => 'CANCELLED',
                'ship_status'  => 'CANCELLED',
                'pay_status'   => 'UNPAID',
                'total_amount' => 88.00,
                'payable_amount' => 88.00,
                'created_at'   => $now,
                'updated_at'   => $now,
            ]);
            $paymentId = (int) Db::name('payment_orders')->insertGetId([
                'out_trade_no' => $outTradeNo,
                'order_id'     => $orderId,
                'order_no'     => $orderNo,
                'store_id'     => $storeId,
                'pay_channel'  => 'WECHAT_MINIAPP',
                'amount'       => 88.00,
                'status'       => 'PENDING',
                'created_at'   => $now,
                'updated_at'   => $now,
            ]);

            $paySvc = new PaymentService();
            $res = $paySvc->settleVerifiedWechatTransaction([
                'trade_state'    => 'SUCCESS',
                'out_trade_no'   => $outTradeNo,
                'transaction_id' => 'WX_LATE_' . $suffix,
                'mchid'          => $mchid,
                'appid'          => $appid,
                'amount'         => ['total' => 8800],
            ], 'NOTIFY');

            $this->assertTrue((bool) ($res['late_on_terminal_order'] ?? false));

            $paymentRow = Db::name('payment_orders')->where('id', $paymentId)->find();
            $this->assertSame('MANUAL_CHECK', $paymentRow['status']);

            $orderRow = Db::name('orders')->where('id', $orderId)->find();
            $this->assertSame('CANCELLED', $orderRow['status']);

            $alertCount = Db::name('erp_alert_records')
                ->whereIn('biz_no', [$orderNo, $outTradeNo])
                ->where('alert_type', 'PAYMENT_LATE_ON_CANCELLED_ORDER')
                ->count();
            $this->assertGreaterThanOrEqual(1, $alertCount);
        } finally {
            Db::name('erp_alert_records')->whereIn('biz_no', [$orderNo, $outTradeNo])->delete();
            if ($paymentId > 0) {
                Db::name('payment_orders')->where('id', $paymentId)->delete();
            }
            if ($orderId > 0) {
                Db::name('orders')->where('id', $orderId)->delete();
            }
            if ($storeId > 0) {
                Db::name('stores')->where('id', $storeId)->delete();
            }
            if (!empty($seededWxConfig)) {
                Db::name('system_configs')->where('config_key', 'wxpay_mchid')->update(['config_value' => $origMchid, 'updated_at' => $now]);
                Db::name('system_configs')->where('config_key', 'wxpay_appid')->update(['config_value' => $origAppid, 'updated_at' => $now]);
                (new SystemConfigService())->clearAllCache();
            }
        }
    }
}
