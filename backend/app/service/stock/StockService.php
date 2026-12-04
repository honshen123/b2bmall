<?php

declare(strict_types=1);

namespace app\service\stock;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use think\facade\Db;

/**
 * 分仓强库存校验、预占、确认占用、释放与流水服务 (规则3核心引擎)
 * - 严禁默认负库存超卖
 * - 按 sku_id 升序加行锁防止并发死锁
 */
final class StockService
{
    public function listStocks(array $filters, int $page, int $pageSize): array
    {
        $query = Db::name('sku_stocks')
            ->alias('st')
            ->join('warehouses w', 'w.id = st.warehouse_id')
            ->join('product_skus sku', 'sku.id = st.sku_id')
            ->join('products p', 'p.id = sku.product_id');

        if (!empty($filters['warehouse_id'])) {
            $query->where('st.warehouse_id', (int) $filters['warehouse_id']);
        }
        if (!empty($filters['low_stock_only'])) {
            $query->whereRaw('st.available_qty <= sku.stock_warn_qty');
        }
        if (!empty($filters['keyword'])) {
            $kw = '%' . trim((string) $filters['keyword']) . '%';
            $query->where(static function ($q) use ($kw): void {
                $q->whereLike('p.name', $kw)->whereOrLike('sku.sku_code', $kw)->whereOrLike('sku.barcode', $kw);
            });
        }

        $total = (int) (clone $query)->count();
        $list = $query
            ->field('st.*, w.name AS warehouse_name, p.name AS product_name, sku.sku_code, sku.spec_name, sku.stock_warn_qty')
            ->order('st.id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return ['list' => $list, 'total' => $total];
    }

    public function listLogs(array $filters, int $page, int $pageSize): array
    {
        $query = Db::name('stock_logs')
            ->alias('sl')
            ->join('product_skus sku', 'sku.id = sl.sku_id');

        if (!empty($filters['warehouse_id'])) {
            $query->where('sl.warehouse_id', (int) $filters['warehouse_id']);
        }
        if (!empty($filters['sku_id'])) {
            $query->where('sl.sku_id', (int) $filters['sku_id']);
        }
        if (!empty($filters['biz_no'])) {
            $query->where('sl.biz_no', trim((string) $filters['biz_no']));
        }

        $total = (int) (clone $query)->count();
        $list = $query
            ->field('sl.*, sku.sku_code, sku.spec_name')
            ->order('sl.id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return ['list' => $list, 'total' => $total];
    }

    /**
     * 下单预占库存（须在订单创建事务内调用）
     * @param array<int, array{sku_id:int, qty:int, spec_name?:string}> $items
     */
    public function reserveForOrder(
        int $orderId,
        string $orderNo,
        int $storeId,
        int $warehouseId,
        array $items,
        int $reserveMinutes = 15
    ): void {
        usort($items, static fn (array $a, array $b): int => ((int) $a['sku_id']) <=> ((int) $b['sku_id']));
        $now = date('Y-m-d H:i:s');
        $expireAt = date('Y-m-d H:i:s', time() + max(1, $reserveMinutes) * 60);

        foreach ($items as $item) {
            $skuId = (int) $item['sku_id'];
            $qty = (int) $item['qty'];

            $stock = Db::name('sku_stocks')
                ->where('warehouse_id', $warehouseId)
                ->where('sku_id', $skuId)
                ->lock(true)
                ->find();

            if (!$stock) {
                throw new BusinessException(ErrorCode::STOCK_INSUFFICIENT, "SKU({$skuId}) 暂无分仓库存记录，禁止结算");
            }

            $beforeAvail = (int) $stock['available_qty'];
            $allowOversell = ((int) $stock['allow_oversell']) === 1;
            if (!$allowOversell && $beforeAvail < $qty) {
                $label = (string) ($item['spec_name'] ?? "SKU#{$skuId}");
                throw new BusinessException(
                    ErrorCode::STOCK_INSUFFICIENT,
                    "{$label} 可售库存不足(剩余 {$beforeAvail}，需 {$qty})，禁止结算",
                    ['sku_id' => $skuId, 'available_qty' => $beforeAvail, 'required_qty' => $qty]
                );
            }

            $beforeReserved = (int) $stock['reserved_qty'];
            $afterAvail = $beforeAvail - $qty;
            $afterReserved = $beforeReserved + $qty;

            Db::name('sku_stocks')->where('id', (int) $stock['id'])->update([
                'available_qty' => $afterAvail,
                'reserved_qty'  => $afterReserved,
                'version'       => (int) $stock['version'] + 1,
                'updated_at'    => $now,
            ]);

            Db::name('stock_reservations')->insert([
                'order_id'     => $orderId,
                'order_no'     => $orderNo,
                'store_id'     => $storeId,
                'warehouse_id' => $warehouseId,
                'sku_id'       => $skuId,
                'qty'          => $qty,
                'status'       => 'RESERVED',
                'expire_at'    => $expireAt,
                'created_at'   => $now,
                'updated_at'   => $now,
            ]);

            $this->writeStockLog(
                $warehouseId,
                $skuId,
                'ORDER_RESERVE',
                $orderNo,
                -$qty,
                $beforeAvail,
                $afterAvail,
                $beforeReserved,
                $afterReserved,
                (int) $stock['confirmed_qty'],
                (int) $stock['confirmed_qty'],
                'MINIAPP',
                0,
                "待付款下单预占库存({$reserveMinutes}分钟)"
            );
        }
    }

    /**
     * 支付成功：将预占库存转为已确认占用
     */
    public function confirmReservation(int $orderId, string $orderNo): void
    {
        $now = date('Y-m-d H:i:s');
        $reservations = Db::name('stock_reservations')
            ->where('order_id', $orderId)
            ->where('status', 'RESERVED')
            ->order('sku_id', 'asc')
            ->lock(true)
            ->select()
            ->toArray();

        foreach ($reservations as $res) {
            $stock = Db::name('sku_stocks')
                ->where('warehouse_id', (int) $res['warehouse_id'])
                ->where('sku_id', (int) $res['sku_id'])
                ->lock(true)
                ->find();

            if ($stock) {
                $qty = (int) $res['qty'];
                $beforeReserved = (int) $stock['reserved_qty'];
                $beforeConfirmed = (int) $stock['confirmed_qty'];
                $afterReserved = max(0, $beforeReserved - $qty);
                $afterConfirmed = $beforeConfirmed + $qty;

                Db::name('sku_stocks')->where('id', (int) $stock['id'])->update([
                    'reserved_qty'  => $afterReserved,
                    'confirmed_qty' => $afterConfirmed,
                    'version'       => (int) $stock['version'] + 1,
                    'updated_at'    => $now,
                ]);

                $this->writeStockLog(
                    (int) $res['warehouse_id'],
                    (int) $res['sku_id'],
                    'ORDER_CONFIRM',
                    $orderNo,
                    0,
                    (int) $stock['available_qty'],
                    (int) $stock['available_qty'],
                    $beforeReserved,
                    $afterReserved,
                    $beforeConfirmed,
                    $afterConfirmed,
                    'SYSTEM',
                    0,
                    '订单支付成功，预占库存转为已确认占用'
                );
            }

            Db::name('stock_reservations')->where('id', (int) $res['id'])->update([
                'status'       => 'CONFIRMED',
                'confirmed_at' => $now,
                'updated_at'   => $now,
            ]);
        }
    }

    /**
     * 取消订单释放预占库存（幂等）
     */
    public function releaseReservation(int $orderId, string $orderNo, string $reason, int $operatorId = 0): void
    {
        $now = date('Y-m-d H:i:s');
        $reservations = Db::name('stock_reservations')
            ->where('order_id', $orderId)
            ->where('status', 'RESERVED')
            ->order('sku_id', 'asc')
            ->lock(true)
            ->select()
            ->toArray();

        foreach ($reservations as $res) {
            $stock = Db::name('sku_stocks')
                ->where('warehouse_id', (int) $res['warehouse_id'])
                ->where('sku_id', (int) $res['sku_id'])
                ->lock(true)
                ->find();

            if ($stock) {
                $qty = (int) $res['qty'];
                $beforeAvail = (int) $stock['available_qty'];
                $beforeReserved = (int) $stock['reserved_qty'];
                $afterAvail = $beforeAvail + $qty;
                $afterReserved = max(0, $beforeReserved - $qty);

                Db::name('sku_stocks')->where('id', (int) $stock['id'])->update([
                    'available_qty' => $afterAvail,
                    'reserved_qty'  => $afterReserved,
                    'version'       => (int) $stock['version'] + 1,
                    'updated_at'    => $now,
                ]);

                $this->writeStockLog(
                    (int) $res['warehouse_id'],
                    (int) $res['sku_id'],
                    'ORDER_RELEASE',
                    $orderNo,
                    $qty,
                    $beforeAvail,
                    $afterAvail,
                    $beforeReserved,
                    $afterReserved,
                    (int) $stock['confirmed_qty'],
                    (int) $stock['confirmed_qty'],
                    'USER',
                    $operatorId,
                    $reason
                );
            }

            Db::name('stock_reservations')->where('id', (int) $res['id'])->update([
                'status'         => 'RELEASED',
                'released_at'    => $now,
                'release_reason' => $reason,
                'updated_at'     => $now,
            ]);
        }
    }

    /**
     * 管理后台人工盘点调账（严禁调成负可售库存）
     */
    public function manualAdjust(int $warehouseId, int $skuId, int $deltaQty, int $adminId, string $remark): array
    {
        if ($deltaQty === 0) {
            throw new BusinessException(ErrorCode::VALIDATION_FAILED, '调整数量不能为0');
        }

        return Db::transaction(function () use ($warehouseId, $skuId, $deltaQty, $adminId, $remark): array {
            $now = date('Y-m-d H:i:s');
            $stock = Db::name('sku_stocks')
                ->where('warehouse_id', $warehouseId)
                ->where('sku_id', $skuId)
                ->lock(true)
                ->find();

            if (!$stock) {
                if ($deltaQty < 0) {
                    throw new BusinessException(ErrorCode::STOCK_INSUFFICIENT, '库存记录不存在，无法扣减为负库存');
                }
                $id = (int) Db::name('sku_stocks')->insertGetId([
                    'warehouse_id'  => $warehouseId,
                    'sku_id'        => $skuId,
                    'erp_stock_qty' => $deltaQty,
                    'reserved_qty'  => 0,
                    'confirmed_qty' => 0,
                    'available_qty' => $deltaQty,
                    'allow_oversell'=> 0,
                    'version'       => 1,
                    'created_at'    => $now,
                    'updated_at'    => $now,
                ]);
                $this->writeStockLog($warehouseId, $skuId, 'MANUAL_ADJUST', "ADJ-{$id}", $deltaQty, 0, $deltaQty, 0, 0, 0, 0, 'ADMIN', $adminId, $remark ?: '后台初始化库存');
                return (array) Db::name('sku_stocks')->where('id', $id)->find();
            }

            $beforeAvail = (int) $stock['available_qty'];
            $afterAvail = $beforeAvail + $deltaQty;
            if ($afterAvail < 0) {
                throw new BusinessException(ErrorCode::STOCK_INSUFFICIENT, "可售库存不足，当前仅剩 {$beforeAvail}");
            }

            Db::name('sku_stocks')->where('id', (int) $stock['id'])->update([
                'erp_stock_qty' => max(0, (int) $stock['erp_stock_qty'] + $deltaQty),
                'available_qty' => $afterAvail,
                'version'       => (int) $stock['version'] + 1,
                'updated_at'    => $now,
            ]);

            $this->writeStockLog(
                $warehouseId,
                $skuId,
                'MANUAL_ADJUST',
                'ADJ-' . date('YmdHis'),
                $deltaQty,
                $beforeAvail,
                $afterAvail,
                (int) $stock['reserved_qty'],
                (int) $stock['reserved_qty'],
                (int) $stock['confirmed_qty'],
                (int) $stock['confirmed_qty'],
                'ADMIN',
                $adminId,
                $remark ?: '后台人工调账'
            );

            return (array) Db::name('sku_stocks')->where('id', (int) $stock['id'])->find();
        });
    }

    /**
     * 安全接收 ERP 库存快照并重算本地可售库存（防止同步延迟与重复扣减）
     */
    public function applyErpStockSnapshot(
        int $warehouseId,
        int $skuId,
        string $erpSkuId,
        int $erpReportedQty,
        string $batchNo,
        int $erpTs = 0,
        ?string $erpModified = null
    ): array {
        $attempt = 0;
        while (true) {
            try {
                return Db::transaction(function () use ($warehouseId, $skuId, $erpSkuId, $erpReportedQty, $batchNo, $erpTs, $erpModified): array {
                    $now = date('Y-m-d H:i:s');
                    $stock = Db::name('sku_stocks')
                        ->where('warehouse_id', $warehouseId)
                        ->where('sku_id', $skuId)
                        ->lock(true)
                        ->find();

                    // V14.7 快照版本单调、缺版本与不可比较版本保护：
                    $rawMod = trim((string) ($erpModified ?? ''));
                    $incomingModTs = ($rawMod !== '' && strtotime($rawMod) !== false) ? strtotime($rawMod) : 0;
                    $validMod = $incomingModTs > 0 ? date('Y-m-d H:i:s', $incomingModTs) : null;
                    $hasIncomingVersion = ($erpTs > 0 || $incomingModTs > 0);

                    if ($stock) {
                        $lastTs = (int) ($stock['erp_last_ts'] ?? 0);
                        $lastModRaw = trim((string) ($stock['erp_last_modified'] ?? ''));
                        $lastModTs = ($lastModRaw !== '' && strtotime($lastModRaw) !== false) ? strtotime($lastModRaw) : 0;
                        $hasExistingVersion = ($lastTs > 0 || $lastModTs > 0);

                        if ($hasExistingVersion && !$hasIncomingVersion) {
                            return [
                                'sku_id'            => $skuId,
                                'diff_qty'          => 0,
                                'new_available_qty' => (int) $stock['available_qty'],
                                'status'            => 'MISSING_VERSION_SKIPPED',
                                'skipped'           => true,
                            ];
                        }
                        if ($lastTs > 0 && $erpTs === 0 && $lastModTs === 0) {
                            return [
                                'sku_id'            => $skuId,
                                'diff_qty'          => 0,
                                'new_available_qty' => (int) $stock['available_qty'],
                                'status'            => 'MISSING_VERSION_SKIPPED',
                                'skipped'           => true,
                            ];
                        }
                        if ($erpTs > 0 && $lastTs > 0) {
                            if ($erpTs < $lastTs) {
                                return [
                                    'sku_id'            => $skuId,
                                    'diff_qty'          => 0,
                                    'new_available_qty' => (int) $stock['available_qty'],
                                    'status'            => 'STALE_SNAPSHOT_SKIPPED',
                                    'skipped'           => true,
                                ];
                            }
                            if ($erpTs === $lastTs) {
                                return [
                                    'sku_id'            => $skuId,
                                    'diff_qty'          => 0,
                                    'new_available_qty' => (int) $stock['available_qty'],
                                    'status'            => 'DUPLICATE_VERSION_SKIPPED',
                                    'skipped'           => true,
                                    'idempotent'        => true,
                                ];
                            }
                        } elseif ($erpTs === 0 && $incomingModTs > 0 && $lastModTs > 0 && $incomingModTs <= $lastModTs) {
                            return [
                                'sku_id'            => $skuId,
                                'diff_qty'          => 0,
                                'new_available_qty' => (int) $stock['available_qty'],
                                'status'            => $incomingModTs < $lastModTs ? 'STALE_SNAPSHOT_SKIPPED' : 'DUPLICATE_VERSION_SKIPPED',
                                'skipped'           => true,
                                'idempotent'        => $incomingModTs === $lastModTs,
                            ];
                        }
                    }
                    $erpModified = $validMod;

                    $beforeAvail = $stock ? (int) $stock['available_qty'] : 0;
                    $reserved = $stock ? (int) $stock['reserved_qty'] : 0;
                    $confirmed = $stock ? (int) $stock['confirmed_qty'] : 0;
                    // 仅扣除尚未推送到 ERP 的已确认占用，避免重复扣减 ERP 已锁定的 order_lock
                    $pushedConfirmed = (int) Db::name('stock_reservations')
                        ->alias('sr')
                        ->join('orders o', 'o.id = sr.order_id')
                        ->where('sr.warehouse_id', $warehouseId)
                        ->where('sr.sku_id', $skuId)
                        ->where('sr.status', 'CONFIRMED')
                        ->whereNotNull('o.erp_order_id')
                        ->where('o.erp_order_id', '<>', '')
                        ->sum('sr.qty');
                    $effectiveConfirmed = max(0, $confirmed - $pushedConfirmed);

                    $diff = $erpReportedQty - ($beforeAvail + $reserved + $effectiveConfirmed);
                    $newAvail = max(0, $erpReportedQty - $reserved - $effectiveConfirmed);

            if ($stock) {
                $updateData = [
                    'erp_stock_qty' => $erpReportedQty,
                    'available_qty' => $newAvail,
                    'erp_synced_at' => $now,
                    'version'       => (int) $stock['version'] + 1,
                    'updated_at'    => $now,
                ];
                if (array_key_exists('erp_last_ts', $stock) && $erpTs > 0) {
                    $updateData['erp_last_ts'] = $erpTs;
                }
                if (array_key_exists('erp_last_modified', $stock) && $erpModified !== null && $erpModified !== '') {
                    $updateData['erp_last_modified'] = $erpModified;
                }
                Db::name('sku_stocks')->where('id', (int) $stock['id'])->update($updateData);
            } else {
                Db::name('sku_stocks')->insert([
                    'warehouse_id'      => $warehouseId,
                    'sku_id'            => $skuId,
                    'erp_stock_qty'     => $erpReportedQty,
                    'reserved_qty'      => 0,
                    'confirmed_qty'     => 0,
                    'available_qty'     => $newAvail,
                    'allow_oversell'    => 0,
                    'erp_synced_at'     => $now,
                    'erp_last_ts'       => $erpTs,
                    'erp_last_modified' => $erpModified,
                    'version'           => 1,
                    'created_at'        => $now,
                    'updated_at'        => $now,
                ]);
            }

            if ($newAvail !== $beforeAvail) {
                $this->writeStockLog(
                    $warehouseId,
                    $skuId,
                    'ERP_SYNC_PUSH',
                    $batchNo,
                    $newAvail - $beforeAvail,
                    $beforeAvail,
                    $newAvail,
                    $reserved,
                    $reserved,
                    $confirmed,
                    $confirmed,
                    'ERP',
                    0,
                    "ERP同步库存快照(ERP={$erpReportedQty}, 预占={$reserved}, 已确认={$confirmed})"
                );
            }

            $status = $diff === 0 ? 'MATCHED' : 'AUTO_CALIBRATED';
            Db::name('stock_reconciliation_logs')->insert([
                'batch_no'            => $batchNo,
                'warehouse_id'        => $warehouseId,
                'sku_id'              => $skuId,
                'erp_sku_id'          => $erpSkuId,
                'local_available_qty' => $beforeAvail,
                'local_reserved_qty'  => $reserved,
                'local_confirmed_qty' => $confirmed,
                'erp_reported_qty'    => $erpReportedQty,
                'diff_qty'            => $diff,
                'handle_status'       => $status,
                'remark'              => $diff === 0 ? '库存一致' : "已按ERP快照扣减本地预占与确认占用自动校准可售库存为 {$newAvail}",
                'created_at'          => $now,
                'updated_at'          => $now,
            ]);

                    return ['sku_id' => $skuId, 'diff_qty' => $diff, 'new_available_qty' => $newAvail, 'status' => $status];
                });
            } catch (\Throwable $e) {
                $attempt++;
                $msg = $e->getMessage();
                $retryable = str_contains($msg, '1062')
                    || str_contains($msg, 'SQLSTATE[23000]')
                    || stripos($msg, 'Duplicate entry') !== false
                    || str_contains($msg, '1213')
                    || str_contains($msg, '1205')
                    || str_contains($msg, 'SQLSTATE[40001]')
                    || stripos($msg, 'Deadlock found') !== false;
                if ($attempt >= 3 || !$retryable) {
                    throw $e;
                }
                usleep($attempt * 30000);
            }
        }
    }

    private function writeStockLog(
        int $warehouseId,
        int $skuId,
        string $bizType,
        string $bizNo,
        int $changeQty,
        int $beforeAvail,
        int $afterAvail,
        int $beforeReserved,
        int $afterReserved,
        int $beforeConfirmed,
        int $afterConfirmed,
        string $operatorType,
        int $operatorId,
        string $remark
    ): void {
        Db::name('stock_logs')->insert([
            'warehouse_id'         => $warehouseId,
            'sku_id'               => $skuId,
            'biz_type'             => $bizType,
            'biz_no'               => $bizNo,
            'change_qty'           => $changeQty,
            'before_available_qty' => $beforeAvail,
            'after_available_qty'  => $afterAvail,
            'before_reserved_qty'  => $beforeReserved,
            'after_reserved_qty'   => $afterReserved,
            'before_confirmed_qty' => $beforeConfirmed,
            'after_confirmed_qty'  => $afterConfirmed,
            'operator_type'        => $operatorType,
            'operator_id'          => $operatorId,
            'remark'               => $remark,
            'created_at'           => date('Y-m-d H:i:s'),
        ]);
    }

    public function updateSafetyStock(int $warehouseId, int $skuId, int $safetyStock, int $adminId): array
    {
        if ($warehouseId <= 0 || $skuId <= 0 || $safetyStock < 0) {
            throw new \app\common\exception\BusinessException('仓库、SKU 或安全库存参数不合法', 40001);
        }
        $now = date('Y-m-d H:i:s');
        $row = Db::name('sku_stocks')->where('warehouse_id', $warehouseId)->where('sku_id', $skuId)->find();
        if (!$row) {
            throw new \app\common\exception\BusinessException('未找到对应分仓库存记录', 40401);
        }
        Db::name('sku_stocks')
            ->where('id', (int) $row['id'])
            ->update(['safety_stock' => $safetyStock, 'updated_at' => $now]);
        return [
            'warehouse_id' => $warehouseId,
            'sku_id'       => $skuId,
            'safety_stock' => $safetyStock,
            'updated_by'   => $adminId,
            'updated_at'   => $now,
        ];
    }
}
