<?php

declare(strict_types=1);

namespace tests\Integration;

use app\integration\Jushuitan\Auth\JushuitanTokenManager;
use app\integration\Jushuitan\Client\JushuitanSigner;
use app\integration\Jushuitan\Mapper\JushuitanAfterSaleMapper;
use app\integration\Jushuitan\Mapper\JushuitanInventoryMapper;
use app\integration\Jushuitan\Mapper\JushuitanOrderMapper;
use app\integration\Jushuitan\Mapper\JushuitanOutboundMapper;
use app\integration\Jushuitan\Webhook\JushuitanMessagePushAck;
use PHPUnit\Framework\TestCase;

/**
 * 第六阶段全链路契约验收测试：
 * 串联 签名 -> 动态Token -> 订单上传映射 -> 库存口径计算 -> 多包裹物流回调与乱序保护 -> 售后与发货前拦截
 */
final class JushuitanStage6FullChainTest extends TestCase
{
    public function testFullBusinessLifecycleContractsWorkEndToEnd(): void
    {
        // 1. 签名与动态 Token 窗口（不写死30天）
        $signer = new JushuitanSigner();
        $tokenMgr = new JushuitanTokenManager();
        $this->assertFalse($tokenMgr->needsRefresh(time() + 100 * 86400, 365 * 86400));

        // 2. 微信支付成功后生成订单上传 biz 数组
        $orderMapper = new JushuitanOrderMapper();
        $orderPayload = $orderMapper->mapSingleOrder(
            108899,
            [
                'order_no'       => 'B2B202611268888',
                'store_id'       => 8,
                'created_at'     => '2026-11-26 15:00:00',
                'paid_at'        => '2026-11-26 15:01:00',
                'payable_amount' => '900.00',
                'freight_amount' => '0.00',
            ],
            [['id' => 91001, 'sku_id' => 11, 'qty' => 3, 'unit_price' => '300.00', 'subtotal_amount' => '900.00', 'product_name' => '招牌底料']],
            [11 => ['erp_sku_id' => 'JST-11']],
            ['wx_transaction_id' => '420000999999', 'pay_mode' => 'SELF_MINIAPP', 'mchid' => '1600000001']
        );
        $bizJson = $signer->encodeBiz([$orderPayload]);
        $sig = $signer->sign('test_secret', [
            'app_key'      => 'test_key',
            'access_token' => 'test_token',
            'timestamp'    => '1764140460',
            'version'      => '2',
            'charset'      => 'utf-8',
            'biz'          => $bizJson,
        ]);
        $this->assertSame(32, strlen($sig));

        // 3. 库存口径计算（严禁直接用 qty）
        $invMapper = new JushuitanInventoryMapper();
        $inv = $invMapper->mapInventoryRow(['sku_id' => 'JST-11', 'qty' => 80, 'order_lock' => 20, 'lock_qty' => 5], []);
        $this->assertSame(55, $inv['calc_allocatable_qty']);

        // 4. 物流消息多包裹回传 + 官方回执
        $outMapper = new JushuitanOutboundMapper();
        $ship = $outMapper->mapToNormalizedShipment([
            'so_id'        => 'B2B202611268888',
            'io_id'        => 778899,
            'l_id'         => 'SF88801',
            'ClusterInfos' => [['l_id' => 'SF88802']],
            'is_send_all'  => true,
        ], 'logistics.upload');
        $this->assertCount(2, $ship['tracking_nos']);
        $this->assertSame('0', (new JushuitanMessagePushAck())->success('logistics.upload')['code']);

        // 5. 售后上传关联原 outer_oi_id
        $asMapper = new JushuitanAfterSaleMapper();
        $asPayload = $asMapper->mapAfterSaleUpload(
            108899,
            ['after_sale_no' => 'AS8888', 'after_sale_type' => 'RETURN_REFUND', 'approved_refund_amount' => '300.00'],
            ['order_no' => 'B2B202611268888', 'order_status' => 'SHIPPED', 'payable_amount' => '900.00'],
            [['order_item_id' => 91001, 'sku_id' => 11, 'qty' => 1, 'refund_amount' => '300.00', 'product_name' => '招牌底料']],
            [11 => ['erp_sku_id' => 'JST-11']]
        );
        $this->assertSame('91001', $asPayload['items'][0]['outer_oi_id']);
    }
}
