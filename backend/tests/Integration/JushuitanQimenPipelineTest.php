<?php

declare(strict_types=1);

namespace tests\Integration;

use app\integration\Jushuitan\Qimen\Dto\InternalOrderPushDTO;
use app\integration\Jushuitan\Qimen\Dto\QimenRequestDTO;
use app\integration\Jushuitan\Qimen\Dto\QimenResponseDTO;
use app\integration\Jushuitan\Qimen\Exception\QimenSpecPendingException;
use app\integration\Jushuitan\Qimen\Gateway\MockQimenGateway;
use app\integration\Jushuitan\Qimen\Gateway\PendingDocQimenGateway;
use PHPUnit\Framework\TestCase;

/**
 * 聚水潭奇门适配层与联调测试框架（PHPUnit 10）
 * 验证：
 * 1. PendingDocQimenGateway 严格阻断未确认文档的生产调用；
 * 2. MockQimenGateway 完整模拟正常推单、超时重试、业务拒单、签名校验与多包裹出库解析；
 * 3. InternalOrderPushDTO 完整承载支付快照与 SKU 映射字段。
 */
final class JushuitanQimenPipelineTest extends TestCase
{
    public function testPendingGatewayStrictlyBlocksUnverifiedCalls(): void
    {
        $this->expectException(QimenSpecPendingException::class);

        $gw = new PendingDocQimenGateway();
        $gw->send(new QimenRequestDTO('order_push', 'ORDER', 'B2B202611260001', 'ORDER_PUSH:1', []));
    }

    public function testMockGatewayNormalOrderPushReturnsErpOrderNo(): void
    {
        $gw = new MockQimenGateway();
        $dto = new InternalOrderPushDTO(
            orderId: 1001,
            orderNo: 'B2B202611260001',
            storeId: 10,
            storeCode: 'ST001',
            storeName: '朝阳旗舰店',
            orderStatus: 'PAID_PENDING_SHIP',
            paidAt: '2026-11-26 14:30:00',
            createdAt: '2026-11-26 14:25:00',
            goodsAmount: '1280.00',
            discountAmount: '0.00',
            freightAmount: '0.00',
            payableAmount: '1280.00',
            paymentOutTradeNo: 'PAY2026112614250001',
            wxTransactionId: '42000020261126999999',
            payMode: 'SELF_MINIAPP',
            receiverName: '张店长',
            receiverMobile: '13800138000',
            receiverProvince: '北京市',
            receiverCity: '北京市',
            receiverDistrict: '朝阳区',
            receiverAddress: '建国路88号',
            buyerRemark: '正常测试单',
            dispatchBatchDate: '2026-11-26',
            items: [[
                'outer_oi_id'     => '5001',
                'local_sku_id'    => 201,
                'erp_sku_id'      => 'JST-SKU-201',
                'erp_item_id'     => 'JST-ITEM-20',
                'sku_name'        => '招牌原料箱装 10kg',
                'qty'             => 4,
                'unit_price'      => '320.00',
                'subtotal_amount' => '1280.00',
            ]]
        );

        $resp = $gw->send(new QimenRequestDTO('order_push', 'ORDER', $dto->orderNo, 'ORDER_PUSH:1001', $dto->toArray()));

        $this->assertTrue($resp->success);
        $this->assertSame(200, $resp->httpStatus);
        $this->assertStringStartsWith('MOCK_ERP_', $resp->erpOrderNo);
        $this->assertSame(1, $gw->callCount);
    }

    public function testMockGatewaySimulatesRetryableTimeoutAndNonRetryableReject(): void
    {
        $gw = new MockQimenGateway();

        $timeoutResp = $gw->send(new QimenRequestDTO(
            'order_push',
            'ORDER',
            'B2B202611260002',
            'ORDER_PUSH:1002',
            ['buyer_remark' => '[MOCK_TIMEOUT] 演练网络超时']
        ));
        $this->assertFalse($timeoutResp->success);
        $this->assertTrue($timeoutResp->retryable);
        $this->assertSame(504, $timeoutResp->httpStatus);

        $rejectResp = $gw->send(new QimenRequestDTO(
            'order_push',
            'ORDER',
            'B2B202611260003',
            'ORDER_PUSH:1003',
            ['buyer_remark' => '[MOCK_REJECT] 演练业务拒单']
        ));
        $this->assertFalse($rejectResp->success);
        $this->assertFalse($rejectResp->retryable);
    }

    public function testMockCallbackSignatureAndMultiPackageOutboundParsing(): void
    {
        $gw = new MockQimenGateway();
        $rawBody = (string) json_encode([
            'event_id'              => 'OUT_EVT_9001',
            'order_no'              => 'B2B202611260001',
            'erp_order_no'          => 'MOCK_ERP_123456',
            'erp_outbound_no'       => 'IO202611260088',
            'erp_warehouse_code'    => 'WH_BJ_01',
            'erp_logistics_code'    => 'SF',
            'erp_logistics_company' => '顺丰速运',
            'tracking_no'           => 'SF1000000001',
            'sub_tracking_nos'      => ['SF1000000002'],
            'is_all_shipped'        => true,
            'shipped_at'            => '2026-11-26 17:10:00',
            'shipped_items'         => [['outer_oi_id' => '5001', 'erp_sku_id' => 'JST-SKU-201', 'shipped_qty' => 4]],
        ], JSON_UNESCAPED_UNICODE);

        $validSig = hash('sha256', $rawBody);
        $this->assertTrue($gw->verifyCallbackSignature(['X-Mock-Qimen-Sign' => $validSig], [], $rawBody));
        $this->assertFalse($gw->verifyCallbackSignature(['X-Mock-Qimen-Sign' => 'wrong_sig'], [], $rawBody));

        $outbound = $gw->parseInboundOutbound($rawBody);
        $this->assertSame('B2B202611260001', $outbound->orderNo);
        $this->assertSame('SF1000000001', $outbound->trackingNo);
        $this->assertCount(1, $outbound->subTrackingNos);
        $this->assertTrue($outbound->isAllShipped);
    }
}
