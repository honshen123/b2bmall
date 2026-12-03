<?php

declare(strict_types=1);

namespace tests\Unit;

use app\common\exception\BusinessException;
use app\validate\CartPickingValidate;
use PHPUnit\Framework\TestCase;

final class Phase7CartPickingTest extends TestCase
{
    public function testHqReplaceValidateRequiresReasonAndVersion(): void
    {
        $valid = (new CartPickingValidate())->checkOrFail([
            'new_sku_id'     => 2001,
            'new_qty'        => 30,
            'replace_reason' => '青瓜味临时缺货，替换为同价白桃味',
            'version'        => 1,
        ], 'hq_replace');

        $this->assertSame(2001, $valid['new_sku_id']);
    }

    public function testStoreAdjustRejectsMissingVersion(): void
    {
        $this->expectException(BusinessException::class);
        (new CartPickingValidate())->checkOrFail([
            'qty' => 30,
        ], 'store_adjust');
    }
}
