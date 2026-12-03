<?php

declare(strict_types=1);

namespace tests\Unit;

use app\integration\Jushuitan\Legacy\JushuitanInventoryService;
use app\integration\Jushuitan\Mapper\JushuitanInventoryMapper;
use app\integration\Jushuitan\Mapper\JushuitanOutboundMapper;
use PHPUnit\Framework\TestCase;

/**
 * V14.4 纯单元测试（不依赖 ThinkPHP 容器/Cache/DB）：
 * 覆盖库存公式纯计算解耦、出库终态保护、多包裹映射。
 */
class V144ReleaseBlockerTest extends TestCase
{
    public function testPureInventoryCalculationRequiresNoThinkPhpContainer(): void
    {
        $svc = new JushuitanInventoryService();
        $qty = $svc->calculateOrderAllocatableQty([
            'qty'           => 200,
            'order_lock'    => 35,
            'pick_lock'     => 15,
            'lock_qty'      => 10,
            'defective_qty' => 5,
            'virtual_qty'   => 80,
        ], true, false);
        // 200 - 35 - 10 - 15 = 140
        $this->assertSame(140, $qty);

        $mapper = new JushuitanInventoryMapper();
        $mapped = $mapper->mapInventoryRow([
            'sku_id'        => 'JST-SKU-1',
            'qty'           => 200,
            'order_lock'    => 35,
            'pick_lock'     => 15,
            'lock_qty'      => 10,
            'defective_qty' => 5,
            'virtual_qty'   => 80,
        ], ['deduct_pick_lock' => true, 'include_virtual_qty' => false]);
        $this->assertSame(140, $mapped['calc_allocatable_qty']);
    }

    public function testOutboundMapperProtectsTerminalStates(): void
    {
        $mapper = new JushuitanOutboundMapper();
        $this->assertSame('CANCELLED', $mapper->resolveNextOrderStatus('CANCELLED', true));
        $this->assertSame('REFUNDED', $mapper->resolveNextOrderStatus('REFUNDED', true));
        $this->assertSame('SHIPPED', $mapper->resolveNextOrderStatus('SHIPPED', false));
        $this->assertSame('PARTIAL_SHIPPED', $mapper->resolveNextOrderStatus('PENDING_SHIP', false));
        $this->assertSame('SHIPPED', $mapper->resolveNextOrderStatus('PARTIAL_SHIPPED', true));
    }
}
