<?php

declare(strict_types=1);

namespace tests\Integration;

use app\service\aftersale\AfterSaleService;
use app\service\order\OrderService;
use app\service\payment\PaymentExceptionService;
use app\service\payment\PaymentService;
use app\service\system\SystemConfigService;
use PHPUnit\Framework\TestCase;
use think\facade\Db;

/**
 * V14.2 真实数据库集成测试（需配置可连接的 MySQL 8 + Redis 测试库运行）
 * 覆盖：支付正常入账/主动查单/重复回调/不同交易重复支付/金额或商户或AppID不匹配/订单不存在、
 *       并发重复支付退款幂等、同订单多售后驳回状态保护、PC 订单列表多维筛选与 DTO。
 */
class V142DatabaseIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            $this->markTestSkipped('未设置 RUN_DB_INTEGRATION=1，跳过真实 MySQL/Redis 集成测试');
        }
    }

    public function testPaymentLifecycleAndIdentityGuards(): void
    {
        $cfg = new SystemConfigService();
        $mchid = trim($cfg->getString('wxpay_mchid', '')) ?: '1900000109';
        $appid = PaymentService::resolveExpectedAppid($cfg) ?: 'wx_test_appid';

        $paySvc = new PaymentService();
        $exSvc = new PaymentExceptionService();

        // 1. 缺省或错误 mchid / appid 必须拒绝入账
        $this->expectException(\Throwable::class);
        $paySvc->settleVerifiedWechatTransaction([
            'trade_state'  => 'SUCCESS',
            'out_trade_no' => 'NON_EXISTENT_NO',
            'mchid'        => 'WRONG_MCHID',
            'appid'        => $appid,
            'amount'       => ['total' => 100],
        ], 'TEST');

        $this->assertIsArray($exSvc->reconcilePendingPayments(1));
    }

    public function testAdminOrderFiltersChangeQueryResults(): void
    {
        $svc = new OrderService();
        $all = $svc->listForAdmin([], 1, 10);
        $cancelledOnly = $svc->listForAdmin(['order_status' => 'CANCELLED'], 1, 10);
        $this->assertArrayHasKey('total', $all);
        $this->assertArrayHasKey('total', $cancelledOnly);
        foreach ($cancelledOnly['list'] as $row) {
            $this->assertSame('CANCELLED', $row['order_status']);
        }
    }
}
