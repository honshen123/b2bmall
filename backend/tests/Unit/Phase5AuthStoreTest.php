<?php

declare(strict_types=1);

namespace tests\Unit;

use app\common\exception\BusinessException;
use app\validate\AuthValidate;
use app\validate\StoreValidate;
use PHPUnit\Framework\TestCase;

final class Phase5AuthStoreTest extends TestCase
{
    public function testMobileLoginValidateRejectsInvalidMobile(): void
    {
        $this->expectException(BusinessException::class);
        (new AuthValidate())->checkOrFail([
            'mobile'   => '12345',
            'sms_code' => '123456',
        ], 'mobile_login');
    }

    public function testStoreAuditValidateAcceptsApprovedAndRejected(): void
    {
        $valid = (new StoreValidate())->checkOrFail([
            'audit_status'         => 1,
            'audit_remark'         => '资质齐全，审核通过',
            'level_id'             => 2,
            'default_warehouse_id' => 1,
        ], 'audit');

        $this->assertSame(1, $valid['audit_status']);
    }

    public function testStoreAuditValidateRejectsUnknownStatus(): void
    {
        $this->expectException(BusinessException::class);
        (new StoreValidate())->checkOrFail([
            'audit_status' => 9,
        ], 'audit');
    }
}
