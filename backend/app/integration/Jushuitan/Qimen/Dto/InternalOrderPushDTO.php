<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Qimen\Dto;

/**
 * 本商城「待推送 ERP 订单」内部领域标准 DTO
 * 说明：所有字段均为本商城数据库真实快照字段，待您提供奇门官方文档后由官方 Mapper 映射至奇门协议字段。
 */
final class InternalOrderPushDTO
{
    public function __construct(
        public readonly int $orderId,
        public readonly string $orderNo,
        public readonly int $storeId,
        public readonly string $storeCode,
        public readonly string $storeName,
        public readonly string $orderStatus,
        public readonly string $paidAt,
        public readonly string $createdAt,
        public readonly string $goodsAmount,
        public readonly string $discountAmount,
        public readonly string $freightAmount,
        public readonly string $payableAmount,
        public readonly string $paymentOutTradeNo,
        public readonly string $wxTransactionId,
        public readonly string $payMode,          // SELF_MINIAPP | PROXY_MINIAPP
        public readonly string $receiverName,
        public readonly string $receiverMobile,
        public readonly string $receiverProvince,
        public readonly string $receiverCity,
        public readonly string $receiverDistrict,
        public readonly string $receiverAddress,
        public readonly string $buyerRemark,
        public readonly string $dispatchBatchDate,
        public readonly array $items              // 每项含 local_sku_id, erp_sku_id, erp_item_id, sku_name, qty, unit_price, subtotal_amount, outer_oi_id
    ) {
    }

    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
