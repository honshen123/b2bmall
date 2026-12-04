<?php

declare(strict_types=1);

namespace tests\Unit;

use app\integration\Jushuitan\Queue\JushuitanOutboundReconcileJob;
use app\integration\Jushuitan\Service\JushuitanAfterSaleService;
use app\service\order\OrderService;
use app\service\payment\PaymentService;
use PHPUnit\Framework\TestCase;

/**
 * V14.1 第二轮 P0/P1 行为级单元测试（非单纯字符串断言）
 */
class V141SecondRoundAuditTest extends TestCase
{
    public function testPaymentServiceUsesUnifiedSuccessStatusConstant(): void
    {
        $this->assertSame('SUCCESS', PaymentService::PAY_ORDER_STATUS_SUCCESS);
        $this->assertSame('DUPLICATE_PAID', PaymentService::PAY_ORDER_STATUS_DUPLICATE);
        $this->assertSame('CLOSED', PaymentService::PAY_ORDER_STATUS_CLOSED);
    }

    public function testAfterSaleResolvesEffectiveOriginalOrderStatusForPreShipIntercept(): void
    {
        // 申请售后后 orders.status 变为 AFTER_SALE，真实原状态为 PENDING_SHIP -> 必须解析为 PENDING_SHIP 以触发发货前拦截
        $unshippedInAfterSale = [
            'status'                   => 'AFTER_SALE',
            'status_before_after_sale' => 'PENDING_SHIP',
        ];
        $this->assertSame('PENDING_SHIP', JushuitanAfterSaleService::resolveEffectiveOrderStatus($unshippedInAfterSale));

        // 已发货订单申请售后 -> 必须解析为 SHIPPED，不得误触发发货前拦截
        $shippedInAfterSale = [
            'status'                   => 'AFTER_SALE',
            'status_before_after_sale' => 'SHIPPED',
        ];
        $this->assertSame('SHIPPED', JushuitanAfterSaleService::resolveEffectiveOrderStatus($shippedInAfterSale));

        // 非售后期间订单直接返回自身状态
        $normalOrder = ['status' => 'COMPLETED', 'status_before_after_sale' => ''];
        $this->assertSame('COMPLETED', JushuitanAfterSaleService::resolveEffectiveOrderStatus($normalOrder));
    }

    public function testOutboundReconcileJobExponentialBackoffSchedule(): void
    {
        $this->assertSame(30, JushuitanOutboundReconcileJob::calculateBackoffSeconds(1));
        $this->assertSame(60, JushuitanOutboundReconcileJob::calculateBackoffSeconds(2));
        $this->assertSame(120, JushuitanOutboundReconcileJob::calculateBackoffSeconds(3));
        $this->assertSame(240, JushuitanOutboundReconcileJob::calculateBackoffSeconds(4));
        $this->assertSame(480, JushuitanOutboundReconcileJob::calculateBackoffSeconds(5));
        $this->assertSame(1800, JushuitanOutboundReconcileJob::calculateBackoffSeconds(10));
    }

    public function testAdminOrderFiltersAndDtoNormalization(): void
    {
        $norm = OrderService::normalizeAdminOrderFilters([
            'order_status'    => 'PAID_PENDING_SHIP',
            'pay_status'      => 'PAID',
            'erp_sync_status' => 'FAILED',
            'ship_status'     => 'UNSHIPPED',
            'store_id'        => '101',
            'keyword'         => 'SO2026',
            'start_date'      => '2026-12-01',
            'end_date'        => '2026-12-03',
        ]);

        $this->assertSame(['PENDING_SHIP', 'PAID_PENDING_SHIP'], $norm['order_statuses']);
        $this->assertSame('PAID', $norm['pay_status']);
        $this->assertSame(['FAILED', 'MANUAL_INTERVENE', 'AUTH_ERROR'], $norm['erp_statuses']);
        $this->assertSame('UNSHIPPED', $norm['ship_status']);
        $this->assertSame('2026-12-01', $norm['start_date']);
        $this->assertSame('2026-12-03', $norm['end_date']);

        $dto = OrderService::formatAdminOrderDto([
            'id'              => 1,
            'status'          => 'PENDING_SHIP',
            'pay_status'      => 'PAID',
            'erp_push_status' => 'NOT_PUSHED',
        ]);
        $this->assertSame('PAID_PENDING_SHIP', $dto['order_status']);
        $this->assertSame('PENDING', $dto['erp_sync_status']);
        $this->assertSame('UNSHIPPED', $dto['ship_status']);

        $dtoShipped = OrderService::formatAdminOrderDto([
            'id'              => 2,
            'status'          => 'SHIPPED',
            'pay_status'      => 'PAID',
            'erp_push_status' => 'PUSHED',
        ]);
        $this->assertSame('SHIPPED', $dtoShipped['order_status']);
        $this->assertSame('SUCCESS', $dtoShipped['erp_sync_status']);
        $this->assertSame('SHIPPED', $dtoShipped['ship_status']);
    }
}
