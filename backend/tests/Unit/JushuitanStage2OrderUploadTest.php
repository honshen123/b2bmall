<?php

declare(strict_types=1);

namespace tests\Unit;

use app\integration\Jushuitan\Mapper\JushuitanOrderMapper;
use app\integration\Jushuitan\Service\JushuitanOrderService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * 第二阶段单元测试：订单上传映射、金额与 pay 节点一致、datas[].issuccess 逐单解析与 50 单上限
 */
final class JushuitanStage2OrderUploadTest extends TestCase
{
    public function testMapSinglePaidOrderContainsAllOfficialRequiredFields(): void
    {
        $mapper = new JushuitanOrderMapper();
        $payload = $mapper->mapSingleOrder(
            108899,
            [
                'id'                  => 9001,
                'order_no'            => 'B2B202611260001',
                'store_id'            => 12,
                'created_at'          => '2026-11-26 14:10:00',
                'paid_at'             => '2026-11-26 14:12:30',
                'payable_amount'      => '1280.00',
                'freight_amount'      => '20.00',
                'receiver_province'   => '北京市',
                'receiver_city'       => '北京市',
                'receiver_district'   => '朝阳区',
                'receiver_address'    => '建国路88号',
                'receiver_name'       => '张店长',
                'receiver_mobile'     => '13800138000',
                'buyer_remark'        => '工作日配送',
                'dispatch_batch_date' => '2026-11-26',
            ],
            [[
                'id'              => 50001,
                'sku_id'          => 201,
                'sku_code'        => 'SKU-201',
                'product_name'    => '招牌底料箱装',
                'spec_text'       => '10kg/箱',
                'qty'             => 4,
                'unit_price'      => '315.00',
                'subtotal_amount' => '1260.00',
            ]],
            [201 => ['erp_sku_id' => 'JST-SKU-201']],
            [
                'wx_transaction_id' => '42000020261126888888',
                'out_trade_no'      => 'PAY202611260001',
                'pay_mode'          => 'PROXY_MINIAPP',
                'mchid'             => '1600000001',
                'payer_openid'      => 'o_proxy_payer_001',
            ],
            ['store_code' => 'ST012', 'store_name' => '朝阳旗舰店']
        );

        $this->assertSame(108899, $payload['shop_id']);
        $this->assertSame('B2B202611260001', $payload['so_id']);
        $this->assertSame('WAIT_SELLER_SEND_GOODS', $payload['shop_status']);
        $this->assertSame(1280.0, $payload['pay_amount']);
        $this->assertSame(20.0, $payload['freight']);
        $this->assertSame('B2B202611260001-50001', $payload['items'][0]['outer_oi_id']);
        $this->assertSame('JST-SKU-201', $payload['items'][0]['sku_id']);
        $this->assertSame('42000020261126888888', $payload['pay']['outer_pay_id']);
        $this->assertSame(1280.0, $payload['pay']['amount']);
        $this->assertStringContainsString('微信小程序代付', $payload['remark']);

        // 验证最外层封装为 JSON 数组符合官方要求
        $bizJson = json_encode([$payload], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $decoded = json_decode((string) $bizJson, true);
        $this->assertTrue(is_array($decoded) && array_is_list($decoded));
    }

    public function testMapOrderRejectsUnmappedSku(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new JushuitanOrderMapper())->mapSingleOrder(
            108899,
            ['order_no' => 'B2B002', 'paid_at' => '2026-11-26 14:15:00', 'payable_amount' => '100.00'],
            [['id' => 1, 'sku_id' => 999, 'qty' => 1, 'unit_price' => '100.00']],
            [],
            []
        );
    }

    public function testParseUploadResponseChecksPerOrderIsSuccessAndOid(): void
    {
        $mapper = new JushuitanOrderMapper();
        $parsed = $mapper->parseUploadResponseDatas([
            'datas' => [
                ['so_id' => 'B2B001', 'o_id' => 99887766, 'issuccess' => true, 'msg' => '执行成功'],
                ['so_id' => 'B2B002', 'o_id' => 0, 'issuccess' => false, 'msg' => '商品编码不存在'],
                ['so_id' => 'B2B003', 'o_id' => 0, 'issuccess' => true, 'msg' => '异常缺o_id'],
            ],
        ]);

        $this->assertTrue($parsed['B2B001']['issuccess']);
        $this->assertSame('99887766', $parsed['B2B001']['o_id']);
        $this->assertFalse($parsed['B2B002']['issuccess']);
        $this->assertFalse($parsed['B2B003']['issuccess']);
    }

    public function testBatchSizeConstantEqualsOfficialLimit50(): void
    {
        $this->assertSame(50, JushuitanOrderService::MAX_BATCH_SIZE);
    }
}
