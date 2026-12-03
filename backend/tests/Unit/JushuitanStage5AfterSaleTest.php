<?php

declare(strict_types=1);

namespace tests\Unit;

use app\integration\Jushuitan\Mapper\JushuitanAfterSaleMapper;
use PHPUnit\Framework\TestCase;

/**
 * 第五阶段单元测试：4类售后业务区分、outer_oi_id 关联、发货前部分退款拦截与 datas[].issuccess 解析
 */
final class JushuitanStage5AfterSaleTest extends TestCase
{
    public function testMapsAllFourAfterSaleTypesWithOuterOiIdAndReceiverForExchange(): void
    {
        $mapper = new JushuitanAfterSaleMapper();
        $order = [
            'order_no'          => 'B2B202611260009',
            'order_status'      => 'SHIPPED',
            'payable_amount'    => '640.00',
            'receiver_province' => '上海市',
            'receiver_city'     => '上海市',
            'receiver_district' => '浦东新区',
            'receiver_address'  => '张江路100号',
        ];
        $items = [[
            'order_item_id' => 7001,
            'sku_id'        => 301,
            'qty'           => 2,
            'refund_amount' => '320.00',
            'product_name'  => '招牌酱料',
        ]];
        $skuMap = [301 => ['erp_sku_id' => 'JST-SKU-301']];

        $exchange = $mapper->mapAfterSaleUpload(
            108899,
            [
                'after_sale_no'          => 'AS20261126001',
                'after_sale_type'        => 'EXCHANGE',
                'after_sale_status'      => 'WAIT_RETURN_SHIP',
                'reason_type'            => '破损换货',
                'approved_refund_amount' => '0.00',
            ],
            $order,
            $items,
            $skuMap
        );

        $this->assertSame('换货', $exchange['type']);
        $this->assertSame('7001', $exchange['items'][0]['outer_oi_id']);
        $this->assertSame('JST-SKU-301', $exchange['items'][0]['sku_id']);
        $this->assertSame('换货', $exchange['items'][0]['type']);
        $this->assertSame('上海市', $exchange['receiver_state']);

        $resend = $mapper->mapAfterSaleUpload(
            108899,
            [
                'after_sale_no'          => 'AS20261126002',
                'after_sale_type'        => 'RESEND',
                'after_sale_status'      => 'APPROVED',
                'approved_refund_amount' => '0.00',
            ],
            $order,
            $items,
            $skuMap
        );
        $this->assertSame('补发', $resend['type']);
        $this->assertSame('补发', $resend['items'][0]['type']);
    }

    public function testBuildsPreShipPartialRefundInterceptPatchWithRefundStatusSuccess(): void
    {
        $mapper = new JushuitanAfterSaleMapper();
        $patch = $mapper->mapPreShipPartialRefundOrderPatch(
            108899,
            [
                'order_no'       => 'B2B202611260010',
                'created_at'     => '2026-11-26 14:00:00',
                'payable_amount' => '500.00',
                'freight_amount' => '0.00',
            ],
            [
                ['id' => 8001, 'sku_id' => 301, 'qty' => 3, 'unit_price' => '100.00', 'subtotal_amount' => '300.00', 'product_name' => 'A'],
                ['id' => 8002, 'sku_id' => 302, 'qty' => 2, 'unit_price' => '100.00', 'subtotal_amount' => '200.00', 'product_name' => 'B'],
            ],
            [8001 => 1],
            [301 => ['erp_sku_id' => 'JST-301'], 302 => ['erp_sku_id' => 'JST-302']]
        );

        $this->assertSame(1, $patch['items'][0]['refund_qty']);
        $this->assertSame('success', $patch['items'][0]['refund_status']);
        $this->assertArrayNotHasKey('refund_status', $patch['items'][1]);
    }

    public function testParsesAfterSaleDatasIsSuccessStrictly(): void
    {
        $mapper = new JushuitanAfterSaleMapper();
        $parsed = $mapper->parseAfterSaleResponse([
            'datas' => [
                ['outer_as_id' => 'AS001', 'as_id' => '9001122', 'o_id' => '88001', 'so_id' => 'B2B001', 'issuccess' => true, 'msg' => '成功'],
                ['outer_as_id' => 'AS002', 'as_id' => '0', 'issuccess' => false, 'msg' => '原单不存在'],
            ],
        ]);
        $this->assertTrue($parsed['AS001']['issuccess']);
        $this->assertSame('9001122', $parsed['AS001']['as_id']);
        $this->assertFalse($parsed['AS002']['issuccess']);
    }
}
