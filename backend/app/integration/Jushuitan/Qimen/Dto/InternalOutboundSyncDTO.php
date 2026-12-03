<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Qimen\Dto;

/**
 * 聚水潭 ERP 出库与物流回传标准化内部 DTO
 * 用于将官方奇门回调/查询结果解耦后，写入本商城 6 表履约模型并推送至小程序端展示。
 */
final class InternalOutboundSyncDTO
{
    public function __construct(
        public readonly string $eventId,               // 奇门消息ID或出库批次唯一键（用于幂等）
        public readonly string $orderNo,               // 本商城订单号
        public readonly string $erpOrderNo,            // 聚水潭内部订单号
        public readonly string $erpOutboundNo,         // 聚水潭出库单号
        public readonly string $erpWarehouseCode,      // 聚水潭仓库编码
        public readonly string $erpLogisticsCode,      // 聚水潭物流公司编码
        public readonly string $erpLogisticsCompany,   // 聚水潭物流公司名称
        public readonly string $trackingNo,            // 主物流单号
        public readonly array $subTrackingNos,         // 多包裹子单号列表
        public readonly bool $isAllShipped,            // 是否整单已全部发货
        public readonly string $shippedAt,             // 出库发货时间 (Y-m-d H:i:s)
        public readonly array $shippedItems = [],      // 本次出库明细: [['erp_sku_id'=>'','shipped_qty'=>1,'outer_oi_id'=>'']]
        public readonly array $traces = []             // 可选物流轨迹节点
    ) {
    }
}
