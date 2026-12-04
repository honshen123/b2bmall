<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Legacy;

use think\facade\Db;
use think\facade\Log;

/**
 * 聚水潭发货消息消费与出库兜底拉取服务
 * 严格落库至 6 表分仓多包裹履约架构:
 * orders -> order_items -> order_shipment_batches -> order_packages -> order_package_items -> logistics_traces
 */
final class JushuitanLogisticsService
{
    private JushuitanClient $client;

    public function __construct()
    {
        $this->client = new JushuitanClient();
    }

    /**
     * 幂等落库单条发货通知（兼容 sync_shipped 推送与 /open/orders/out/simple/query 兜底拉取）
     */
    public function ingestShipment(array $payload, string $syncSource = 'ERP_PUSH'): array
    {
        $soId = trim((string) ($payload['so_id'] ?? ''));
        $trackingNo = trim((string) ($payload['l_id'] ?? ''));
        if ($soId === '' || $trackingNo === '') {
            return ['handled' => false, 'reason' => '缺少 so_id 或物流单号 l_id'];
        }

        $order = Db::name('orders')->where('order_no', $soId)->find();
        if (!$order) {
            Log::channel('erp')->warning('ShipmentOrderNotFound', ['so_id' => $soId, 'l_id' => $trackingNo]);
            return ['handled' => false, 'reason' => "未找到订单 {$soId}"];
        }

        $orderId = (int) $order['id'];
        $storeId = (int) $order['store_id'];
        $wmsCoId = (string) ($payload['wms_co_id'] ?? '');
        $warehouseId = $wmsCoId !== ''
            ? (int) Db::name('warehouses')->where('erp_wms_co_id', $wmsCoId)->value('id', (int) $order['primary_warehouse_id'])
            : (int) $order['primary_warehouse_id'];

        $erpLcId = trim((string) ($payload['lc_id'] ?? ''));
        $erpCompany = trim((string) ($payload['logistics_company'] ?? $erpLcId ?: '快递物流'));
        $lcMapping = $erpLcId !== ''
            ? Db::name('erp_logistics_mappings')->where('erp_platform', 'JUSHUITAN')->where('erp_lc_id', $erpLcId)->find()
            : null;
        $stdCode = (string) ($lcMapping['logistics_code'] ?? $erpLcId);
        $stdCompany = (string) ($lcMapping['logistics_company'] ?? $erpCompany);

        $erpIoId = (string) ($payload['io_id'] ?? ('PUSH_' . $soId . '_' . $trackingNo));
        $shippedAt = !empty($payload['send_date'])
            ? date('Y-m-d H:i:s', strtotime((string) $payload['send_date']))
            : (!empty($payload['io_date']) ? date('Y-m-d H:i:s', strtotime((string) $payload['io_date'])) : date('Y-m-d H:i:s'));

        $items = (array) ($payload['items'] ?? []);
        $clusterInfos = (array) ($payload['ClusterInfos'] ?? []);
        $isSendAll = $payload['is_send_all'] ?? null;

        return Db::transaction(function () use (
            $order,
            $orderId,
            $storeId,
            $warehouseId,
            $erpIoId,
            $stdCode,
            $stdCompany,
            $trackingNo,
            $shippedAt,
            $items,
            $clusterInfos,
            $isSendAll,
            $syncSource
        ): array {
            $now = date('Y-m-d H:i:s');

            // 1. 幂等创建/获取发货批次 (order_shipment_batches)
            $batch = Db::name('order_shipment_batches')
                ->where('order_id', $orderId)
                ->where('erp_io_id', $erpIoId)
                ->lock(true)
                ->find();

            if (!$batch) {
                $batchSeq = (int) Db::name('order_shipment_batches')->where('order_id', $orderId)->count() + 1;
                $batchId = (int) Db::name('order_shipment_batches')->insertGetId([
                    'batch_no'            => 'SB' . date('YmdHis') . strtoupper(bin2hex(random_bytes(3))),
                    'order_id'            => $orderId,
                    'order_no'            => (string) $order['order_no'],
                    'store_id'            => $storeId,
                    'warehouse_id'        => $warehouseId,
                    'erp_io_id'           => $erpIoId,
                    'dispatch_batch_date' => $order['dispatch_batch_date'],
                    'batch_seq'           => $batchSeq,
                    'batch_status'        => 'SHIPPED',
                    'sync_source'         => $syncSource,
                    'shipped_at'          => $shippedAt,
                    'created_at'          => $now,
                    'updated_at'          => $now,
                ]);
            } else {
                $batchId = (int) $batch['id'];
            }

            // 2. 收集主包裹 + 子母单多包裹列表
            $packageList = [[
                'tracking_no'       => $trackingNo,
                'logistics_code'    => $stdCode,
                'logistics_company' => $stdCompany,
                'is_primary'        => true,
            ]];
            foreach ($clusterInfos as $sub) {
                $subLid = trim((string) ($sub['l_id'] ?? ''));
                if ($subLid !== '' && $subLid !== $trackingNo) {
                    $packageList[] = [
                        'tracking_no'       => $subLid,
                        'logistics_code'    => (string) ($sub['lc_id'] ?? $stdCode),
                        'logistics_company' => (string) ($sub['logistic_company'] ?? $stdCompany),
                        'is_primary'        => false,
                    ];
                }
            }

            $createdPackages = 0;
            foreach ($packageList as $pkg) {
                $existingPkg = Db::name('order_packages')
                    ->where('order_id', $orderId)
                    ->where('tracking_no', $pkg['tracking_no'])
                    ->find();

                if ($existingPkg) {
                    continue; // 幂等防重复包裹
                }

                $packageId = (int) Db::name('order_packages')->insertGetId([
                    'package_no'        => 'PKG' . date('YmdHis') . strtoupper(bin2hex(random_bytes(3))),
                    'shipment_batch_id' => $batchId,
                    'order_id'          => $orderId,
                    'order_no'          => (string) $order['order_no'],
                    'store_id'          => $storeId, // 扫码查件隔离键
                    'warehouse_id'      => $warehouseId,
                    'logistics_code'    => $pkg['logistics_code'],
                    'logistics_company' => $pkg['logistics_company'],
                    'tracking_no'       => $pkg['tracking_no'],
                    'package_status'    => 'SHIPPED',
                    'latest_trace_desc' => "仓库已出库发货 ({$pkg['logistics_company']} {$pkg['tracking_no']})",
                    'latest_trace_at'   => $shippedAt,
                    'shipped_at'        => $shippedAt,
                    'sync_source'       => $syncSource,
                    'created_at'        => $now,
                    'updated_at'        => $now,
                ]);
                $createdPackages++;

                // 3. 写入包裹首条物流轨迹 (logistics_traces)
                $desc = "商品已由供应链仓库出库，交由{$pkg['logistics_company']}承运";
                Db::name('logistics_traces')->insert([
                    'package_id'     => $packageId,
                    'order_id'       => $orderId,
                    'store_id'       => $storeId,
                    'logistics_code' => $pkg['logistics_code'],
                    'tracking_no'    => $pkg['tracking_no'],
                    'trace_time'     => $shippedAt,
                    'node_status'    => 'COLLECTED',
                    'location'       => '发货仓',
                    'description'    => $desc,
                    'trace_hash'     => md5($packageId . '|' . $shippedAt . '|' . $desc),
                    'created_at'     => $now,
                ]);

                // 4. 关联包裹商品明细 (order_package_items) 并回写 order_items.shipped_qty
                if ($pkg['is_primary'] && !empty($items)) {
                    foreach ($items as $it) {
                        $outerOiId = (int) ($it['outer_oi_id'] ?? 0);
                        $orderItem = $outerOiId > 0
                            ? Db::name('order_items')->where('id', $outerOiId)->where('order_id', $orderId)->find()
                            : Db::name('order_items')->where('order_id', $orderId)->where('erp_sku_id', (string) ($it['sku_id'] ?? ''))->find();

                        if (!$orderItem) {
                            continue;
                        }

                        $qty = max(1, (int) ($it['qty'] ?? 1));
                        Db::name('order_package_items')->insert([
                            'package_id'        => $packageId,
                            'shipment_batch_id' => $batchId,
                            'order_id'          => $orderId,
                            'order_item_id'     => (int) $orderItem['id'],
                            'store_id'          => $storeId,
                            'sku_id'            => (int) $orderItem['sku_id'],
                            'sku_code'          => (string) $orderItem['sku_code'],
                            'product_name'      => (string) $orderItem['product_name'],
                            'spec_name'         => (string) $orderItem['spec_name'],
                            'qty'               => $qty,
                            'created_at'        => $now,
                        ]);

                        $newShipped = min((int) $orderItem['qty'], (int) $orderItem['shipped_qty'] + $qty);
                        Db::name('order_items')->where('id', (int) $orderItem['id'])->update([
                            'shipped_qty' => $newShipped,
                            'updated_at'  => $now,
                        ]);
                    }
                }
            }

            // 5. 聚合重算订单总发货件数、包裹数与 ship_status / 主状态
            $sumRow = Db::name('order_items')
                ->where('order_id', $orderId)
                ->field('SUM(qty) AS total_qty, SUM(shipped_qty) AS shipped_qty')
                ->find();

            $totalQty = (int) ($sumRow['total_qty'] ?? $order['total_qty']);
            $shippedQty = (int) ($sumRow['shipped_qty'] ?? 0);
            $pkgCount = (int) Db::name('order_packages')->where('order_id', $orderId)->count();
            $allShipped = ($isSendAll === true) || ($totalQty > 0 && $shippedQty >= $totalQty);

            $orderUpdate = [
                'shipped_qty_total' => $shippedQty,
                'package_count'     => $pkgCount,
                'ship_status'       => $allShipped ? 'ALL_SHIPPED' : 'PARTIAL_SHIPPED',
                'updated_at'        => $now,
            ];
            if (empty($order['first_shipped_at'])) {
                $orderUpdate['first_shipped_at'] = $shippedAt;
            }
            if ($allShipped) {
                $orderUpdate['all_shipped_at'] = $shippedAt;
            }
            if (in_array($order['status'], ['PAID', 'PENDING_SHIP', 'SHIPPED'], true)) {
                $orderUpdate['status'] = 'PENDING_RECEIVE';
            }

            Db::name('orders')->where('id', $orderId)->update($orderUpdate);
            Db::name('order_shipment_batches')->where('id', $batchId)->update([
                'package_count' => (int) Db::name('order_packages')->where('shipment_batch_id', $batchId)->count(),
                'total_qty'     => (int) Db::name('order_package_items')->where('shipment_batch_id', $batchId)->sum('qty'),
                'updated_at'    => $now,
            ]);

            // 核销已出库订单的本地确认占用库存标记，防与 ERP order_lock 重复扣减
            if ($allShipped) {
                $this->deductConfirmedReservations($orderId, (string) $order['order_no']);
            }

            return ['handled' => true, 'batch_id' => $batchId, 'created_packages' => $createdPackages, 'all_shipped' => $allShipped];
        });
    }

    /**
     * 使用官方推荐 start_ts 游标调用 /open/orders/out/simple/query 兜底补偿漏推的已出库单据
     */
    public function pullOutboundByStartTs(int $startTs = 1): array
    {
        $resp = $this->client->post('/open/orders/out/simple/query', [
            'shop_id'      => $this->client->getErpShopId(),
            'status'       => 'Confirmed',
            'start_ts'     => max(1, $startTs),
            'is_get_total' => false,
            'page_index'   => 1,
            'page_size'    => 50,
        ], 'LOGISTICS', "OUT_TS_{$startTs}");

        $datas = (array) ($resp['data']['datas'] ?? []);
        $maxTs = (int) ($resp['data']['max_ts'] ?? $startTs);
        $synced = 0;

        foreach ($datas as $row) {
            $res = $this->ingestShipment((array) $row, 'ERP_PULL');
            if (!empty($res['handled'])) {
                $synced++;
            }
        }

        return ['fetched' => count($datas), 'synced' => $synced, 'next_start_ts' => $maxTs];
    }

    private function deductConfirmedReservations(int $orderId, string $orderNo): void
    {
        $now = date('Y-m-d H:i:s');
        $rows = Db::name('stock_reservations')
            ->where('order_id', $orderId)
            ->where('status', 'CONFIRMED')
            ->lock(true)
            ->select()
            ->toArray();

        foreach ($rows as $res) {
            $stock = Db::name('sku_stocks')
                ->where('warehouse_id', (int) $res['warehouse_id'])
                ->where('sku_id', (int) $res['sku_id'])
                ->lock(true)
                ->find();

            if ($stock) {
                $qty = (int) $res['qty'];
                $beforeConfirmed = (int) $stock['confirmed_qty'];
                $afterConfirmed = max(0, $beforeConfirmed - $qty);
                Db::name('sku_stocks')->where('id', (int) $stock['id'])->update([
                    'confirmed_qty' => $afterConfirmed,
                    'version'       => (int) $stock['version'] + 1,
                    'updated_at'    => $now,
                ]);
            }

            Db::name('stock_reservations')->where('id', (int) $res['id'])->update([
                'status'     => 'ERP_DEDUCTED',
                'updated_at' => $now,
            ]);
        }
    }
}
