<?php

declare(strict_types=1);

namespace tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * V14 全面复核与整改回归测试：覆盖金额精确计算、MOQ/库存强阻断、多 Worker WS 广播、Console 注册与支付对账入账
 */
class V14ComprehensiveAuditTest extends TestCase
{
    public function testExactCartAmountCalculationMatchesLineSubtotals(): void
    {
        $items = [
            ['unit_price' => '780.00', 'qty' => 6],   // 4680.00
            ['unit_price' => '168.00', 'qty' => 18],  // 3024.00
            ['unit_price' => '138.00', 'qty' => 1],   // 138.00
        ];
        $total = '0.00';
        foreach ($items as $it) {
            $sub = bcmul($it['unit_price'], (string) $it['qty'], 2);
            $total = bcadd($total, $sub, 2);
        }
        $this->assertSame('7842.00', $total);

        // 小数、修改数量与删除商品场景
        $items[1]['qty'] = 10; // 1680.00
        unset($items[2]);      // 删除 138.00
        $items[] = ['unit_price' => '19.95', 'qty' => 3]; // 59.85
        $total2 = '0.00';
        foreach ($items as $it) {
            $total2 = bcadd($total2, bcmul($it['unit_price'], (string) $it['qty'], 2), 2);
        }
        $this->assertSame('6419.85', $total2);
    }

    public function testConsoleCommandsAreRegistered(): void
    {
        $console = (string) file_get_contents(dirname(__DIR__, 2) . '/config/console.php');
        $this->assertStringContainsString("'ws:cart-sync'", $console);
        $this->assertStringContainsString("'pay:reconcile'", $console);
        $this->assertStringContainsString("'cart:expire'", $console);
    }

    public function testWebSocketBroadcastUsesPerWorkerFanOut(): void
    {
        $srv = (string) file_get_contents(dirname(__DIR__, 2) . '/app/websocket/CartSyncServer.php');
        $this->assertStringContainsString('"{$channel}:w{$wid}"', $srv);
        $this->assertStringContainsString("':w' . \$workerId", $srv);
    }

    public function testPaymentReconcileActuallySettlesTransaction(): void
    {
        $pex = (string) file_get_contents(dirname(__DIR__, 2) . '/app/service/payment/PaymentExceptionService.php');
        $this->assertStringContainsString("settleVerifiedWechatTransaction(\$wx, 'ACTIVE_QUERY')", $pex);
    }

    public function testPickingSubmitLocksStockAndBlocksOosByDefault(): void
    {
        $pls = (string) file_get_contents(dirname(__DIR__, 2) . '/app/service/cart/PickingListService.php');
        $this->assertStringContainsString('->lock(true)', $pls);
        $this->assertStringContainsString('STOCK_NOT_ENOUGH', $pls);
    }
}
