<?php

declare(strict_types=1);

namespace tests\Unit;

use app\common\exception\BusinessException;
use app\common\service\OrderNoGenerator;
use app\enum\OrderStateMachine;
use PHPUnit\Framework\TestCase;

final class OrderPayProTest extends TestCase
{
    public function testOrderStateMachineAllowsValidAndBlocksIllegalJump(): void
    {
        $this->assertTrue(OrderStateMachine::canTransition(OrderStateMachine::PENDING_PAY, OrderStateMachine::PENDING_SHIP));
        $this->assertTrue(OrderStateMachine::canTransition(OrderStateMachine::PENDING_PAY, OrderStateMachine::CANCELLED));
        $this->assertFalse(OrderStateMachine::canTransition(OrderStateMachine::CANCELLED, OrderStateMachine::PENDING_SHIP));

        $this->expectException(BusinessException::class);
        OrderStateMachine::assertTransition(OrderStateMachine::PENDING_PAY, OrderStateMachine::COMPLETED);
    }

    public function testOrderNoGeneratorProducesUniquePrefixedIds(): void
    {
        $no1 = OrderNoGenerator::generate('B2B');
        $no2 = OrderNoGenerator::generate('B2B');
        $this->assertStringStartsWith('B2B', $no1);
        $this->assertNotSame($no1, $no2);
        $this->assertLessThanOrEqual(41, strlen($no1)); // 严格满足聚水潭 so_id <= 41 长度约束
    }
}
