<?php

declare(strict_types=1);

namespace tests\Unit;

use app\integration\Jushuitan\Queue\JushuitanOutboundReconcileJob;
use app\integration\Jushuitan\Service\JushuitanAfterSaleService;
use app\service\order\OrderService;
use app\service\payment\PaymentService;
use PHPUnit\Framework\TestCase;

/**
 * V14.2 发布阻断项单元测试（支付状态机、售后原状态、队列退避、订单筛选与 DTO）
 */
class V142ReleaseBlockerTest extends TestCase
{
    public function testPaymentOrderStatusConstantsAreConsistent(): void
    {
        $this->assertSame('INIT', PaymentService::PAY_ORDER_STATUS_INIT);
        $this->assertSame('SUCCESS', PaymentService::PAY_ORDER_STATUS_SUCCESS);
        $this->assertSame('DUPLICATE_PAID', PaymentService::PAY_ORDER_STATUS_DUPLICATE);
        $this->assertSame('CLOSED', PaymentService::PAY_ORDER_STATUS_CLOSED);
        $this->assertSame('MANUAL_CHECK', PaymentService::PAY_ORDER_STATUS_MANUAL_CHECK);
    }

    public function testAfterSaleResolvesEffectiveOrderStatusWithoutMisclassifyingShipped(): void
    {
        $this->assertSame('PENDING_SHIP', JushuitanAfterSaleService::resolveEffectiveOrderStatus([
            'status'                   => 'AFTER_SALE',
            'status_before_after_sale' => 'PENDING_SHIP',
        ]));
        $this->assertSame('SHIPPED', JushuitanAfterSaleService::resolveEffectiveOrderStatus([
            'status'                   => 'AFTER_SALE',
            'status_before_after_sale' => 'SHIPPED',
        ]));
    }

    public function testOutboundReconcileJobBackoffAndAlertTableSchema(): void
    {
        $this->assertSame(30, JushuitanOutboundReconcileJob::calculateBackoffSeconds(1));
        $this->assertSame(480, JushuitanOutboundReconcileJob::calculateBackoffSeconds(5));
        $jobSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/app/integration/Jushuitan/Queue/JushuitanOutboundReconcileJob.php');
        $this->assertStringContainsString("Db::name('erp_alert_records')", $jobSrc);
        $this->assertStringContainsString("'detail'", $jobSrc);
        $this->assertStringNotContainsString("Db::name('erp_alerts')", $jobSrc);
    }

    public function testOrderListAndDetailDtoConsistency(): void
    {
        $cancelled = OrderService::formatAdminOrderDto([
            'id'              => 9,
            'status'          => 'CANCELLED',
            'pay_status'      => 'UNPAID',
            'erp_push_status' => 'NOT_PUSHED',
        ]);
        $this->assertSame('CANCELLED', $cancelled['order_status']);
        $this->assertSame('CANCELLED', $cancelled['ship_status']);

        $norm = OrderService::normalizeAdminOrderFilters(['order_status' => 'PAID_PENDING_SHIP']);
        $this->assertNotContains('CANCELLED', $norm['order_statuses']);
    }
}
