<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Mapper;

use InvalidArgumentException;

/**
 * 聚水潭新版 OpenAPI 售后单上传映射器 (/open/aftersale/upload)
 * 官方文档依据：
 * - 售后单上传：https://openweb.jushuitan.com/dev-doc?docType=9&docId=41
 * - 售后流程规范：https://openweb.jushuitan.com/doc?docId=171
 * 严格支持：退货退款、仅退款、换货、补发、部分/整单退款、商品明细 outer_oi_id 关联与发货前拦截报文构造。
 */
final class JushuitanAfterSaleMapper
{
    /** 本商城售后类型 -> 聚水潭售后单 type 映射 */
    private const AFTER_SALE_TYPE_MAP = [
        'RETURN_REFUND' => '普通退货',
        'REFUND_ONLY'   => '仅退款',
        'EXCHANGE'      => '换货',
        'RESEND'        => '补发',
    ];

    /**
     * 组装 /open/aftersale/upload 单笔售后上传报文（外层由服务包成数组上传）
     */
    public function mapAfterSaleUpload(
        int $shopId,
        array $afterSale,
        array $order,
        array $asItems,
        array $skuMappings,
        int $defaultWarehouseType = 2,
        int $wmsCoId = 0
    ): array {
        if ($shopId <= 0) {
            throw new InvalidArgumentException('聚水潭店铺编号 shop_id 未配置');
        }
        $outerAsId = trim((string) ($afterSale['after_sale_no'] ?? ''));
        $soId = trim((string) ($order['order_no'] ?? ''));
        if ($outerAsId === '' || $soId === '') {
            throw new InvalidArgumentException('售后单号 outer_as_id 与原商城订单号 so_id 均不能为空');
        }
        if (empty($asItems)) {
            throw new InvalidArgumentException("售后单 {$outerAsId} 缺少商品明细");
        }

        $localType = strtoupper(trim((string) ($afterSale['after_sale_type'] ?? 'RETURN_REFUND')));
        $erpType = self::AFTER_SALE_TYPE_MAP[$localType] ?? '普通退货';
        $effectiveOrderStatus = \app\integration\Jushuitan\Service\JushuitanAfterSaleService::resolveEffectiveOrderStatus($order);
        $isUnshipped = in_array($effectiveOrderStatus, ['PENDING_SHIP', 'PAID_PENDING_SHIP'], true);

        $goodStatus = match (true) {
            $isUnshipped                                        => 'BUYER_NOT_RECEIVED',
            !empty($afterSale['return_tracking_no'])            => 'BUYER_RETURNED_GOODS',
            default                                             => 'BUYER_RECEIVED',
        };

        $localStatus = (string) ($afterSale['status'] ?? $afterSale['after_sale_status'] ?? '');
        $shopStatus = match ($localStatus) {
            'WAIT_RETURN_GOODS', 'WAIT_RETURN_SHIP'    => 'WAIT_BUYER_RETURN_GOODS',
            'WAIT_WAREHOUSE_RECEIVE', 'RETURN_SHIPPED' => 'WAIT_SELLER_CONFIRM_GOODS',
            'REFUNDING'                                => $isUnshipped ? 'WAIT_SELLER_AGREE' : 'WAIT_SELLER_CONFIRM_GOODS',
            'COMPLETED'                                => 'SUCCESS',
            default                                    => 'WAIT_SELLER_AGREE',
        };

        $itemTypeLabel = match ($localType) {
            'EXCHANGE' => '换货',
            'RESEND'   => '补发',
            default    => '退货',
        };

        $mappedItems = [];
        foreach ($asItems as $item) {
            $localSkuId = (int) ($item['sku_id'] ?? 0);
            $erpSkuId = trim((string) ($skuMappings[$localSkuId]['erp_sku_id'] ?? ''));
            if ($erpSkuId === '') {
                throw new InvalidArgumentException("售后单 {$outerAsId} 中 SKU#{$localSkuId} 缺少聚水潭 erp_sku_id 映射");
            }
            $outerOiId = trim((string) ($item['order_item_id'] ?? ''));
            if ($outerOiId === '') {
                throw new InvalidArgumentException("售后单 {$outerAsId} 商品明细缺少原订单行 outer_oi_id");
            }

            $mappedItem = [
                'outer_oi_id' => $outerOiId,
                'sku_id'      => $erpSkuId,
                'qty'         => max(1, (int) ($item['apply_qty'] ?? $item['qty'] ?? 1)),
                'amount'      => round((float) ($item['refund_amount'] ?? 0), 2),
                'type'        => $itemTypeLabel,
                'name'        => mb_substr((string) ($item['product_name'] ?? $item['sku_name'] ?? ''), 0, 120),
            ];
            if (!empty($item['product_image'])) {
                $mappedItem['pic'] = (string) $item['product_image'];
            }
            if (!empty($item['spec_text'])) {
                $mappedItem['properties_value'] = mb_substr((string) $item['spec_text'], 0, 100);
            }
            if (!empty($afterSale['reason_detail'])) {
                $mappedItem['des'] = mb_substr((string) $afterSale['reason_detail'], 0, 100);
            }
            $mappedItems[] = $mappedItem;
        }

        $payload = [
            'shop_id'           => $shopId,
            'outer_as_id'       => $outerAsId,
            'so_id'             => $soId,
            'type'              => $erpType,
            'shop_status'       => $shopStatus,
            'good_status'       => $goodStatus,
            'question_type'     => mb_substr((string) ($afterSale['reason_type'] ?? '售后申请'), 0, 64),
            'total_amount'      => round((float) ($order['payable_amount'] ?? 0), 2),
            'refund'            => round((float) ($afterSale['approved_refund_amount'] ?? 0), 2),
            'payment'           => 0.0,
            'warehouse_type'    => $defaultWarehouseType,
            'remark'            => mb_substr((string) ($afterSale['audit_remark'] ?? ''), 0, 200),
            'items'             => $mappedItems,
        ];

        if ($wmsCoId > 0) {
            $payload['wms_co_id'] = $wmsCoId;
        }
        if (!empty($afterSale['return_logistics_company'])) {
            $payload['logistics_company'] = (string) $afterSale['return_logistics_company'];
        }
        if (!empty($afterSale['return_tracking_no'])) {
            $payload['l_id'] = (string) $afterSale['return_tracking_no'];
        }
        // 换货或补发需携带收货地址以便 ERP 生成补发/换货出库单
        if (in_array($localType, ['EXCHANGE', 'RESEND'], true)) {
            $payload['receiver_state'] = (string) ($order['receiver_province'] ?? '');
            $payload['receiver_city'] = (string) ($order['receiver_city'] ?? '');
            $payload['receiver_district'] = (string) ($order['receiver_district'] ?? '');
            $payload['receiver_address'] = (string) ($order['receiver_address'] ?? '');
        }

        return $payload;
    }

    /**
     * 构造「发货前部分退款」的 ERP 订单明细退款拦截报文（遵循官方文档 /open/jushuitan/orders/upload refund_status 规则）
     */
    public function mapPreShipPartialRefundOrderPatch(
        int $shopId,
        array $order,
        array $allOrderItems,
        array $refundQtyByOrderItemId,
        array $skuMappings
    ): array {
        $items = [];
        foreach ($allOrderItems as $oi) {
            $oiId = (int) $oi['id'];
            $sid = (int) $oi['sku_id'];
            $erpSkuId = (string) ($skuMappings[$sid]['erp_sku_id'] ?? '');
            $refundQty = (int) ($refundQtyByOrderItemId[$oiId] ?? 0);

            $row = [
                'outer_oi_id' => (string) $oiId,
                'sku_id'      => $erpSkuId,
                'qty'         => (int) $oi['qty'],
                'base_price'  => round((float) $oi['unit_price'], 2),
                'amount'      => round((float) $oi['subtotal_amount'], 2),
                'name'        => mb_substr((string) ($oi['product_name'] ?? ''), 0, 120),
            ];
            if ($refundQty > 0) {
                $row['refund_qty'] = min((int) $oi['qty'], $refundQty);
                $row['refund_status'] = 'success';
            }
            $items[] = $row;
        }

        return [
            'shop_id'     => $shopId,
            'so_id'       => (string) $order['order_no'],
            'order_date'  => (string) $order['created_at'],
            'shop_status' => 'WAIT_SELLER_SEND_GOODS',
            'pay_amount'  => round((float) $order['payable_amount'], 2),
            'freight'     => round((float) ($order['freight_amount'] ?? 0), 2),
            'items'       => $items,
        ];
    }

    /**
     * 解析 /open/aftersale/upload 响应中的 data.datas[]（严禁仅凭 code=0 判定成功）
     *
     * @return array<string, array{issuccess:bool, as_id:string, o_id:string, so_id:string, msg:string}>
     */
    public function parseAfterSaleResponse(mixed $data): array
    {
        $datas = is_array($data) && isset($data['datas']) && is_array($data['datas'])
            ? $data['datas']
            : [];

        $result = [];
        foreach ($datas as $row) {
            if (!is_array($row)) {
                continue;
            }
            $outerAsId = trim((string) ($row['outer_as_id'] ?? ''));
            if ($outerAsId === '') {
                continue;
            }
            $asId = trim((string) ($row['as_id'] ?? ''));
            $result[$outerAsId] = [
                'issuccess' => (bool) ($row['issuccess'] ?? false) && $asId !== '' && $asId !== '0',
                'as_id'     => $asId,
                'o_id'      => trim((string) ($row['o_id'] ?? '')),
                'so_id'     => trim((string) ($row['so_id'] ?? '')),
                'msg'       => trim((string) ($row['msg'] ?? '')),
            ];
        }

        return $result;
    }
}
