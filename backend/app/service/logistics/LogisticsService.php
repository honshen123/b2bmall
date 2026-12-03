<?php

declare(strict_types=1);

namespace app\service\logistics;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use think\facade\Db;

/**
 * 6表分仓多包裹发货、物流轨迹与本店待收货扫码查件服务
 */
final class LogisticsService
{
    /**
     * 门店扫码 / 手动输入运单号查件
     * 严格安全约束：仅限当前登录门店 (store_id) 的待收货订单范围内查询，绝不跨门店搜索！
     */
    public function scanTrackingForStore(int $storeId, string $trackingNo): array
    {
        $trackingNo = trim($trackingNo);
        $package = Db::name('order_packages')
            ->alias('pkg')
            ->join('orders o', 'o.id = pkg.order_id AND o.store_id = pkg.store_id')
            ->where('pkg.store_id', $storeId)
            ->where('pkg.tracking_no', $trackingNo)
            ->whereIn('o.status', ['SHIPPED', 'PENDING_RECEIVE'])
            ->field('pkg.*, o.status AS order_status, o.payable_amount, o.dispatch_batch_date')
            ->find();

        if (!$package) {
            // 统一模糊提示，绝不暴露该运单是否属于其他门店
            throw new BusinessException(ErrorCode::NOT_FOUND, '当前门店待收货订单中未找到该物流单号');
        }

        $packageId = (int) $package['id'];
        $batch = Db::name('order_shipment_batches')
            ->alias('b')
            ->leftJoin('warehouses w', 'w.id = b.warehouse_id')
            ->where('b.id', (int) $package['shipment_batch_id'])
            ->field('b.*, w.name AS warehouse_name')
            ->find();

        $items = Db::name('order_package_items')
            ->where('package_id', $packageId)
            ->where('store_id', $storeId)
            ->select()
            ->toArray();

        $traces = Db::name('logistics_traces')
            ->where('package_id', $packageId)
            ->where('store_id', $storeId)
            ->order('trace_time', 'desc')
            ->order('id', 'desc')
            ->select()
            ->toArray();

        return [
            'package' => $package,
            'batch'   => $batch,
            'items'   => $items,
            'traces'  => $traces,
        ];
    }

    /**
     * 获取订单下全量 发货批次 -> 发货包裹 -> 包裹商品明细 -> 最新轨迹
     */
    public function getOrderShipments(int $orderId, ?int $storeId = null): array
    {
        $q = Db::name('orders')->where('id', $orderId);
        if ($storeId !== null) {
            $q->where('store_id', $storeId);
        }
        $order = $q->find();
        if (!$order) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '订单不存在');
        }

        $batches = Db::name('order_shipment_batches')
            ->alias('b')
            ->leftJoin('warehouses w', 'w.id = b.warehouse_id')
            ->where('b.order_id', $orderId)
            ->field('b.*, w.name AS warehouse_name')
            ->order('b.batch_seq', 'asc')
            ->select()
            ->toArray();

        $packages = Db::name('order_packages')
            ->where('order_id', $orderId)
            ->order('id', 'asc')
            ->select()
            ->toArray();

        $pkgIds = array_column($packages, 'id');
        $itemMap = [];
        if (!empty($pkgIds)) {
            $pkgItems = Db::name('order_package_items')->whereIn('package_id', $pkgIds)->select()->toArray();
            foreach ($pkgItems as $pi) {
                $itemMap[(int) $pi['package_id']][] = $pi;
            }
        }

        $pkgByBatch = [];
        foreach ($packages as $pkg) {
            $pkg['items'] = $itemMap[(int) $pkg['id']] ?? [];
            $pkgByBatch[(int) $pkg['shipment_batch_id']][] = $pkg;
        }

        foreach ($batches as &$b) {
            $b['packages'] = $pkgByBatch[(int) $b['id']] ?? [];
        }
        unset($b);

        return [
            'order_no'          => (string) $order['order_no'],
            'ship_status'       => (string) $order['ship_status'],
            'total_qty'         => (int) $order['total_qty'],
            'shipped_qty_total' => (int) $order['shipped_qty_total'],
            'package_count'     => (int) $order['package_count'],
            'batches'           => $batches,
        ];
    }

    public function getPackageTraces(int $packageId, ?int $storeId = null): array
    {
        $q = Db::name('order_packages')->where('id', $packageId);
        if ($storeId !== null) {
            $q->where('store_id', $storeId);
        }
        $pkg = $q->find();
        if (!$pkg) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '物流包裹不存在');
        }

        $traces = Db::name('logistics_traces')
            ->where('package_id', $packageId)
            ->order('trace_time', 'desc')
            ->order('id', 'desc')
            ->select()
            ->toArray();

        return ['package' => $pkg, 'traces' => $traces];
    }

    /**
     * 门店按单个包裹确认签收（全部包裹签收且发完后自动推进订单 COMPLETED）
     */
    public function confirmPackageReceive(int $storeId, int $packageId, int $userId): array
    {
        return Db::transaction(static function () use ($storeId, $packageId, $userId): array {
            $pkg = Db::name('order_packages')
                ->where('id', $packageId)
                ->where('store_id', $storeId)
                ->lock(true)
                ->find();

            if (!$pkg) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '包裹不存在');
            }
            if ($pkg['package_status'] === 'DELIVERED') {
                return ['package_id' => $packageId, 'already_delivered' => true];
            }

            $now = date('Y-m-d H:i:s');
            $orderId = (int) $pkg['order_id'];
            $batchId = (int) $pkg['shipment_batch_id'];

            Db::name('order_packages')->where('id', $packageId)->update([
                'package_status'    => 'DELIVERED',
                'delivered_at'      => $now,
                'latest_trace_desc' => '门店已确认签收包裹',
                'latest_trace_at'   => $now,
                'updated_at'        => $now,
            ]);

            $pkgItems = Db::name('order_package_items')->where('package_id', $packageId)->select()->toArray();
            foreach ($pkgItems as $pi) {
                Db::name('order_items')
                    ->where('id', (int) $pi['order_item_id'])
                    ->inc('received_qty', (int) $pi['qty'])
                    ->update(['updated_at' => $now]);
            }

            // 更新批次签收状态
            $undeliveredInBatch = (int) Db::name('order_packages')
                ->where('shipment_batch_id', $batchId)
                ->where('package_status', '<>', 'DELIVERED')
                ->count();
            Db::name('order_shipment_batches')->where('id', $batchId)->update([
                'batch_status' => $undeliveredInBatch === 0 ? 'ALL_RECEIVED' : 'PARTIAL_RECEIVED',
                'updated_at'   => $now,
            ]);

            // 检查整单是否全部发完且全部包裹已签收
            $order = Db::name('orders')->where('id', $orderId)->lock(true)->find();
            $undeliveredInOrder = (int) Db::name('order_packages')
                ->where('order_id', $orderId)
                ->where('package_status', '<>', 'DELIVERED')
                ->count();

            $orderCompleted = false;
            if ($order && $order['ship_status'] === 'ALL_SHIPPED' && $undeliveredInOrder === 0) {
                Db::name('orders')->where('id', $orderId)->update([
                    'ship_status' => 'ALL_RECEIVED',
                    'status'      => 'COMPLETED',
                    'received_at' => $now,
                    'updated_at'  => $now,
                ]);
                Db::name('order_status_logs')->insert([
                    'order_id'      => $orderId,
                    'store_id'      => $storeId,
                    'from_status'   => (string) $order['status'],
                    'to_status'     => 'COMPLETED',
                    'action'        => 'STORE_CONFIRM_RECEIVE',
                    'operator_type' => 'USER',
                    'operator_id'   => $userId,
                    'remark'        => '所有包裹已确认签收，订单完成',
                    'created_at'    => $now,
                ]);
                $orderCompleted = true;
            } elseif ($order) {
                Db::name('orders')->where('id', $orderId)->update([
                    'ship_status' => 'PARTIAL_RECEIVED',
                    'updated_at'  => $now,
                ]);
            }

            return ['package_id' => $packageId, 'order_completed' => $orderCompleted];
        });
    }

    /**
     * PC 管理后台人工分仓拆包发货（6表同构落库）
     */
    public function adminManualShip(int $orderId, array $input, int $adminId): array
    {
        return Db::transaction(static function () use ($orderId, $input, $adminId): array {
            $order = Db::name('orders')->where('id', $orderId)->lock(true)->find();
            if (!$order) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '订单不存在');
            }
            if (!in_array($order['status'], ['PAID', 'PENDING_SHIP', 'SHIPPED', 'PENDING_RECEIVE'], true)) {
                throw new BusinessException(ErrorCode::ORDER_STATE_INVALID, '当前订单状态不允许发货');
            }

            $now = date('Y-m-d H:i:s');
            $storeId = (int) $order['store_id'];
            $warehouseId = (int) $input['warehouse_id'];
            $trackingNo = trim((string) $input['tracking_no']);
            $logisticsCode = trim((string) ($input['logistics_code'] ?? ''));
            $logisticsCompany = trim((string) $input['logistics_company']);

            if (Db::name('order_packages')->where('order_id', $orderId)->where('tracking_no', $trackingNo)->find()) {
                throw new BusinessException(ErrorCode::DUPLICATE_REQUEST, '该订单下已存在相同运单号');
            }

            $batchSeq = (int) Db::name('order_shipment_batches')->where('order_id', $orderId)->count() + 1;
            $batchId = (int) Db::name('order_shipment_batches')->insertGetId([
                'batch_no'            => 'SB' . date('YmdHis') . strtoupper(bin2hex(random_bytes(3))),
                'order_id'            => $orderId,
                'order_no'            => (string) $order['order_no'],
                'store_id'            => $storeId,
                'warehouse_id'        => $warehouseId,
                'erp_io_id'           => 'MANUAL_' . $orderId . '_' . $batchSeq,
                'dispatch_batch_date' => $order['dispatch_batch_date'],
                'batch_seq'           => $batchSeq,
                'batch_status'        => 'SHIPPED',
                'sync_source'         => 'ADMIN_MANUAL',
                'shipped_at'          => $now,
                'remark'              => (string) ($input['remark'] ?? ''),
                'created_at'          => $now,
                'updated_at'          => $now,
            ]);

            $packageId = (int) Db::name('order_packages')->insertGetId([
                'package_no'        => 'PKG' . date('YmdHis') . strtoupper(bin2hex(random_bytes(3))),
                'shipment_batch_id' => $batchId,
                'order_id'          => $orderId,
                'order_no'          => (string) $order['order_no'],
                'store_id'          => $storeId,
                'warehouse_id'      => $warehouseId,
                'logistics_code'    => $logisticsCode,
                'logistics_company' => $logisticsCompany,
                'tracking_no'       => $trackingNo,
                'package_status'    => 'SHIPPED',
                'latest_trace_desc' => "后台人工发货 ({$logisticsCompany} {$trackingNo})",
                'latest_trace_at'   => $now,
                'shipped_at'        => $now,
                'sync_source'       => 'ADMIN_MANUAL',
                'created_at'        => $now,
                'updated_at'        => $now,
            ]);

            $batchQty = 0;
            foreach ((array) $input['items'] as $row) {
                $oiId = (int) ($row['order_item_id'] ?? 0);
                $shipQty = (int) ($row['qty'] ?? 0);
                $oi = Db::name('order_items')->where('id', $oiId)->where('order_id', $orderId)->lock(true)->find();
                if (!$oi || $shipQty <= 0) {
                    throw new BusinessException(ErrorCode::VALIDATION_FAILED, '发货明细ID或数量无效');
                }
                $remain = (int) $oi['qty'] - (int) $oi['shipped_qty'];
                if ($shipQty > $remain) {
                    throw new BusinessException(ErrorCode::BAD_REQUEST, "{$oi['product_name']} 待发数量不足(剩余 {$remain})");
                }

                Db::name('order_package_items')->insert([
                    'package_id'        => $packageId,
                    'shipment_batch_id' => $batchId,
                    'order_id'          => $orderId,
                    'order_item_id'     => $oiId,
                    'store_id'          => $storeId,
                    'sku_id'            => (int) $oi['sku_id'],
                    'sku_code'          => (string) $oi['sku_code'],
                    'product_name'      => (string) $oi['product_name'],
                    'spec_name'         => (string) $oi['spec_name'],
                    'qty'               => $shipQty,
                    'created_at'        => $now,
                ]);

                Db::name('order_items')->where('id', $oiId)->update([
                    'shipped_qty' => (int) $oi['shipped_qty'] + $shipQty,
                    'updated_at'  => $now,
                ]);
                $batchQty += $shipQty;
            }

            Db::name('order_shipment_batches')->where('id', $batchId)->update([
                'total_qty'     => $batchQty,
                'package_count' => 1,
                'updated_at'    => $now,
            ]);

            $desc = "仓库已打包发出 ({$logisticsCompany} {$trackingNo})";
            Db::name('logistics_traces')->insert([
                'package_id'     => $packageId,
                'order_id'       => $orderId,
                'store_id'       => $storeId,
                'logistics_code' => $logisticsCode,
                'tracking_no'    => $trackingNo,
                'trace_time'     => $now,
                'node_status'    => 'COLLECTED',
                'location'       => '发货仓',
                'description'    => $desc,
                'trace_hash'     => md5($packageId . '|' . $now . '|' . $desc),
                'created_at'     => $now,
            ]);

            $sum = Db::name('order_items')->where('order_id', $orderId)->field('SUM(qty) AS tq, SUM(shipped_qty) AS sq')->find();
            $allShipped = ((int) ($sum['sq'] ?? 0)) >= ((int) ($sum['tq'] ?? 0));

            Db::name('orders')->where('id', $orderId)->update([
                'shipped_qty_total' => (int) ($sum['sq'] ?? 0),
                'package_count'     => (int) Db::name('order_packages')->where('order_id', $orderId)->count(),
                'ship_status'       => $allShipped ? 'ALL_SHIPPED' : 'PARTIAL_SHIPPED',
                'status'            => 'PENDING_RECEIVE',
                'first_shipped_at'  => $order['first_shipped_at'] ?: $now,
                'all_shipped_at'    => $allShipped ? $now : null,
                'updated_at'        => $now,
            ]);

            Db::name('order_status_logs')->insert([
                'order_id'      => $orderId,
                'store_id'      => $storeId,
                'from_status'   => (string) $order['status'],
                'to_status'     => 'PENDING_RECEIVE',
                'action'        => 'ADMIN_MANUAL_SHIP',
                'operator_type' => 'ADMIN',
                'operator_id'   => $adminId,
                'remark'        => "人工拆包发货 {$logisticsCompany}:{$trackingNo}",
                'created_at'    => $now,
            ]);

            return ['batch_id' => $batchId, 'package_id' => $packageId, 'all_shipped' => $allShipped];
        });
    }
}
