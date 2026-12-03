<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Service;

use app\integration\Jushuitan\Client\JushuitanOpenApiClient;
use app\integration\Jushuitan\Mapper\JushuitanOutboundMapper;
use app\integration\Jushuitan\Repository\JushuitanIntegrationRepository;
use RuntimeException;
use think\facade\Db;
use Throwable;

/**
 * 聚水潭出库发货、多包裹物流同步与主动对账补偿服务（V14.5 并发安全与幂等版）
 *
 * 核心保障：
 * 1. 所有订单状态读取与判断全部在 Db::transaction + orders.lock(true) 内部执行，彻底消除事务外脏读竞态；
 * 2. 固定加锁顺序：orders -> order_items (id ASC) -> order_shipment_batches -> order_packages，并对 1213/1205 死锁/锁等待进行有限次数重试；
 * 3. 强状态机校验：CANCELLED/REFUNDED/CLOSED 终态拒绝出库，RECEIVED/COMPLETED/PARTIAL_RECEIVED 拒绝回退，未支付/非法状态拒绝流转；
 * 4. 严格明细关联：基于 order_items.outer_oi_id（或校验归属的 erp_sku_id/sku_code）绑定，严禁将 ERP 内部 oi_id 强转为本地主键、严禁 sku_id=0 兜底、严禁 qty<=0 或超额发货；
 * 5. 多包裹与多批次幂等：以 (order_id, erp_io_id) 唯一约束定位批次，以 (shipment_batch_id, tracking_no) 唯一约束定位包裹，处理并发 1062 冲突并防止重复累加发货数；
 * 6. 履约方式区分：支持 LOGISTICS（缺单号记录 PENDING_TRACKING 不推进已发货，支持后续补录与更新）、SELF_PICKUP、NO_LOGISTICS。
 */
final class JushuitanOutboundService
{
    public const PATH_OUTBOUND_SIMPLE_QUERY = '/open/orders/out/simple/query';
    private const MAX_TX_RETRIES = 3;

    public function __construct(
        private readonly JushuitanOpenApiClient $client = new JushuitanOpenApiClient(),
        private readonly JushuitanOutboundMapper $mapper = new JushuitanOutboundMapper(),
        private readonly JushuitanIntegrationRepository $integrationRepo = new JushuitanIntegrationRepository()
    ) {
    }

    /**
     * 将标准化出库发货数据幂等写入履约模型（含行锁、死锁重试与强状态机保护）
     */
    public function applyNormalizedShipment(array $shipment, int $integrationId = 0): array
    {
        $soId = trim((string) ($shipment['so_id'] ?? ''));
        if ($soId === '') {
            throw new RuntimeException('出库消息缺少商城订单号 so_id');
        }

        $now = date('Y-m-d H:i:s');
        $erpOutId = trim((string) ($shipment['erp_out_id'] ?? ''));
        if ($erpOutId === '') {
            $this->recordOutboundAlert('OUTBOUND_MISSING_ERP_OUT_ID', $soId, '出库回调缺少唯一出库单号 erp_out_id(io_id)，已拒绝创建履约批次', $shipment, $now);
            throw new RuntimeException("出库单唯一标识 erp_out_id(io_id) 不能为空 (so_id={$soId})");
        }

        $trackingNos = array_values(array_unique(array_filter(array_map('trim', (array) ($shipment['tracking_nos'] ?? [])))));
        $shippedAt = (string) (($shipment['shipped_at'] ?? '') ?: $now);

        return $this->runWithDeadlockRetry(function () use (
            $soId,
            $erpOutId,
            $trackingNos,
            $shippedAt,
            $shipment,
            $integrationId,
            $now
        ): array {
            return Db::transaction(function () use (
                $soId,
                $erpOutId,
                $trackingNos,
                $shippedAt,
                $shipment,
                $integrationId,
                $now
            ): array {
                // 1. 事务内行锁读取最新订单，彻底杜绝事务外读取旧状态引发的并发竞态
                $order = Db::name('orders')
                    ->where('order_no', $soId)
                    ->lock(true)
                    ->find();
                if (!$order) {
                    throw new RuntimeException("商城未找到对应订单 so_id={$soId}");
                }

                $orderId = (int) $order['id'];
                $storeId = (int) $order['store_id'];
                $curStatus = $this->resolveCurrentOrderStatus($order);

                // 2. Service 层严格状态机校验
                if ($this->mapper->isTerminalBlockedStatus($curStatus)) {
                    $this->recordOutboundAlert(
                        'OUTBOUND_TERMINAL_ORDER_CONFLICT',
                        $soId,
                        "终态订单({$curStatus})收到ERP出库消息，已拒绝推进发货",
                        ['erp_out_id' => $erpOutId, 'order_status' => $curStatus, 'shipment' => $shipment],
                        $now
                    );
                    return [
                        'order_id'     => $orderId,
                        'order_no'     => $soId,
                        'order_status' => $curStatus,
                        'skipped'      => true,
                        'reason'       => 'TERMINAL_ORDER_STATE',
                    ];
                }

                if ($this->mapper->isDeliveredOrCompletedStatus($curStatus)) {
                    $this->recordOutboundAlert(
                        'OUTBOUND_LATE_ON_DELIVERED_ORDER',
                        $soId,
                        "已收货/已完成订单({$curStatus})收到迟到ERP出库回调，已拦截并保持原状态",
                        ['erp_out_id' => $erpOutId, 'order_status' => $curStatus],
                        $now
                    );
                    return [
                        'order_id'     => $orderId,
                        'order_no'     => $soId,
                        'order_status' => $curStatus,
                        'skipped'      => true,
                        'idempotent'   => true,
                        'reason'       => 'ALREADY_DELIVERED_OR_COMPLETED',
                    ];
                }

                if (!$this->mapper->canAcceptOutbound($curStatus)) {
                    $this->recordOutboundAlert(
                        'OUTBOUND_INVALID_ORDER_STATE',
                        $soId,
                        "订单当前状态({$curStatus})不允许执行出库发货",
                        ['erp_out_id' => $erpOutId, 'order_status' => $curStatus],
                        $now
                    );
                    return [
                        'order_id'     => $orderId,
                        'order_no'     => $soId,
                        'order_status' => $curStatus,
                        'skipped'      => true,
                        'reason'       => 'INVALID_ORDER_STATE',
                    ];
                }

                // 3. 确定履约方式（优先采用订单/报文中的自提或无需物流标记）
                $orderFulfillment = strtoupper(trim((string) ($order['fulfillment_type'] ?? '')));
                $payloadFulfillment = strtoupper(trim((string) ($shipment['fulfillment_type'] ?? JushuitanOutboundMapper::FULFILLMENT_LOGISTICS)));
                $fulfillmentType = in_array($orderFulfillment, [JushuitanOutboundMapper::FULFILLMENT_SELF_PICKUP, JushuitanOutboundMapper::FULFILLMENT_NO_LOGISTICS], true)
                    ? $orderFulfillment
                    : $payloadFulfillment;
                $requiresTracking = ($fulfillmentType === JushuitanOutboundMapper::FULFILLMENT_LOGISTICS);

                // 4. 校验仓库映射（严禁回退 1 号仓）
                $warehouseId = $this->resolveWarehouseId($integrationId, (int) ($shipment['erp_wms_co_id'] ?? 0), $soId);
                $logistics = $this->resolveLogisticsMapping(
                    (string) ($shipment['erp_lc_id'] ?? ''),
                    (string) ($shipment['logistics_company'] ?? '')
                );

                // 5. 普通物流单号为空：记录待补录单号批次并告警，绝不推进订单为已发货
                $batchNo = 'JST_OUT_' . $erpOutId;
                if ($requiresTracking && empty($trackingNos)) {
                    $batchId = $this->upsertShipmentBatch(
                        $orderId,
                        $soId,
                        $storeId,
                        $warehouseId,
                        $fulfillmentType,
                        $batchNo,
                        $erpOutId,
                        $logistics,
                        'PENDING_TRACKING',
                        $shippedAt,
                        $now
                    );
                    $this->recordOutboundAlert(
                        'OUTBOUND_EMPTY_TRACKING_NO',
                        $soId,
                        '普通物流出库回调缺少物流单号，已登记待补录批次，未推进订单为已发货',
                        ['erp_out_id' => $erpOutId, 'batch_id' => $batchId],
                        $now
                    );
                    return [
                        'order_id'     => $orderId,
                        'order_no'     => $soId,
                        'batch_id'     => $batchId,
                        'order_status' => $curStatus,
                        'skipped'      => true,
                        'reason'       => 'EMPTY_TRACKING_NO',
                    ];
                }

                // 6. 锁定订单商品明细（按 id ASC 固定顺序，防死锁）
                $orderItems = Db::name('order_items')
                    ->where('order_id', $orderId)
                    ->order('id', 'asc')
                    ->lock(true)
                    ->select()
                    ->toArray();

                // 7. 幂等创建或命中稳定 ERP 出库批次（处理 uk_order_erp_io 并发插入冲突）
                $batchId = $this->upsertShipmentBatch(
                    $orderId,
                    $soId,
                    $storeId,
                    $warehouseId,
                    $fulfillmentType,
                    $batchNo,
                    $erpOutId,
                    $logistics,
                    'SHIPPED',
                    $shippedAt,
                    $now
                );

                $packageIds = [];
                $updatedTrackingCount = 0;
                $idempotentHitCount = 0;

                if (!$requiresTracking && empty($trackingNos)) {
                    // 自提 / 无需物流：生成稳定虚拟包裹记录以便前端/小程序展示完整履约轨迹
                    $virtualTracking = ($fulfillmentType === JushuitanOutboundMapper::FULFILLMENT_SELF_PICKUP ? 'PICKUP_' : 'NOLOG_') . $erpOutId;
                    $trackingNos = [$virtualTracking];
                }

                // 8. 在当前出库批次范围内处理多包裹、单号更新及并发幂等
                $existingBatchPkgs = Db::name('order_packages')
                    ->where('shipment_batch_id', $batchId)
                    ->order('id', 'asc')
                    ->lock(true)
                    ->select()
                    ->toArray();

                if (
                    $requiresTracking
                    && count($existingBatchPkgs) === 1
                    && count($trackingNos) === 1
                    && (string) $existingBatchPkgs[0]['tracking_no'] !== $trackingNos[0]
                ) {
                    $pkgId = (int) $existingBatchPkgs[0]['id'];
                    $oldNo = (string) $existingBatchPkgs[0]['tracking_no'];
                    Db::name('order_packages')->where('id', $pkgId)->update([
                        'logistics_code'    => $logistics['logistics_code'],
                        'logistics_company' => $logistics['logistics_company'],
                        'tracking_no'       => $trackingNos[0],
                        'updated_at'        => $now,
                    ]);
                    $this->insertTraceIdempotent(
                        $pkgId,
                        $orderId,
                        $storeId,
                        $logistics['logistics_code'],
                        $trackingNos[0],
                        $now,
                        'TRACKING_UPDATED',
                        "ERP更新物流单号：{$oldNo} -> {$trackingNos[0]}",
                        sha1($pkgId . '|TRACKING_UPDATED|' . $trackingNos[0])
                    );
                    $packageIds[] = $pkgId;
                    $updatedTrackingCount++;
                } else {
                    foreach ($trackingNos as $idx => $tNo) {
                        // 严格按 (shipment_batch_id, tracking_no) 查找，杜绝不同批次同单号互相覆盖
                        $pkg = Db::name('order_packages')
                            ->where('shipment_batch_id', $batchId)
                            ->where('tracking_no', $tNo)
                            ->lock(true)
                            ->find();

                        if ($pkg) {
                            $pkgId = (int) $pkg['id'];
                            $idempotentHitCount++;
                        } else {
                            $pkgId = $this->insertPackageIdempotent(
                                $orderId,
                                $soId,
                                $storeId,
                                $batchId,
                                $warehouseId,
                                $idx,
                                $logistics,
                                $tNo,
                                $shippedAt,
                                $now,
                                $isNewPkg
                            );

                            if ($isNewPkg) {
                                // 多包裹时仅在首包裹或明细绑定时写入，严禁重复累加 order_items.shipped_qty
                                if ($idx === 0 && !empty($shipment['items'])) {
                                    $this->bindPackageItemsStrict(
                                        $orderId,
                                        $storeId,
                                        $warehouseId,
                                        $batchId,
                                        $pkgId,
                                        $orderItems,
                                        (array) $shipment['items'],
                                        $soId,
                                        $erpOutId,
                                        $now
                                    );
                                }

                                $desc = $requiresTracking
                                    ? sprintf('仓库已出库发货，承运商：%s，单号：%s', $logistics['logistics_company'], $tNo)
                                    : ($fulfillmentType === JushuitanOutboundMapper::FULFILLMENT_SELF_PICKUP
                                        ? '订单已备货完成，等待门店自提'
                                        : '订单已按无需物流方式完成履约出库');

                                $this->insertTraceIdempotent(
                                    $pkgId,
                                    $orderId,
                                    $storeId,
                                    $logistics['logistics_code'],
                                    $tNo,
                                    $shippedAt,
                                    'SHIPPED',
                                    $desc,
                                    sha1($pkgId . '|SHIPPED|' . $tNo . '|' . $shippedAt)
                                );
                            } else {
                                $idempotentHitCount++;
                            }
                        }

                        $packageIds[] = $pkgId;
                    }
                }

                // 9. 更新批次包裹数与主订单状态（同步 status 与 order_status）
                $batchPkgCount = (int) Db::name('order_packages')->where('shipment_batch_id', $batchId)->count();
                Db::name('order_shipment_batches')->where('id', $batchId)->update([
                    'package_count' => $batchPkgCount,
                    'batch_status'  => 'SHIPPED',
                    'ship_status'   => 'SHIPPED',
                    'updated_at'    => $now,
                ]);

                // 依据实际明细发货累计判断是否全部发货（若存在明细则结合报文 is_all_shipped 综合判定）
                $isAllShipped = (bool) ($shipment['is_all_shipped'] ?? true);
                if (!empty($orderItems) && !empty($shipment['items'])) {
                    $allItemsSatisfied = true;
                    foreach ($orderItems as $oi) {
                        $allowable = max(0, (int) $oi['qty'] - (int) ($oi['refunded_qty'] ?? 0));
                        if ((int) ($oi['shipped_qty'] ?? 0) < $allowable) {
                            $allItemsSatisfied = false;
                            break;
                        }
                    }
                    $isAllShipped = $isAllShipped && $allItemsSatisfied;
                }

                $nextStatus = $this->mapper->resolveNextOrderStatus($curStatus, $isAllShipped);
                $orderUpdate = ['updated_at' => $now];
                if ($nextStatus !== $curStatus) {
                    $orderUpdate['status'] = $nextStatus;
                    $orderUpdate['order_status'] = $nextStatus;
                    $orderUpdate['ship_status'] = $nextStatus === 'SHIPPED' ? 'ALL_SHIPPED' : 'PARTIAL_SHIPPED';
                }
                if (empty($order['shipped_at'])) {
                    $orderUpdate['shipped_at'] = $shippedAt;
                }
                if (array_key_exists('first_shipped_at', $order) && empty($order['first_shipped_at'])) {
                    $orderUpdate['first_shipped_at'] = $shippedAt;
                }
                if ($nextStatus === 'SHIPPED' && array_key_exists('all_shipped_at', $order) && empty($order['all_shipped_at'])) {
                    $orderUpdate['all_shipped_at'] = $shippedAt;
                }

                Db::name('orders')->where('id', $orderId)->update($orderUpdate);

                if ($nextStatus !== $curStatus) {
                    Db::name('order_status_logs')->insert([
                        'order_id'      => $orderId,
                        'store_id'      => $storeId,
                        'from_status'   => $curStatus,
                        'to_status'     => $nextStatus,
                        'action'        => 'ERP_OUTBOUND_SHIP',
                        'operator_type' => 'ERP',
                        'operator_id'   => 0,
                        'remark'        => sprintf('聚水潭出库单(%s)同步发货，履约方式:%s', $erpOutId, $fulfillmentType),
                        'created_at'    => $now,
                    ]);
                }

                return [
                    'order_id'               => $orderId,
                    'order_no'               => $soId,
                    'order_status'           => $nextStatus,
                    'batch_id'               => $batchId,
                    'package_ids'            => $packageIds,
                    'fulfillment_type'       => $fulfillmentType,
                    'updated_tracking_count' => $updatedTrackingCount,
                    'idempotent'             => $idempotentHitCount > 0 && $idempotentHitCount === count($trackingNos) && $updatedTrackingCount === 0,
                ];
            });
        });
    }

    /**
     * 定时主动拉取销售出库单补偿（/open/orders/out/simple/query），兜底消息漏推或回调失败
     */
    public function reconcileOutboundByTimeWindow(string $modifiedBegin, string $modifiedEnd, ?string $env = null): array
    {
        $integration = $this->integrationRepo->getIntegration($env);
        $envNorm = (string) $integration['env'];
        $integrationId = (int) $integration['id'];

        $pageIndex = 1;
        $processed = 0;

        do {
            $resp = $this->client->post(
                self::PATH_OUTBOUND_SIMPLE_QUERY,
                [
                    'modified_begin' => $modifiedBegin,
                    'modified_end'   => $modifiedEnd,
                    'page_index'     => $pageIndex,
                    'page_size'      => 30,
                ],
                'OUTBOUND',
                'RECONCILE_' . date('YmdHi'),
                $envNorm
            );
            if (!$resp->isSuccess() || !is_array($resp->data)) {
                break;
            }

            $datas = is_array($resp->data['datas'] ?? null) ? $resp->data['datas'] : [];
            foreach ($datas as $row) {
                if (!is_array($row) || empty($row['so_id']) || empty($row['io_id'])) {
                    continue;
                }
                $normalized = $this->mapper->mapToNormalizedShipment($row, 'out.simple.query');
                $this->applyNormalizedShipment($normalized, $integrationId);
                $processed++;
            }

            $hasNext = (bool) ($resp->data['has_next'] ?? false);
            $pageIndex++;
        } while ($hasNext && $pageIndex <= 100);

        return ['env' => $envNorm, 'processed' => $processed];
    }

    private function resolveCurrentOrderStatus(array $order): string
    {
        $st = trim((string) ($order['status'] ?? ''));
        $ost = trim((string) ($order['order_status'] ?? ''));
        if ($st !== '' && $this->mapper->isTerminalBlockedStatus($st)) {
            return $st;
        }
        if ($ost !== '' && $this->mapper->isTerminalBlockedStatus($ost)) {
            return $ost;
        }
        return $st !== '' ? $st : $ost;
    }

    /**
     * 对 MySQL 死锁(1213)与锁等待超时(1205)执行有限次数指数退避重试
     */
    private function runWithDeadlockRetry(callable $fn): array
    {
        $attempt = 0;
        while (true) {
            try {
                return $fn();
            } catch (Throwable $e) {
                $attempt++;
                if ($attempt >= self::MAX_TX_RETRIES || !$this->isRetryableLockException($e)) {
                    throw $e;
                }
                usleep($attempt * 50000);
            }
        }
    }

    private function isRetryableLockException(Throwable $e): bool
    {
        $msg = $e->getMessage();
        return str_contains($msg, 'SQLSTATE[40001]')
            || str_contains($msg, '1213')
            || str_contains($msg, '1205')
            || stripos($msg, 'Deadlock found') !== false
            || stripos($msg, 'Lock wait timeout') !== false;
    }

    private function isDuplicateKeyException(Throwable $e): bool
    {
        $msg = $e->getMessage();
        return str_contains($msg, 'SQLSTATE[23000]')
            || str_contains($msg, '1062')
            || stripos($msg, 'Duplicate entry') !== false;
    }

    private function upsertShipmentBatch(
        int $orderId,
        string $soId,
        int $storeId,
        int $warehouseId,
        string $fulfillmentType,
        string $batchNo,
        string $erpOutId,
        array $logistics,
        string $batchStatus,
        string $shippedAt,
        string $now
    ): int {
        $batch = Db::name('order_shipment_batches')
            ->where('order_id', $orderId)
            ->where('erp_io_id', $erpOutId)
            ->lock(true)
            ->find();

        if ($batch) {
            return (int) $batch['id'];
        }

        try {
            return (int) Db::name('order_shipment_batches')->insertGetId([
                'order_id'          => $orderId,
                'order_no'          => $soId,
                'store_id'          => $storeId,
                'warehouse_id'      => $warehouseId,
                'fulfillment_type'  => $fulfillmentType,
                'batch_no'          => $batchNo,
                'erp_io_id'         => $erpOutId,
                'erp_out_id'        => $erpOutId,
                'logistics_code'    => $logistics['logistics_code'],
                'logistics_company' => $logistics['logistics_company'],
                'batch_status'      => $batchStatus,
                'ship_status'       => $batchStatus,
                'sync_source'       => 'ERP',
                'shipped_at'        => $shippedAt,
                'created_at'        => $now,
                'updated_at'        => $now,
            ]);
        } catch (Throwable $e) {
            if ($this->isDuplicateKeyException($e)) {
                $existing = Db::name('order_shipment_batches')
                    ->where('order_id', $orderId)
                    ->where('erp_io_id', $erpOutId)
                    ->find();
                if ($existing) {
                    return (int) $existing['id'];
                }
            }
            throw $e;
        }
    }

    private function insertPackageIdempotent(
        int $orderId,
        string $soId,
        int $storeId,
        int $batchId,
        int $warehouseId,
        int $idx,
        array $logistics,
        string $trackingNo,
        string $shippedAt,
        string $now,
        ?bool &$isNew = null
    ): int {
        try {
            $pkgId = (int) Db::name('order_packages')->insertGetId([
                'order_id'          => $orderId,
                'order_no'          => $soId,
                'store_id'          => $storeId,
                'shipment_batch_id' => $batchId,
                'warehouse_id'      => $warehouseId,
                'package_no'        => sprintf('PKG_%d_%d', $batchId, $idx + 1),
                'logistics_code'    => $logistics['logistics_code'],
                'logistics_company' => $logistics['logistics_company'],
                'tracking_no'       => $trackingNo,
                'status'            => 'IN_TRANSIT',
                'package_status'    => 'IN_TRANSIT',
                'sync_source'       => 'ERP',
                'shipped_at'        => $shippedAt,
                'created_at'        => $now,
                'updated_at'        => $now,
            ]);
            $isNew = true;
            return $pkgId;
        } catch (Throwable $e) {
            if ($this->isDuplicateKeyException($e)) {
                $existing = Db::name('order_packages')
                    ->where('shipment_batch_id', $batchId)
                    ->where('tracking_no', $trackingNo)
                    ->find();
                if ($existing) {
                    $isNew = false;
                    return (int) $existing['id'];
                }
            }
            throw $e;
        }
    }

    private function insertTraceIdempotent(
        int $pkgId,
        int $orderId,
        int $storeId,
        string $logisticsCode,
        string $trackingNo,
        string $traceTime,
        string $nodeStatus,
        string $desc,
        string $traceHash
    ): void {
        try {
            if (Db::name('logistics_traces')->where('package_id', $pkgId)->where('trace_hash', $traceHash)->find()) {
                return;
            }
            Db::name('logistics_traces')->insert([
                'package_id'     => $pkgId,
                'order_id'       => $orderId,
                'store_id'       => $storeId,
                'logistics_code' => $logisticsCode,
                'tracking_no'    => $trackingNo,
                'trace_time'     => $traceTime,
                'node_status'    => $nodeStatus,
                'trace_status'   => $nodeStatus,
                'description'    => $desc,
                'trace_desc'     => $desc,
                'trace_hash'     => $traceHash,
                'created_at'     => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            if (!$this->isDuplicateKeyException($e)) {
                throw $e;
            }
        }
    }

    private function resolveWarehouseId(int $integrationId, int $wmsCoId, string $soId = ''): int
    {
        if ($wmsCoId > 0) {
            $q = Db::name('erp_warehouse_mappings')->where('erp_wms_co_id', $wmsCoId)->where('status', 1);
            if ($integrationId > 0) {
                $q->where('integration_id', $integrationId);
            }
            $row = $q->find();
            if ($row) {
                return (int) $row['warehouse_id'];
            }
            $wh = Db::name('warehouses')->where('erp_wms_co_id', (string) $wmsCoId)->where('status', 1)->find();
            if ($wh) {
                return (int) $wh['id'];
            }
        }
        $this->recordOutboundAlert(
            'WAREHOUSE_MAPPING_MISSING',
            $soId !== '' ? $soId : ('WMS_' . $wmsCoId),
            "缺失聚水潭仓库映射(erp_wms_co_id={$wmsCoId})，禁止默认写入主仓",
            ['integration_id' => $integrationId, 'erp_wms_co_id' => $wmsCoId],
            date('Y-m-d H:i:s')
        );
        throw new RuntimeException("缺失聚水潭仓库映射(erp_wms_co_id={$wmsCoId})");
    }

    private function recordOutboundAlert(string $alertType, string $bizNo, string $title, array $detail, string $now): void
    {
        try {
            Db::name('erp_alert_records')->insert([
                'alert_type'  => $alertType,
                'alert_level' => 'CRITICAL',
                'biz_no'      => mb_substr($bizNo, 0, 64),
                'title'       => mb_substr($title, 0, 160),
                'detail'      => json_encode($detail, JSON_UNESCAPED_UNICODE),
                'status'      => 'OPEN',
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);
        } catch (Throwable) {
        }
    }

    private function resolveLogisticsMapping(string $erpLcId, string $erpCompany): array
    {
        if ($erpLcId !== '') {
            $row = Db::name('erp_logistics_mappings')
                ->where('erp_platform', 'JUSHUITAN')
                ->where('erp_lc_id', $erpLcId)
                ->where('status', 1)
                ->find();
            if ($row) {
                return [
                    'logistics_code'    => (string) $row['logistics_code'],
                    'logistics_company' => (string) $row['logistics_company'],
                ];
            }
        }
        return [
            'logistics_code'    => $erpLcId !== '' ? strtoupper($erpLcId) : 'OTHER',
            'logistics_company' => $erpCompany !== '' ? $erpCompany : '其他物流',
        ];
    }

    /**
     * 严格绑定出库商品明细：
     * 1. 优先使用稳定 outer_oi_id 精确匹配；其次按归属本订单的 erp_sku_id / sku_code 唯一匹配；严禁将未验证 ERP oi_id 强转本地主键；
     * 2. 找不到本地明细时拒绝入账（严禁 sku_id=0 兜底）；
     * 3. 校验 shipped_qty > 0（严禁 max(1, qty) 掩盖异常）；
     * 4. 校验累计发货数量不超过 order_items.qty - order_items.refunded_qty，并同步更新 order_items.shipped_qty。
     *
     * @param array<int, array<string, mixed>> $orderItems 已加行锁的订单明细数组（引用更新 shipped_qty）
     */
    private function bindPackageItemsStrict(
        int $orderId,
        int $storeId,
        int $warehouseId,
        int $batchId,
        int $packageId,
        array &$orderItems,
        array $items,
        string $soId,
        string $erpOutId,
        string $now
    ): void {
        $byOuterOiId = [];
        $byErpSku = [];
        $bySkuCode = [];

        foreach ($orderItems as $idx => $oi) {
            $outerId = trim((string) ($oi['outer_oi_id'] ?? ''));
            if ($outerId !== '') {
                $byOuterOiId[$outerId] = $idx;
            }
            $erpSku = trim((string) ($oi['erp_sku_id'] ?? ''));
            if ($erpSku !== '') {
                $byErpSku[$erpSku][] = $idx;
            }
            $skuCode = trim((string) ($oi['sku_code'] ?? ''));
            if ($skuCode !== '') {
                $bySkuCode[$skuCode][] = $idx;
            }
        }

        foreach ($items as $it) {
            $shipQty = (int) ($it['shipped_qty'] ?? 0);
            if ($shipQty <= 0) {
                $this->recordOutboundAlert(
                    'OUTBOUND_INVALID_ITEM_QTY',
                    $soId,
                    "出库明细数量非法(qty={$shipQty})，已拒绝入账",
                    ['erp_out_id' => $erpOutId, 'item' => $it],
                    $now
                );
                throw new RuntimeException("出库明细发货数量必须大于 0 (so_id={$soId}, erp_out_id={$erpOutId})");
            }

            $outerOiId = trim((string) ($it['outer_oi_id'] ?? ''));
            $erpSkuId = trim((string) ($it['erp_sku_id'] ?? ''));
            $shopSkuId = trim((string) ($it['shop_sku_id'] ?? ''));

            $matchedIdx = null;
            if ($outerOiId !== '' && isset($byOuterOiId[$outerOiId])) {
                $matchedIdx = $byOuterOiId[$outerOiId];
            } elseif ($erpSkuId !== '' && isset($byErpSku[$erpSkuId]) && count($byErpSku[$erpSkuId]) === 1) {
                $matchedIdx = $byErpSku[$erpSkuId][0];
            } elseif ($shopSkuId !== '' && isset($bySkuCode[$shopSkuId]) && count($bySkuCode[$shopSkuId]) === 1) {
                $matchedIdx = $bySkuCode[$shopSkuId][0];
            }

            if ($matchedIdx === null) {
                $this->recordOutboundAlert(
                    'OUTBOUND_ITEM_MAPPING_FAILED',
                    $soId,
                    'ERP出库明细无法匹配本地订单商品明细，已拒绝入账(禁止sku_id=0兜底)',
                    ['erp_out_id' => $erpOutId, 'item' => $it],
                    $now
                );
                throw new RuntimeException(sprintf(
                    '出库明细关联失败(so_id=%s, erp_out_id=%s, outer_oi_id=%s, erp_sku_id=%s)',
                    $soId,
                    $erpOutId,
                    $outerOiId,
                    $erpSkuId
                ));
            }

            $oi = &$orderItems[$matchedIdx];
            $oiId = (int) $oi['id'];
            $localSkuId = (int) ($oi['sku_id'] ?? 0);
            if ($localSkuId <= 0 || (int) $oi['order_id'] !== $orderId) {
                throw new RuntimeException("订单明细归属或 SKU 校验失败(order_item_id={$oiId})");
            }
            if ($erpSkuId !== '' && !empty($oi['erp_sku_id']) && (string) $oi['erp_sku_id'] !== $erpSkuId) {
                throw new RuntimeException("出库明细 ERP SKU({$erpSkuId}) 与本地订单明细({$oi['erp_sku_id']})不一致");
            }
            if (!empty($oi['assigned_warehouse_id']) && (int) $oi['assigned_warehouse_id'] > 0 && (int) $oi['assigned_warehouse_id'] !== $warehouseId) {
                // 分仓改派允许记录审计日志但不静默丢弃
                $this->recordOutboundAlert(
                    'OUTBOUND_WAREHOUSE_REASSIGNED',
                    $soId,
                    "出库仓库(#{$warehouseId})与下单分配仓(#{$oi['assigned_warehouse_id']})不同",
                    ['erp_out_id' => $erpOutId, 'order_item_id' => $oiId],
                    $now
                );
            }

            $existsPkgItem = Db::name('order_package_items')
                ->where('package_id', $packageId)
                ->where('order_item_id', $oiId)
                ->find();
            if ($existsPkgItem) {
                continue;
            }

            $allowable = max(0, (int) $oi['qty'] - (int) ($oi['refunded_qty'] ?? 0));
            $currentShipped = (int) ($oi['shipped_qty'] ?? 0);
            if ($currentShipped + $shipQty > $allowable) {
                $this->recordOutboundAlert(
                    'OUTBOUND_OVER_SHIP_QTY',
                    $soId,
                    "出库累计发货数({$currentShipped}+{$shipQty})超过允许发货数({$allowable})，已拒绝",
                    ['erp_out_id' => $erpOutId, 'order_item_id' => $oiId, 'item' => $it],
                    $now
                );
                throw new RuntimeException("出库累计发货数量超过订单明细允许发货数量(order_item_id={$oiId})");
            }

            try {
                Db::name('order_package_items')->insert([
                    'package_id'        => $packageId,
                    'shipment_batch_id' => $batchId,
                    'order_id'          => $orderId,
                    'store_id'          => $storeId,
                    'order_item_id'     => $oiId,
                    'sku_id'            => $localSkuId,
                    'sku_code'          => (string) ($oi['sku_code'] ?? ''),
                    'product_name'      => (string) ($oi['product_name'] ?? ''),
                    'spec_name'         => (string) ($oi['spec_name'] ?? ''),
                    'qty'               => $shipQty,
                    'shipped_qty'       => $shipQty,
                    'created_at'        => $now,
                ]);
            } catch (Throwable $e) {
                if ($this->isDuplicateKeyException($e)) {
                    continue;
                }
                throw $e;
            }

            $newShipped = $currentShipped + $shipQty;
            Db::name('order_items')->where('id', $oiId)->update([
                'shipped_qty' => $newShipped,
                'updated_at'  => $now,
            ]);
            $oi['shipped_qty'] = $newShipped;
        }
    }
}
