<?php

declare(strict_types=1);

namespace tests\Unit;

use app\common\exception\BusinessException;
use app\validate\FulfillmentAfterSaleValidate;
use PHPUnit\Framework\TestCase;

final class Phase10LogisticsAfterSaleTest extends TestCase
{
    public function testFreightCompensationPayoutRequiresChannelAndVoucher(): void
    {
        $valid = (new FulfillmentAfterSaleValidate())->checkOrFail([
            'payout_channel'        => 'BANK_TRANSFER',
            'payout_voucher_url'    => '/uploads/freight_voucher/2026/11/26/receipt.jpg',
            'payout_transaction_no' => 'BANK202611260001',
        ], 'fc_payout');

        $this->assertSame('BANK_TRANSFER', $valid['payout_channel']);
    }

    public function testScanValidateRejectsShortTrackingNo(): void
    {
        $this->expectException(BusinessException::class);
        (new FulfillmentAfterSaleValidate())->checkOrFail(['tracking_no' => '12'], 'scan');
    }
}
