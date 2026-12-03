<?php

declare(strict_types=1);

namespace tests\Unit;

use app\integration\Jushuitan\Mapper\JushuitanInventoryMapper;
use app\integration\Jushuitan\Mapper\JushuitanOutboundMapper;
use PHPUnit\Framework\TestCase;

/**
 * V14.5 订单状态机、出库明细映射、履约方式与库存口径纯单元测试（无容器依赖）
 */
class V145OutboundAndStateMachineTest extends TestCase
{
    public function testOrderStateMachineProtectsTerminalAndDeliveredStates(): void
    {
        $mapper = new JushuitanOutboundMapper();

        // 终态严禁推进为已发货
        foreach (['CANCELLED', 'REFUNDED', 'CLOSED'] as $terminal) {
            $this->assertTrue($mapper->isTerminalBlockedStatus($terminal));
            $this->assertFalse($mapper->canAcceptOutbound($terminal));
            $this->assertSame($terminal, $mapper->resolveNextOrderStatus($terminal, true));
            $this->assertSame($terminal, $mapper->resolveNextOrderStatus($terminal, false));
        }

        // 已签收/已完成严禁被迟到回调回退
        foreach (['PARTIAL_RECEIVED', 'RECEIVED', 'COMPLETED'] as $done) {
            $this->assertTrue($mapper->isDeliveredOrCompletedStatus($done));
            $this->assertFalse($mapper->canAcceptOutbound($done));
            $this->assertSame($done, $mapper->resolveNextOrderStatus($done, false));
            $this->assertSame($done, $mapper->resolveNextOrderStatus($done, true));
        }

        // 未支付订单不允许出库
        $this->assertFalse($mapper->canAcceptOutbound('PENDING_PAY'));
        $this->assertSame('PENDING_PAY', $mapper->resolveNextOrderStatus('PENDING_PAY', true));

        // 合法待发货/部分发货正向推进
        $this->assertSame('PARTIAL_SHIPPED', $mapper->resolveNextOrderStatus('PENDING_SHIP', false));
        $this->assertSame('SHIPPED', $mapper->resolveNextOrderStatus('PENDING_SHIP', true));
        $this->assertSame('SHIPPED', $mapper->resolveNextOrderStatus('PARTIAL_SHIPPED', true));
        $this->assertSame('SHIPPED', $mapper->resolveNextOrderStatus('SHIPPED', false));
    }

    public function testOutboundMapperSeparatesOuterOiIdAndPreservesRawQty(): void
    {
        $mapper = new JushuitanOutboundMapper();
        $mapped = $mapper->mapToNormalizedShipment([
            'so_id' => 'B2B202612030001',
            'io_id' => 'IO998811',
            'l_id'  => 'SF10001',
            'items' => [
                [
                    'oi_id'       => '999999', // ERP 内部明细ID，严禁充当 outer_oi_id
                    'outer_oi_id' => 'B2B202612030001-01',
                    'sku_id'      => 'ERP-SKU-01',
                    'qty'         => 0, // 非法 0 数量必须原样保留交由 Service 拦截，禁止 max(1, qty)
                ],
                [
                    'oi_id'  => '888888',
                    'sku_id' => 'ERP-SKU-02',
                    'qty'    => -3,
                ],
            ],
        ]);

        $this->assertSame('B2B202612030001-01', $mapped['items'][0]['outer_oi_id']);
        $this->assertSame('999999', $mapped['items'][0]['erp_oi_id']);
        $this->assertSame(0, $mapped['items'][0]['shipped_qty']);

        $this->assertSame('', $mapped['items'][1]['outer_oi_id']);
        $this->assertSame('888888', $mapped['items'][1]['erp_oi_id']);
        $this->assertSame(-3, $mapped['items'][1]['shipped_qty']);
    }

    public function testFulfillmentTypeResolution(): void
    {
        $mapper = new JushuitanOutboundMapper();

        $pickup = $mapper->mapToNormalizedShipment([
            'so_id' => 'B2B-PICKUP',
            'io_id' => 'IO-P1',
            'lc_id' => 'SELF_PICKUP',
        ]);
        $this->assertSame(JushuitanOutboundMapper::FULFILLMENT_SELF_PICKUP, $pickup['fulfillment_type']);

        $noLog = $mapper->mapToNormalizedShipment([
            'so_id'             => 'B2B-NOLOG',
            'io_id'             => 'IO-N1',
            'logistics_company' => '无需物流',
        ]);
        $this->assertSame(JushuitanOutboundMapper::FULFILLMENT_NO_LOGISTICS, $noLog['fulfillment_type']);

        $normal = $mapper->mapToNormalizedShipment([
            'so_id'             => 'B2B-LOG',
            'io_id'             => 'IO-L1',
            'logistics_company' => '顺丰速运',
            'l_id'              => 'SF888',
        ]);
        $this->assertSame(JushuitanOutboundMapper::FULFILLMENT_LOGISTICS, $normal['fulfillment_type']);
    }

    public function testStockServiceUsesSkuStocksNotNonExistentWarehouseStocks(): void
    {
        $code = (string) file_get_contents(dirname(__DIR__, 2) . '/app/service/stock/StockService.php');
        $this->assertStringNotContainsString("Db::name('warehouse_stocks')", $code);
        $this->assertStringContainsString("Db::name('sku_stocks')", $code);

        $invMapper = new JushuitanInventoryMapper();
        $alloc = $invMapper->calculateAllocatableQty(100, 15, 5, 10, 0, 0, 0, 10, ['deduct_pick_lock' => true]);
        $this->assertSame(70, $alloc);
        $this->assertSame(62, $invMapper->calculateMallFinalAvailable($alloc, 8));
    }
}
