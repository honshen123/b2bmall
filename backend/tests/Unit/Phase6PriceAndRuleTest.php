<?php

declare(strict_types=1);

namespace tests\Unit;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use app\service\product\PriceEngineService;
use PHPUnit\Framework\TestCase;

final class Phase6PriceAndRuleTest extends TestCase
{
    public function testWholeCaseRuleAcceptsMultipleAndRejectsNonMultiple(): void
    {
        $engine = new PriceEngineService();
        $sku = [
            'spec_name'          => '白桃味 480ml (15瓶/箱)',
            'min_order_qty'      => 15,
            'case_pack_qty'      => 15,
            'is_whole_case_only' => 1,
            'order_step_qty'     => 15,
        ];

        $engine->validatePurchaseRule($sku, 30);
        $this->assertTrue(true);

        $this->expectException(BusinessException::class);
        $this->expectExceptionCode(ErrorCode::PICKING_RULE_VIOLATION->value);
        $engine->validatePurchaseRule($sku, 20);
    }

    public function testMoqRuleRejectsQuantityBelowMinimum(): void
    {
        $engine = new PriceEngineService();
        $sku = [
            'spec_name'          => '每日坚果 30袋/盒',
            'min_order_qty'      => 10,
            'case_pack_qty'      => 6,
            'is_whole_case_only' => 0,
            'order_step_qty'     => 1,
        ];

        $this->expectException(BusinessException::class);
        $engine->validatePurchaseRule($sku, 8);
    }

    public function testExactAmountMultiplication(): void
    {
        $this->assertSame('52.50', PriceEngineService::mulAmount('3.50', 15));
        $this->assertSame('580.00', PriceEngineService::mulAmount('58.00', 10));
    }
}
