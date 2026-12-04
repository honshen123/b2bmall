<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Mapper;

/**
 * 聚水潭库存查询 (/open/inventory/query) 响应映射与可售库存口径计算器
 * 官方文档依据：https://openweb.jushuitan.com/doc?docId=302
 * 严格约束：
 * 1. 严禁直接将 qty 当作可售库存；
 * 2. 完整区分 qty、order_lock、pick_lock、virtual_qty、purchase_qty、return_qty、in_qty、defective_qty、lock_qty；
 * 3. 可售库存口径严格遵循后台 erp_integrations.inventory_rule_json，与商家聚水潭线上同步公式一致。
 */
final class JushuitanInventoryMapper
{
    /**
     * 解析 /open/inventory/query 单行库存记录并按商家配置口径计算可售库存
     *
     * @param array<string, mixed> $row ERP 返回的单条库存记录
     * @param array<string, mixed> $rule erp_integrations.inventory_rule_json
     */
    public function mapInventoryRow(array $row, array $rule = []): array
    {
        $qty = (int) ($row['qty'] ?? 0);
        $orderLock = (int) ($row['order_lock'] ?? 0);
        $pickLock = (int) ($row['pick_lock'] ?? 0);
        $virtualQty = (int) ($row['virtual_qty'] ?? 0);
        $purchaseQty = (int) ($row['purchase_qty'] ?? 0);
        $returnQty = (int) ($row['return_qty'] ?? 0);
        $inQty = (int) ($row['in_qty'] ?? 0);
        $defectiveQty = (int) ($row['defective_qty'] ?? 0);
        $lockQty = (int) ($row['lock_qty'] ?? 0);

        $allocatable = $this->calculateAllocatableQty(
            $qty,
            $orderLock,
            $pickLock,
            $virtualQty,
            $purchaseQty,
            $returnQty,
            $inQty,
            $lockQty,
            $rule
        );

        return [
            'erp_sku_id'           => trim((string) ($row['sku_id'] ?? '')),
            'erp_i_id'             => trim((string) ($row['i_id'] ?? '')),
            'erp_qty'              => $qty,
            'erp_order_lock'       => $orderLock,
            'erp_pick_lock'        => $pickLock,
            'erp_virtual_qty'      => $virtualQty,
            'erp_purchase_qty'     => $purchaseQty,
            'erp_return_qty'       => $returnQty,
            'erp_in_qty'           => $inQty,
            'erp_defective_qty'    => $defectiveQty,
            'erp_lock_qty'         => $lockQty,
            'calc_allocatable_qty' => $allocatable,
            'erp_modified'         => !empty($row['modified']) ? (string) $row['modified'] : null,
            'erp_ts'               => (int) ($row['ts'] ?? 0),
        ];
    }

    /**
     * 按配置口径计算订单可配货/同步线上可售数（严禁直接返回 qty）
     * 基础公式：qty - order_lock - lock_qty
     * 可选开关（与聚水潭 ERP 后台线上库存同步设置对齐）：
     * - deduct_pick_lock: 扣减拣货锁定 pick_lock
     * - include_virtual_qty: 计入虚拟库存 virtual_qty
     * - include_purchase_qty: 计入采购在途 purchase_qty
     * - include_return_qty: 计入销退入库 return_qty
     * - include_in_qty: 计入调拨在途 in_qty
     */
    public function calculateAllocatableQty(
        int $qty,
        int $orderLock,
        int $pickLock,
        int $virtualQty,
        int $purchaseQty,
        int $returnQty,
        int $inQty,
        int $lockQty,
        array $rule = []
    ): int {
        $calc = $qty - $orderLock - $lockQty;

        if (!empty($rule['deduct_pick_lock'])) {
            $calc -= $pickLock;
        }
        if (!empty($rule['include_virtual_qty'])) {
            $calc += $virtualQty;
        }
        if (!empty($rule['include_purchase_qty'])) {
            $calc += $purchaseQty;
        }
        if (!empty($rule['include_return_qty'])) {
            $calc += $returnQty;
        }
        if (!empty($rule['include_in_qty'])) {
            $calc += $inQty;
        }

        return max(0, $calc);
    }

    /**
     * 计算商城最终可售库存（在 ERP 可售数基础上扣除本商城尚未推单/待支付的 15 分钟预占库存）
     */
    public function calculateMallFinalAvailable(int $erpAllocatableQty, int $localPendingReservedQty): int
    {
        return max(0, $erpAllocatableQty - max(0, $localPendingReservedQty));
    }

    /**
     * 将大跨度增量查询时间窗口按最大 7 天切分为合规子窗口
     *
     * @return array<int, array{begin:string, end:string}>
     */
    public function splitTimeWindow(string $beginDatetime, string $endDatetime, int $maxDays = 7): array
    {
        $start = strtotime($beginDatetime);
        $end = strtotime($endDatetime);
        if ($start === false || $end === false || $start >= $end) {
            return [];
        }

        $step = max(1, $maxDays) * 86400;
        $windows = [];
        $cursor = $start;
        while ($cursor < $end) {
            $next = min($end, $cursor + $step);
            $windows[] = [
                'begin' => date('Y-m-d H:i:s', $cursor),
                'end'   => date('Y-m-d H:i:s', $next),
            ];
            $cursor = $next;
        }

        return $windows;
    }

    /**
     * 从 /open/inventory/query 响应中安全提取库存数组与分页标记
     *
     * @return array{valid:bool, items:array<int, array>, has_next:bool}
     */
    public function extractInventoryList(mixed $data): array
    {
        if (!is_array($data)) {
            return ['valid' => false, 'items' => [], 'has_next' => false];
        }
        if (!array_key_exists('inventorys', $data) || !is_array($data['inventorys'])) {
            return ['valid' => false, 'items' => [], 'has_next' => false];
        }

        return [
            'valid'    => true,
            'items'    => $data['inventorys'],
            'has_next' => (bool) ($data['has_next'] ?? false),
        ];
    }
}
