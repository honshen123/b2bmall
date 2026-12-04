<?php

declare(strict_types=1);

namespace tests\Unit;

use app\integration\Jushuitan\Legacy\JushuitanInventoryService;
use app\integration\Jushuitan\Legacy\JushuitanSignService;
use app\integration\Jushuitan\Service\JushuitanAfterSaleService;
use app\service\order\OrderService;
use PHPUnit\Framework\TestCase;

/**
 * V14.3 聚水潭 PSR-4 大小写统一与订单状态语义回归测试
 */
class V143OrderAndAutoloadTest extends TestCase
{
    public function testLegacyJushuitanClassesAutoloadCleanlyOnLinux(): void
    {
        $this->assertTrue(class_exists(JushuitanSignService::class));
        $this->assertTrue(class_exists(JushuitanInventoryService::class));
    }

    public function testOrderStatusAndShipStatusMappingAcrossAllStates(): void
    {
        $cancelled = OrderService::formatAdminOrderDto(['id' => 1, 'status' => 'CANCELLED', 'pay_status' => 'UNPAID', 'erp_push_status' => 'NOT_PUSHED']);
        $this->assertSame('CANCELLED', $cancelled['order_status']);
        $this->assertSame('CANCELLED', $cancelled['ship_status']);

        $partial = OrderService::formatAdminOrderDto(['id' => 2, 'status' => 'PARTIAL_SHIPPED', 'pay_status' => 'PAID', 'erp_push_status' => 'PUSHED']);
        $this->assertSame('PARTIAL', $partial['ship_status']);

        $shipped = OrderService::formatAdminOrderDto(['id' => 3, 'status' => 'SHIPPED', 'pay_status' => 'PAID', 'erp_push_status' => 'PUSHED']);
        $this->assertSame('SHIPPED', $shipped['ship_status']);

        $afterSale = OrderService::formatAdminOrderDto(['id' => 4, 'status' => 'AFTER_SALE', 'status_before_after_sale' => 'PENDING_SHIP', 'pay_status' => 'PAID', 'erp_push_status' => 'PUSHED']);
        $this->assertSame('AFTER_SALE', $afterSale['order_status']);
        $this->assertSame('PENDING_SHIP', JushuitanAfterSaleService::resolveEffectiveOrderStatus($afterSale));
    }
}
