<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Mapper;

/**
 * 聚水潭出库发货与物流消息映射器（V14.7 稳定包裹标识与多包裹明细强校验版）
 * 官方文档参考：
 * 1. 消息推送 method=logistics.upload / sync_shipped (https://openweb.jushuitan.com/message-doc?docType=shipped&docId=sync_shipped)
 * 2. 销售出库查询 /open/orders/out/simple/query (https://openweb.jushuitan.com/dev-doc?docType=8&docId=34)
 *
 * V14.7 严格约束：
 * - 优先使用 ERP 官方稳定包裹 ID (erp_package_id / package_id / sub_io_id / pack_id / wms_package_id)；
 * - 优先使用 ERP 官方稳定出库明细 ID (ioi_id / out_item_id / oi_id)；
 * - 严禁使用数组下标生成备用包裹 ID 作为长期幂等标识（避免回调乱序导致错绑）；
 * - 缺少稳定包裹标识时在映射结构中显式标记，由服务层转入 PENDING_VERIFY 待核实流程；
 * - 严格区分商城外部明细关联 ID (outer_oi_id) 与聚水潭内部明细 ID (oi_id / ioi_id)，绝不混用；
 * - 保留原始整型发货数量 qty，严禁使用 max(1, qty) 掩盖 <=0 的非法数量；
 * - 缺少商品明细时严禁默认 is_all_shipped = true；
 * - 终态与不可回退状态保护：CANCELLED / REFUNDED / CLOSED / PARTIAL_RECEIVED / RECEIVED / COMPLETED / SHIPPED。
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
     * 将单条物流推送消息或销售出库查询记录标准化为商城履约写入结构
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

        $fulfillmentType = $this->resolveFulfillmentType($payload, $lcId, $logisticsCompany);

        // 1. 解析顶层商品明细（严格保留原始 qty，分离 outer_oi_id 与 erp_oi_id/erp_out_item_id）
        $topItems = $this->normalizeItems(is_array($payload['items'] ?? null) ? $payload['items'] : []);

        // 2. 解析多包裹结构：严格提取 ERP 官方稳定包裹 ID，严禁使用数组下标生成备用包裹 ID
        $packages = [];
        $trackingNos = [];
        $hasMissingStablePackageId = false;

        if (!empty($payload['packages']) && is_array($payload['packages'])) {
            foreach ($payload['packages'] as $rawPkg) {
                if (!is_array($rawPkg)) {
                    continue;
                }
                $tNo = trim((string) ($rawPkg['tracking_no'] ?? $rawPkg['l_id'] ?? ''));
                $erpPkgId = $this->extractOfficialPackageId($rawPkg);
                if ($erpPkgId === '') {
                    $hasMissingStablePackageId = true;
                }
                $pkgItems = $this->normalizeItems(is_array($rawPkg['items'] ?? null) ? $rawPkg['items'] : []);
                if ($tNo !== '') {
                    $trackingNos[] = $tNo;
                }
                $packages[] = [
                    'erp_package_id'        => $erpPkgId,
                    'has_stable_package_id' => $erpPkgId !== '',
                    'tracking_no'           => $tNo,
                    'erp_lc_id'             => trim((string) ($rawPkg['lc_id'] ?? $rawPkg['logistics_code'] ?? $lcId)),
                    'logistics_company'     => trim((string) ($rawPkg['logistics_company'] ?? $rawPkg['lc_name'] ?? $logisticsCompany)),
                    'items'                 => $pkgItems,
                ];
            }
        } else {
            if ($mainTrackingNo !== '') {
                $trackingNos[] = $mainTrackingNo;
            }
            if (!empty($payload['ClusterInfos']) && is_array($payload['ClusterInfos'])) {
                foreach ($payload['ClusterInfos'] as $cluster) {
                    if (!is_array($cluster)) {
                        continue;
                    }
                    $cTrack = trim((string) ($cluster['l_id'] ?? $cluster['tracking_no'] ?? ''));
                    if ($cTrack !== '') {
                        $trackingNos[] = $cTrack;
                    }
                    $cItems = $this->normalizeItems(is_array($cluster['items'] ?? null) ? $cluster['items'] : []);
                    $cPkgId = $this->extractOfficialPackageId($cluster);
                    if (!empty($cItems) || $cPkgId !== '') {
                        if ($cPkgId === '') {
                            $hasMissingStablePackageId = true;
                        }
                        $packages[] = [
                            'erp_package_id'        => $cPkgId,
                            'has_stable_package_id' => $cPkgId !== '',
                            'tracking_no'           => $cTrack,
                            'erp_lc_id'             => trim((string) ($cluster['lc_id'] ?? $lcId)),
                            'logistics_company'     => trim((string) ($cluster['logistics_company'] ?? $logisticsCompany)),
                            'items'                 => $cItems,
                        ];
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
        }

        $trackingNos = array_values(array_unique(array_filter($trackingNos)));

        // 判断是否存在有效商品明细（顶层或任一包裹内）
        $hasPackageItems = false;
        foreach ($packages as $p) {
            if (!empty($p['items'])) {
                $hasPackageItems = true;
                break;
            }
        }
        $hasItems = !empty($topItems) || $hasPackageItems;

        // 严禁在缺少商品明细时默认 is_all_shipped = true
        $isAllShipped = false;
        if (array_key_exists('is_send_all', $payload)) {
            $rawFlag = $payload['is_send_all'];
            $isAllShipped = is_bool($rawFlag)
                ? $rawFlag
                : in_array(strtolower((string) $rawFlag), ['1', 'true', 'yes'], true);
        } elseif (isset($payload['is_part_ship'])) {
            $isAllShipped = !((bool) $payload['is_part_ship']);
        } elseif ($hasItems) {
            $isAllShipped = true;
        }

        return [
            'method'                        => $method,
            'so_id'                         => $soId,
            'erp_order_id'                  => $erpOrderId,
            'erp_out_id'                    => $erpOutId,
            'erp_wms_co_id'                 => $wmsCoId,
            'erp_lc_id'                     => $lcId,
            'logistics_company'             => $logisticsCompany,
            'fulfillment_type'              => $fulfillmentType,
            'tracking_nos'                  => $trackingNos,
            'packages'                      => $packages,
            'has_missing_stable_package_id' => $hasMissingStablePackageId,
            'has_items'                     => $hasItems,
            'is_all_shipped'                => $isAllShipped,
            'shipped_at'                    => $shippedAt,
            'items'                         => $topItems,
        ];
    }

    /**
     * 按优先级提取聚水潭官方稳定包裹唯一标识（绝不使用数组下标兜底）
     *
     * @param array<string, mixed> $rawPkg
     */
    private function extractOfficialPackageId(array $rawPkg): string
    {
        foreach (['erp_package_id', 'package_id', 'sub_io_id', 'pack_id', 'wms_package_id'] as $key) {
            $val = trim((string) ($rawPkg[$key] ?? ''));
            if ($val !== '') {
                return $val;
            }
        }
        return '';
    }

    /**
     * @param array<int, mixed> $rawItems
     * @return array<int, array<string, mixed>>
     */
    private function normalizeItems(array $rawItems): array
    {
        $items = [];
        foreach ($rawItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $erpOutItemId = '';
            foreach (['ioi_id', 'out_item_id', 'erp_out_item_id', 'oi_id'] as $idKey) {
                $v = trim((string) ($item[$idKey] ?? ''));
                if ($v !== '') {
                    $erpOutItemId = $v;
                    break;
                }
            }
            $items[] = [
                'outer_oi_id'     => trim((string) ($item['outer_oi_id'] ?? '')),
                'erp_oi_id'       => trim((string) ($item['oi_id'] ?? '')),
                'erp_out_item_id' => $erpOutItemId,
                'erp_sku_id'      => trim((string) ($item['sku_id'] ?? $item['erp_sku_id'] ?? '')),
                'shop_sku_id'     => trim((string) ($item['shop_sku_id'] ?? '')),
                'shipped_qty'     => array_key_exists('qty', $item)
                    ? (int) $item['qty']
                    : (array_key_exists('shipped_qty', $item) ? (int) $item['shipped_qty'] : 0),
            ];
        }
        return $items;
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
