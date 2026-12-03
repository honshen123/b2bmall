<?php

declare(strict_types=1);

namespace tests\Unit;

use app\integration\Jushuitan\Mapper\JushuitanInventoryMapper;
use app\integration\Jushuitan\Mapper\JushuitanProductMapper;
use PHPUnit\Framework\TestCase;

/**
 * 第三阶段单元测试：可售库存口径计算（严禁直接用 qty）、防归零结构校验、7天窗口切片与商品资料映射
 */
final class JushuitanStage3InventoryTest extends TestCase
{
    public function testNeverUsesRawQtyDirectlyAsSellableStock(): void
    {
        $mapper = new JushuitanInventoryMapper();
        $row = [
            'sku_id'        => 'JST-SKU-100',
            'i_id'          => 'JST-ITEM-10',
            'qty'           => 100,
            'order_lock'    => 30,
            'pick_lock'     => 10,
            'virtual_qty'   => 15,
            'purchase_qty'  => 20,
            'return_qty'    => 5,
            'in_qty'        => 8,
            'defective_qty' => 3,
            'lock_qty'      => 5,
            'modified'      => '2026-11-26 15:00:00',
            'ts'            => 1764140400,
        ];

        // 默认口径：qty(100) - order_lock(30) - lock_qty(5) = 65（绝不是 100）
        $mappedDefault = $mapper->mapInventoryRow($row, []);
        $this->assertSame(65, $mappedDefault['calc_allocatable_qty']);
        $this->assertNotSame(100, $mappedDefault['calc_allocatable_qty']);

        // 开启扣减拣货锁定 + 计入虚拟库存：65 - 10 + 15 = 70
        $mappedCustom = $mapper->mapInventoryRow($row, [
            'deduct_pick_lock'    => true,
            'include_virtual_qty' => true,
        ]);
        $this->assertSame(70, $mappedCustom['calc_allocatable_qty']);
    }

    public function testNegativeStockFloorsAtZeroAndPreservesLocalReservedQty(): void
    {
        $mapper = new JushuitanInventoryMapper();
        $alloc = $mapper->calculateAllocatableQty(10, 15, 5, 0, 0, 0, 0, 0, ['deduct_pick_lock' => true]);
        $this->assertSame(0, $alloc);

        // ERP 可售 50，商城已有 12 件待支付 15 分钟预占 -> 商城最终可售 38
        $this->assertSame(38, $mapper->calculateMallFinalAvailable(50, 12));
        $this->assertSame(0, $mapper->calculateMallFinalAvailable(5, 12));
    }

    public function testExtractInventoryListRejectsMalformedPayloadToPreventZeroWipe(): void
    {
        $mapper = new JushuitanInventoryMapper();
        $this->assertFalse($mapper->extractInventoryList(null)['valid']);
        $this->assertFalse($mapper->extractInventoryList(['other_field' => []])['valid']);

        $ok = $mapper->extractInventoryList(['inventorys' => [['sku_id' => 'A1', 'qty' => 20]], 'has_next' => true]);
        $this->assertTrue($ok['valid']);
        $this->assertCount(1, $ok['items']);
        $this->assertTrue($ok['has_next']);
    }

    public function testIncrementalWindowSplitsIntoMax7DayChunks(): void
    {
        $mapper = new JushuitanInventoryMapper();
        $windows = $mapper->splitTimeWindow('2026-11-01 00:00:00', '2026-11-16 00:00:00', 7);
        $this->assertCount(3, $windows);
        $this->assertSame('2026-11-01 00:00:00', $windows[0]['begin']);
        $this->assertSame('2026-11-08 00:00:00', $windows[0]['end']);
        $this->assertSame('2026-11-16 00:00:00', $windows[2]['end']);
    }

    public function testProductMapperParsesSkuQueryDatas(): void
    {
        $mapper = new JushuitanProductMapper();
        $list = $mapper->parseSkuQueryResponse([
            'datas' => [
                ['sku_id' => 'JST-01', 'i_id' => 'ITEM-01', 'name' => '火锅底料', 'properties_value' => '10kg/箱', 'enabled' => 1],
            ],
        ]);
        $this->assertCount(1, $list);
        $this->assertSame('JST-01', $list[0]['erp_sku_id']);
        $this->assertTrue($list[0]['enabled']);
    }
}
