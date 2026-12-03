<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Mapper;

use InvalidArgumentException;

/**
 * 聚水潭新版 OpenAPI 订单上传报文映射器 (/open/jushuitan/orders/upload)
 * 官方文档依据：https://openweb.jushuitan.com/dev-doc?docType=4&docId=18
 * 严格约束：
 * 1. biz 最外层由调用方组织为 JSON 数组（单批最多 50 单）；
 * 2. 仅使用官方文档确认字段，严禁私自增加未经确认的请求字段；
 * 3. shop_id 使用聚水潭商家自有商城店铺编号，so_id 使用商城唯一订单号；
 * 4. items[] 必须关联 outer_oi_id 并使用 erp_sku_mappings 中的 ERP 商品编码 sku_id；
 * 5. 已支付订单(WAIT_SELLER_SEND_GOODS)必须携带 pay 节点，且 pay.amount 与 pay_amount 保持精确一致。
 */
final class JushuitanOrderMapper
{
    public const STATUS_WAIT_SELLER_SEND = 'WAIT_SELLER_SEND_GOODS';

    /**
     * 将单笔已支付商城订单快照组装为 /open/jushuitan/orders/upload 的单元素结构
     *
     * @param int $shopId 聚水潭自有商城店铺编号
     * @param array $order orders 表记录
     * @param array $orderItems order_items 表记录列表
     * @param array<int, array> $skuMappings sku_id => erp_sku_mappings 记录
     * @param array $payment payment_orders 中已确认 PAID 的支付流水
     * @param array $store stores 表记录
     */
    public function mapSingleOrder(
        int $shopId,
        array $order,
        array $orderItems,
        array $skuMappings,
        array $payment,
        array $store = []
    ): array {
        if ($shopId <= 0) {
            throw new InvalidArgumentException('聚水潭店铺编号 shop_id 未配置或无效');
        }
        $soId = trim((string) ($order['order_no'] ?? ''));
        if ($soId === '') {
            throw new InvalidArgumentException('商城订单号 so_id 不能为空');
        }
        if (empty($orderItems)) {
            throw new InvalidArgumentException("订单 {$soId} 缺少商品明细");
        }

        $payAmount = round((float) ($order['payable_amount'] ?? 0), 2);
        $freight = round((float) ($order['freight_amount'] ?? 0), 2);
        $paidAt = trim((string) ($order['paid_at'] ?? ''));
        if ($paidAt === '') {
            throw new InvalidArgumentException("订单 {$soId} 尚未记录支付完成时间 paid_at，禁止按已支付状态上传");
        }

        $mappedItems = [];
        $itemsSum = 0.0;
        foreach ($orderItems as $item) {
            $localSkuId = (int) ($item['sku_id'] ?? 0);
            $mapping = $skuMappings[$localSkuId] ?? null;
            $erpSkuId = trim((string) ($mapping['erp_sku_id'] ?? ''));
            if ($erpSkuId === '') {
                throw new InvalidArgumentException("订单 {$soId} 中本地 SKU#{$localSkuId} 缺少聚水潭 erp_sku_id 映射");
            }

            $qty = max(1, (int) ($item['qty'] ?? 0));
            $basePrice = round((float) ($item['unit_price'] ?? 0), 2);
            $amount = round((float) ($item['subtotal_amount'] ?? ($basePrice * $qty)), 2);
            $itemsSum += $amount;

            $mappedItem = [
                'sku_id'      => $erpSkuId,
                'shop_sku_id' => (string) ($item['sku_code'] ?? $localSkuId),
                'name'        => mb_substr((string) ($item['product_name'] ?? $item['sku_name'] ?? ''), 0, 120),
                'amount'      => $amount,
                'base_price'  => $basePrice,
                'qty'         => $qty,
                'outer_oi_id' => trim((string) ($item['outer_oi_id'] ?? '')) !== '' ? trim((string) $item['outer_oi_id']) : sprintf('%s-%d', $soId, (int) ($item['id'] ?? 0)),
            ];
            if (!empty($item['spec_text'])) {
                $mappedItem['properties_value'] = mb_substr((string) $item['spec_text'], 0, 100);
            }
            if (!empty($item['product_image'])) {
                $mappedItem['pic'] = (string) $item['product_image'];
            }
            $mappedItems[] = $mappedItem;
        }

        // outer_pay_id 优先使用微信支付官方 transaction_id，缺失时回退商户支付单号 out_trade_no
        $outerPayId = trim((string) ($payment['wx_transaction_id'] ?? ''));
        if ($outerPayId === '') {
            $outerPayId = trim((string) ($payment['out_trade_no'] ?? $soId));
        }

        $storeName = trim((string) ($store['store_name'] ?? ''));
        $storeCode = trim((string) ($store['store_code'] ?? ''));
        $buyerId = $storeCode !== '' ? $storeCode : ('STORE_' . (int) ($order['store_id'] ?? 0));
        $payMode = (string) ($payment['pay_mode'] ?? 'SELF_MINIAPP');

        // 备注规范：将门店名称、代付标识与截单批次日期写入官方标准 remark / buyer_message，不虚构扩展字段
        $remarkParts = [];
        if ($storeName !== '') {
            $remarkParts[] = "门店:{$storeName}";
        }
        if ($payMode === 'PROXY_MINIAPP') {
            $remarkParts[] = '支付方式:微信小程序代付';
        }
        if (!empty($order['dispatch_batch_date'])) {
            $remarkParts[] = '配货批次:' . $order['dispatch_batch_date'];
        }
        if (round($itemsSum + $freight - $payAmount, 2) > 0.009) {
            $discount = round($itemsSum + $freight - $payAmount, 2);
            $remarkParts[] = sprintf('优惠减免:%.2f元', $discount);
        }

        $payload = [
            'shop_id'            => $shopId,
            'so_id'              => $soId,
            'order_date'         => (string) ($order['created_at'] ?? $paidAt),
            'shop_status'        => self::STATUS_WAIT_SELLER_SEND,
            'shop_buyer_id'      => $buyerId,
            'receiver_state'     => (string) ($order['receiver_province'] ?? ''),
            'receiver_city'      => (string) ($order['receiver_city'] ?? ''),
            'receiver_district'  => (string) ($order['receiver_district'] ?? ''),
            'receiver_address'   => (string) ($order['receiver_address'] ?? ''),
            'receiver_name'      => (string) ($order['receiver_name'] ?? ''),
            'receiver_mobile'    => (string) ($order['receiver_mobile'] ?? ''),
            'pay_amount'         => $payAmount,
            'freight'            => $freight,
            'remark'             => mb_substr(implode(' | ', $remarkParts), 0, 200),
            'buyer_message'      => mb_substr((string) ($order['buyer_remark'] ?? ''), 0, 200),
            'items'              => $mappedItems,
            'pay'                => [
                'outer_pay_id'   => $outerPayId,
                'pay_date'       => $paidAt,
                'payment'        => $payMode === 'PROXY_MINIAPP' ? '微信代付' : '微信支付',
                'seller_account' => (string) ($payment['mchid'] ?? 'WXPAY_MCH'),
                'buyer_account'  => (string) ($payment['payer_openid'] ?? $buyerId),
                'amount'         => $payAmount,
            ],
        ];

        return $payload;
    }

    /**
     * 解析 /open/jushuitan/orders/upload 响应中的 data.datas[] 明细（严禁仅凭 code=0 判定成功）
     *
     * @return array<string, array{issuccess:bool, o_id:string, msg:string}> keyed by so_id
     */
    public function parseUploadResponseDatas(mixed $data): array
    {
        $datas = is_array($data) && isset($data['datas']) && is_array($data['datas'])
            ? $data['datas']
            : [];

        $indexed = [];
        foreach ($datas as $row) {
            if (!is_array($row)) {
                continue;
            }
            $soId = (string) ($row['so_id'] ?? '');
            if ($soId === '') {
                continue;
            }
            $oId = (string) ($row['o_id'] ?? '');
            $isSuccess = (bool) ($row['issuccess'] ?? false) && $oId !== '' && $oId !== '0';
            $indexed[$soId] = [
                'issuccess' => $isSuccess,
                'o_id'      => $oId,
                'msg'       => (string) ($row['msg'] ?? ''),
            ];
        }

        return $indexed;
    }
}
