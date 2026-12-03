<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Mapper;

/**
 * 聚水潭出库发货与物流消息映射器
 * 兼容：
 * 1. 消息推送 method=logistics.upload 与 sync_shipped (https://openweb.jushuitan.com/message-doc?docType=shipped&docId=sync_shipped)
 * 2. 主动出库查询 /open/orders/out/simple/query (https://openweb.jushuitan.com/dev-doc?docType=8&docId=34)
 *
 * 严格约束（V14.5）：
 * - 严格区分商城外部明细关联ID (outer_oi_id) 与聚水潭内部明细ID (oi_id)，绝不混用；
 * - 保留原始整型发货数量 qty，严禁使用 max(1, qty) 掩盖 <=0 的非法数量；
 * - 明确区分履约方式 (LOGISTICS | SELF_PICKUP | NO_LOGISTICS)；
 * - 严格终态与不可回退状态保护：CANCELLED / REFUNDED / CLOSED / PARTIAL_RECEIVED / RECEIVED / COMPLETED / SHIPPED。
 */
final class JushuitanOutboundMapper
{
    public const FULFILLMENT_LOGISTICS    = 'LOGISTICS';
    public const FULFILLMENT_SELF_PICKUP  = 'SELF_PICKUP';
    public const FULFILLMENT_NO_LOGISTICS = 'NO_LOGISTICS';

    /** 严禁接收出库或推进发货的终态集合 */
    public const TERMINAL_BLOCKED_STATUSES = [
        'CANCELLED',
        'REFUNDED',
        'CLOSED',
    ];

    /** 已签收/已完结：不得被迟到 ERP 出库回调回退或覆盖 */
    public const DELIVERED_OR_COMPLETED_STATUSES = [
        'PARTIAL_RECEIVED',
        'RECEIVED',
        'COMPLETED',
    ];

    /** 允许执行出库状态推进或幂等/多包裹履约更新的合法来源状态 */
    public const ALLOWED_OUTBOUND_SOURCE_STATUSES = [
        'PAID',
        'PENDING_SHIP',
        'PAID_PENDING_SHIP',
        'ERP_PUSHED',
        'PARTIAL_SHIPPED',
        'SHIPPED',
    ];

    /**
     * 将单条物流推送消息或销售出库查询记录标准化为商城 6 表履约写入结构
     *
     * @param array<string, mixed> $payload
     */
    public function mapToNormalizedShipment(array $payload, string $method = 'logistics.upload'): array
    {
        $soId = trim((string) ($payload['so_id'] ?? $payload['online_order_id'] ?? ''));
        $erpOrderId = trim((string) ($payload['o_id'] ?? ''));
        $erpOutId = trim((string) ($payload['io_id'] ?? $payload['out_id'] ?? ''));
        $wmsCoId = (int) ($payload['wms_co_id'] ?? 0);
        $lcId = trim((string) ($payload['lc_id'] ?? $payload['logistics_code'] ?? ''));
        $logisticsCompany = trim((string) ($payload['logistics_company'] ?? $payload['lc_name'] ?? ''));
        $mainTrackingNo = trim((string) ($payload['l_id'] ?? $payload['tracking_no'] ?? ''));
        $shippedAt = trim((string) ($payload['send_date'] ?? $payload['io_date'] ?? $payload['modified'] ?? date('Y-m-d H:i:s')));

        // 履约方式识别：普通物流配送 | 门店自提 | 无需物流
        $fulfillmentType = $this->resolveFulfillmentType($payload, $lcId, $logisticsCompany);

        // 解析多包裹子单号（兼容官方 ClusterInfos[] 以及直接子单号数组）
        $trackingNos = [];
        if ($mainTrackingNo !== '') {
            $trackingNos[] = $mainTrackingNo;
        }
        if (!empty($payload['ClusterInfos']) && is_array($payload['ClusterInfos'])) {
            foreach ($payload['ClusterInfos'] as $cluster) {
                if (is_array($cluster) && !empty($cluster['l_id'])) {
                    $trackingNos[] = trim((string) $cluster['l_id']);
                }
            }
        }
        if (!empty($payload['sub_tracking_nos']) && is_array($payload['sub_tracking_nos'])) {
            foreach ($payload['sub_tracking_nos'] as $subNo) {
                $subNo = trim((string) $subNo);
                if ($subNo !== '') {
                    $trackingNos[] = $subNo;
                }
            }
        }
        $trackingNos = array_values(array_unique(array_filter($trackingNos)));

        // 解析本次发货商品明细：严格区分 outer_oi_id(商城外部明细ID) 与 erp_oi_id(ERP内部oi_id)，保留真实数量供 Service 校验
        $items = [];
        $rawItems = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        foreach ($rawItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $items[] = [
                'outer_oi_id' => trim((string) ($item['outer_oi_id'] ?? '')),
                'erp_oi_id'   => trim((string) ($item['oi_id'] ?? '')),
                'erp_sku_id'  => trim((string) ($item['sku_id'] ?? '')),
                'shop_sku_id' => trim((string) ($item['shop_sku_id'] ?? '')),
                'shipped_qty' => array_key_exists('qty', $item) ? (int) $item['qty'] : 0,
            ];
        }

        // 是否整单全部发货：兼容 is_send_all (bool / 1 / "true") 与 is_part_ship
        $isAllShipped = true;
        if (array_key_exists('is_send_all', $payload)) {
            $rawFlag = $payload['is_send_all'];
            $isAllShipped = is_bool($rawFlag)
                ? $rawFlag
                : in_array(strtolower((string) $rawFlag), ['1', 'true', 'yes'], true);
        } elseif (isset($payload['is_part_ship']) && (bool) $payload['is_part_ship']) {
            $isAllShipped = false;
        }

        return [
            'method'            => $method,
            'so_id'             => $soId,
            'erp_order_id'      => $erpOrderId,
            'erp_out_id'        => $erpOutId,
            'erp_wms_co_id'     => $wmsCoId,
            'erp_lc_id'         => $lcId,
            'logistics_company' => $logisticsCompany,
            'fulfillment_type'  => $fulfillmentType,
            'tracking_nos'      => $trackingNos,
            'is_all_shipped'    => $isAllShipped,
            'shipped_at'        => $shippedAt,
            'items'             => $items,
        ];
    }

    public function resolveFulfillmentType(array $payload, string $lcId, string $logisticsCompany): string
    {
        $explicit = strtoupper(trim((string) ($payload['fulfillment_type'] ?? $payload['delivery_type'] ?? '')));
        if (in_array($explicit, [self::FULFILLMENT_SELF_PICKUP, 'PICKUP', 'SELF_PICK'], true)) {
            return self::FULFILLMENT_SELF_PICKUP;
        }
        if (in_array($explicit, [self::FULFILLMENT_NO_LOGISTICS, 'NONE', 'VIRTUAL', 'NO_SHIP'], true)) {
            return self::FULFILLMENT_NO_LOGISTICS;
        }

        $lcUpper = strtoupper($lcId);
        if (in_array($lcUpper, ['SELF_PICKUP', 'ZITI', 'PICKUP'], true) || str_contains($logisticsCompany, '自提')) {
            return self::FULFILLMENT_SELF_PICKUP;
        }
        if (in_array($lcUpper, ['NO_LOGISTICS', 'NONE', 'WUXUWULIU'], true) || str_contains($logisticsCompany, '无需物流')) {
            return self::FULFILLMENT_NO_LOGISTICS;
        }

        return self::FULFILLMENT_LOGISTICS;
    }

    public function isTerminalBlockedStatus(string $status): bool
    {
        return in_array($status, self::TERMINAL_BLOCKED_STATUSES, true);
    }

    public function isDeliveredOrCompletedStatus(string $status): bool
    {
        return in_array($status, self::DELIVERED_OR_COMPLETED_STATUSES, true);
    }

    public function canAcceptOutbound(string $currentStatus): bool
    {
        return in_array($currentStatus, self::ALLOWED_OUTBOUND_SOURCE_STATUSES, true);
    }

    /**
     * 订单状态机保护：仅允许合法待发货/部分发货状态正向推进，绝不篡改终态或回退已收货/已完成订单
     */
    public function resolveNextOrderStatus(string $currentStatus, bool $isAllShipped): string
    {
        if (
            $this->isTerminalBlockedStatus($currentStatus)
            || $this->isDeliveredOrCompletedStatus($currentStatus)
            || $currentStatus === 'SHIPPED'
        ) {
            return $currentStatus;
        }
        if (!$this->canAcceptOutbound($currentStatus)) {
            return $currentStatus;
        }

        return $isAllShipped ? 'SHIPPED' : 'PARTIAL_SHIPPED';
    }
}
