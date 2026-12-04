<?php

declare(strict_types=1);

namespace tests\Unit;

use app\integration\Jushuitan\Mapper\JushuitanOutboundMapper;
use app\integration\Jushuitan\Webhook\JushuitanMessagePushAck;
use app\integration\Jushuitan\Webhook\JushuitanMessagePushVerifier;
use PHPUnit\Framework\TestCase;

/**
 * 第四阶段单元测试：logistics.upload 多包裹分仓映射、乱序状态防倒退、独立验签计算与官方回执格式
 */
final class JushuitanStage4LogisticsWebhookTest extends TestCase
{
    public function testMapsLogisticsUploadWithMultiPackageAndWarehouse(): void
    {
        $mapper = new JushuitanOutboundMapper();
        $mapped = $mapper->mapToNormalizedShipment([
            'so_id'             => 'B2B202611260001',
            'o_id'              => 998877,
            'io_id'             => 665544,
            'wms_co_id'         => 10201,
            'lc_id'             => 'SF',
            'logistics_company' => '顺丰速运',
            'l_id'              => 'SF100001',
            'ClusterInfos'      => [
                ['l_id' => 'SF100002'],
                ['l_id' => 'SF100003'],
            ],
            'is_send_all'       => false,
            'send_date'         => '2026-11-26 17:30:00',
            'items'             => [
                ['outer_oi_id' => '50001', 'sku_id' => 'JST-SKU-201', 'qty' => 2],
            ],
        ], 'logistics.upload');

        $this->assertSame('B2B202611260001', $mapped['so_id']);
        $this->assertSame(10201, $mapped['erp_wms_co_id']);
        $this->assertSame(['SF100001', 'SF100002', 'SF100003'], $mapped['tracking_nos']);
        $this->assertFalse($mapped['is_all_shipped']);
        $this->assertSame('50001', $mapped['items'][0]['outer_oi_id']);
    }

    public function testOutOfOrderStatusNeverDowngradesShippedToPartial(): void
    {
        $mapper = new JushuitanOutboundMapper();
        $this->assertSame('PARTIAL_SHIPPED', $mapper->resolveNextOrderStatus('PAID_PENDING_SHIP', false));
        $this->assertSame('SHIPPED', $mapper->resolveNextOrderStatus('PARTIAL_SHIPPED', true));
        // 乱序：订单已全部发货或已完成时，后到达的部分发货消息绝不能将状态倒退
        $this->assertSame('SHIPPED', $mapper->resolveNextOrderStatus('SHIPPED', false));
        $this->assertSame('COMPLETED', $mapper->resolveNextOrderStatus('COMPLETED', false));
    }

    public function testIndependentWebhookSignatureComputesDeterministically(): void
    {
        $verifier = new JushuitanMessagePushVerifier();
        $raw = '{"so_id":"B2B001","l_id":"SF100"}';
        $sigHmac = $verifier->computeExpectedSignature('hmac_sha256', 'independent_webhook_secret', [], $raw);
        $this->assertSame(hash_hmac('sha256', $raw, 'independent_webhook_secret'), $sigHmac);

        $sigMd5 = $verifier->computeExpectedSignature('md5_sorted_query_body', 'independent_webhook_secret', ['method' => 'logistics.upload', 'sign' => 'ignore_me'], $raw);
        $this->assertSame(32, strlen($sigMd5));
    }

    public function testOfficialAckFormatMatchesSpec(): void
    {
        $ack = new JushuitanMessagePushAck();
        $ok = $ack->success('logistics.upload');
        $this->assertSame('0', $ok['code']);
        $this->assertSame('执行成功', $ok['msg']);
    }
}
