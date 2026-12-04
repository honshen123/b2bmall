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
 * 聚水潭出库发货、多包裹商品明细关联与主动对账补偿服务（V14.6 生产级并发安全与幂等版）
 *
 * V14.6 核心加固：
 * 1. 普通商品订单严禁在缺少有效商品明细时推进为 SHIPPED/PARTIAL_SHIPPED：
 *    优先调用 /open/orders/out/simple/query 补齐明细，无法补齐时落 PENDING_VERIFY 批次并告警；
 * 2. 彻底修复多包裹商品明细关联：支持 packages[] 每个包裹独立保存 erp_package_id 与 order_package_items；
 *    重复回调核对已有包裹明细数量一致才幂等返回，数量冲突则抛出异常并告警（绝不静默 continue）；
 * 3. 全部发货状态严格依据全订单所有 order_items 的累计 shipped_qty >= (qty - refunded_qty) 判定，不轻信报文标志；
 * 4. 所有订单读取与状态机判定在 Db::transaction + orders.lock(true) 内部完成，固定锁顺序并支持 1213/1205 死锁重试；
 * 5. 数据库唯一约束 uk_order_erp_io / uk_batch_tracking / uk_batch_erp_pkg / uk_pkg_order_item 与 1062 冲突重查兜底。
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
     * 将标准化出库发货数据幂等写入履约模型（含行锁、死锁重试、明细核实与多包裹绑定）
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

        // 若未提供商品明细且非主动查单来源，尝试在事务外通过官方查询接口补齐（失败不阻塞，由事务内进入 PENDING_VERIFY）
        if (!$this->hasAnyShipmentItems($shipment) && (($shipment['method'] ?? '') !== 'out.simple.query') && !empty($shipment['allow_erp_backfill'])) {
            $backfilled = $this->tryBackfillItemsFromErp($soId, $erpOutId);
            if (!empty($backfilled)) {
                $shipment['items'] = $backfilled;
                $shipment['has_items'] = true;
            }
        }

        $shippedAt = (string) (($shipment['shipped_at'] ?? '') ?: $now);

        return $this->runWithDeadlockRetry(function () use (
            $soId,
            $erpOutId,
            $shippedAt,
            $shipment,
            $integrationId,
            $now
        ): array {
            return Db::transaction(function () use (
                $soId,
                $erpOutId,
                $shippedAt,
                $shipment,
                $integrationId,
                $now
            ): array {
                // 1. 事务内行锁读取最新订单，彻底杜绝事务外脏读竞态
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
                        ['erp_out_id' => $erpOutId, 'order_status' => $curStatus],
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

                // 3. 履约方式识别
                $orderFulfillment = strtoupper(trim((string) ($order['fulfillment_type'] ?? '')));
                $payloadFulfillment = strtoupper(trim((string) ($shipment['fulfillment_type'] ?? JushuitanOutboundMapper::FULFILLMENT_LOGISTICS)));
                $fulfillmentType = in_array($orderFulfillment, [JushuitanOutboundMapper::FULFILLMENT_SELF_PICKUP, JushuitanOutboundMapper::FULFILLMENT_NO_LOGISTICS], true)
                    ? $orderFulfillment
                    : $payloadFulfillment;
                $requiresTracking = ($fulfillmentType === JushuitanOutboundMapper::FULFILLMENT_LOGISTICS);

                // 4. 校验仓库映射（严禁回退 1 号仓）
                $warehouseId = $this->resolveWarehouseId($integrationId, (int) ($shipment['erp_wms_co_id'] ?? 0), $soId);
                $defaultLogistics = $this->resolveLogisticsMapping(
                    (string) ($shipment['erp_lc_id'] ?? ''),
                    (string) ($shipment['logistics_company'] ?? '')
                );

                // 5. 锁定订单商品明细（固定按 id ASC，防死锁）
                $orderItems = Db::name('order_items')
                    ->where('order_id', $orderId)
                    ->order('id', 'asc')
                    ->lock(true)
                    ->select()
                    ->toArray();

                $batchNo = 'JST_OUT_' . $erpOutId;

                // 6. 普通商品订单缺少有效出库明细：严禁默认全部发货！登记 PENDING_VERIFY 并告警
                $hasItems = $this->hasAnyShipmentItems($shipment);
                if (!empty($orderItems) && !$hasItems) {
                    $batchId = $this->upsertShipmentBatch(
                        $orderId,
                        $soId,
                        $storeId,
                        $warehouseId,
                        $fulfillmentType,
                        $batchNo,
                        $erpOutId,
                        $defaultLogistics,
                        'PENDING_VERIFY',
                        'PENDING_VERIFY',
                        $shippedAt,
                        $now
                    );
                    if (array_key_exists('outbound_verify_status', $order)) {
                        Db::name('orders')->where('id', $orderId)->update([
                            'outbound_verify_status' => 'PENDING_VERIFY',
                            'updated_at'             => $now,
                        ]);
                    }
                    $this->recordOutboundAlert(
                        'OUTBOUND_MISSING_ITEMS_PENDING_VERIFY',
                        $soId,
                        'ERP出库回调缺少商品明细，已置为待核实(PENDING_VERIFY)，未推进订单为已发货',
                        ['erp_out_id' => $erpOutId, 'batch_id' => $batchId],
                        $now
                    );
                    return [
                        'order_id'               => $orderId,
                        'order_no'               => $soId,
                        'batch_id'               => $batchId,
                        'order_status'           => $curStatus,
                        'outbound_verify_status' => 'PENDING_VERIFY',
                        'skipped'                => true,
                        'reason'                 => 'MISSING_ITEMS_PENDING_VERIFY',
                    ];
                }

                // 6.5 多包裹结构缺少 ERP 官方稳定包裹 ID：严禁使用数组下标兜底，直接转入 PENDING_VERIFY 待核实
                if ($this->hasPackageMissingStableId($shipment)) {
                    $batchId = $this->upsertShipmentBatch(
                        $orderId,
                        $soId,
                        $storeId,
                        $warehouseId,
                        $fulfillmentType,
                        $batchNo,
                        $erpOutId,
                        $defaultLogistics,
                        'PENDING_VERIFY',
                        'PENDING_VERIFY',
                        $shippedAt,
                        $now
                    );
                    if (array_key_exists('outbound_verify_status', $order)) {
                        Db::name('orders')->where('id', $orderId)->update([
                            'outbound_verify_status' => 'PENDING_VERIFY',
                            'updated_at'             => $now,
                        ]);
                    }
                    $this->recordOutboundAlert(
                        'OUTBOUND_MISSING_STABLE_PACKAGE_ID',
                        $soId,
                        'ERP多包裹出库回调缺少官方稳定包裹标识(erp_package_id/package_id/sub_io_id)，已转入PENDING_VERIFY待核实',
                        ['erp_out_id' => $erpOutId, 'batch_id' => $batchId],
                        $now
                    );
                    return [
                        'order_id'               => $orderId,
                        'order_no'               => $soId,
                        'batch_id'               => $batchId,
                        'order_status'           => $curStatus,
                        'outbound_verify_status' => 'PENDING_VERIFY',
                        'skipped'                => true,
                        'reason'                 => 'MISSING_STABLE_PACKAGE_ID',
                    ];
                }

                // 7. 组装标准化多包裹列表（每个包裹携带独立 erp_package_id、tracking_no 与 items）
                $normalizedPackages = $this->buildPackagePlan($shipment, $erpOutId, $fulfillmentType, $requiresTracking, $defaultLogistics);

                // 普通物流无任何有效物流单号：登记 PENDING_TRACKING 批次，不推进订单为已发货
                if ($requiresTracking && empty($normalizedPackages)) {
                    $batchId = $this->upsertShipmentBatch(
                        $orderId,
                        $soId,
                        $storeId,
                        $warehouseId,
                        $fulfillmentType,
                        $batchNo,
                        $erpOutId,
                        $defaultLogistics,
                        'PENDING_TRACKING',
                        'VERIFIED',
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

                // 8. 幂等创建或命中稳定 ERP 出库批次
                $batchId = $this->upsertShipmentBatch(
                    $orderId,
                    $soId,
                    $storeId,
                    $warehouseId,
                    $fulfillmentType,
                    $batchNo,
                    $erpOutId,
                    $defaultLogistics,
                    'SHIPPED',
                    'VERIFIED',
                    $shippedAt,
                    $now
                );

                $packageIds = [];
                $updatedTrackingCount = 0;
                $idempotentHitCount = 0;

                // 9. 处理同批次单包裹改单号场景 vs 多包裹逐包裹落库与明细强校验
                $existingBatchPkgs = Db::name('order_packages')
                    ->where('shipment_batch_id', $batchId)
                    ->order('id', 'asc')
                    ->lock(true)
                    ->select()
                    ->toArray();

                if (
                    $requiresTracking
                    && count($existingBatchPkgs) === 1
                    && count($normalizedPackages) === 1
                    && (string) $existingBatchPkgs[0]['tracking_no'] !== $normalizedPackages[0]['tracking_no']
                    && (
                        empty($normalizedPackages[0]['erp_package_id'])
                        || empty($existingBatchPkgs[0]['erp_package_id'])
                        || (string) $existingBatchPkgs[0]['erp_package_id'] === $normalizedPackages[0]['erp_package_id']
                    )
                ) {
                    $pkgId = (int) $existingBatchPkgs[0]['id'];
                    $oldNo = (string) $existingBatchPkgs[0]['tracking_no'];
                    $newPkg = $normalizedPackages[0];
                    $pkgLogistics = $newPkg['logistics'];

                    // 若同时携带商品明细，必须核对与原包裹明细一致（不重复累加，冲突则拒绝）
                    if (!empty($newPkg['items'])) {
                        $this->verifyExistingPackageItemsConsistent($orderId, $pkgId, $orderItems, $newPkg['items'], $soId, $erpOutId, $now);
                    }

                    Db::name('order_packages')->where('id', $pkgId)->update([
                        'logistics_code'    => $pkgLogistics['logistics_code'],
                        'logistics_company' => $pkgLogistics['logistics_company'],
                        'tracking_no'       => $newPkg['tracking_no'],
                        'updated_at'        => $now,
                    ]);
                    $this->insertTraceIdempotent(
                        $pkgId,
                        $orderId,
                        $storeId,
                        $pkgLogistics['logistics_code'],
                        $newPkg['tracking_no'],
                        $now,
                        'TRACKING_UPDATED',
                        "ERP更新物流单号：{$oldNo} -> {$newPkg['tracking_no']}",
                        sha1($pkgId . '|TRACKING_UPDATED|' . $newPkg['tracking_no'])
                    );
                    $packageIds[] = $pkgId;
                    $updatedTrackingCount++;
                } else {
                    foreach ($normalizedPackages as $idx => $pkgPlan) {
                        $tNo = $pkgPlan['tracking_no'];
                        $erpPkgId = $pkgPlan['erp_package_id'];
                        $pkgLogistics = $pkgPlan['logistics'];

                        // 优先按 (shipment_batch_id, erp_package_id) 查重，其次按 (shipment_batch_id, tracking_no)
                        $pkg = null;
                        if ($erpPkgId !== '') {
                            $pkg = Db::name('order_packages')
                                ->where('shipment_batch_id', $batchId)
                                ->where('erp_package_id', $erpPkgId)
                                ->lock(true)
                                ->find();
                        }
                        if (!$pkg) {
                            $pkg = Db::name('order_packages')
                                ->where('shipment_batch_id', $batchId)
                                ->where('tracking_no', $tNo)
                                ->lock(true)
                                ->find();
                        }

                        if ($pkg) {
                            $pkgId = (int) $pkg['id'];
                            // 重复回调必须核对包裹明细一致性，数量冲突严禁静默忽略
                            if (!empty($pkgPlan['items'])) {
                                $this->verifyExistingPackageItemsConsistent($orderId, $pkgId, $orderItems, $pkgPlan['items'], $soId, $erpOutId, $now);
                            }
                            $idempotentHitCount++;
                        } else {
                            $pkgId = $this->insertPackageIdempotent(
                                $orderId,
                                $soId,
                                $storeId,
                                $batchId,
                                $erpPkgId,
                                $warehouseId,
                                $idx,
                                $pkgLogistics,
                                $tNo,
                                $shippedAt,
                                $now,
                                $isNewPkg
                            );

                            if ($isNewPkg) {
                                // 每个包裹独立绑定其所属商品明细，彻底修复多包裹漏绑问题
                                if (!empty($pkgPlan['items'])) {
                                    $this->bindPackageItemsStrict(
                                        $orderId,
                                        $storeId,
                                        $warehouseId,
                                        $batchId,
                                        $pkgId,
                                        $orderItems,
                                        $pkgPlan['items'],
                                        $soId,
                                        $erpOutId,
                                        $now
                                    );
                                }

                                $desc = $requiresTracking
                                    ? sprintf('仓库已出库发货，承运商：%s，单号：%s', $pkgLogistics['logistics_company'], $tNo)
                                    : ($fulfillmentType === JushuitanOutboundMapper::FULFILLMENT_SELF_PICKUP
                                        ? '订单已备货完成，等待门店自提'
                                        : '订单已按无需物流方式完成履约出库');

                                $this->insertTraceIdempotent(
                                    $pkgId,
                                    $orderId,
                                    $storeId,
                                    $pkgLogistics['logistics_code'],
                                    $tNo,
                                    $shippedAt,
                                    'SHIPPED',
                                    $desc,
                                    sha1($pkgId . '|SHIPPED|' . $tNo . '|' . $shippedAt)
                                );
                            } else {
                                if (!empty($pkgPlan['items'])) {
                                    $this->verifyExistingPackageItemsConsistent($orderId, $pkgId, $orderItems, $pkgPlan['items'], $soId, $erpOutId, $now);
                                }
                                $idempotentHitCount++;
                            }
                        }

                        $packageIds[] = $pkgId;
                    }
                }

                // 10. 汇总本批次包裹数与总发货数量
                $batchPkgCount = (int) Db::name('order_packages')->where('shipment_batch_id', $batchId)->count();
                $batchTotalQty = (int) Db::name('order_package_items')->where('shipment_batch_id', $batchId)->sum('qty');
                Db::name('order_shipment_batches')->where('id', $batchId)->update([
                    'package_count' => $batchPkgCount,
                    'total_qty'     => $batchTotalQty,
                    'batch_status'  => 'SHIPPED',
                    'ship_status'   => 'SHIPPED',
                    'verify_status' => 'VERIFIED',
                    'updated_at'    => $now,
                ]);

                // 11. 严格依据全订单明细累计 shipped_qty 判定是否全部发货（绝不轻信报文标志）
                $isAllShipped = false;
                if (!empty($orderItems)) {
                    $allItemsSatisfied = true;
                    foreach ($orderItems as $oi) {
                        $allowable = max(0, (int) $oi['qty'] - (int) ($oi['refunded_qty'] ?? 0));
                        if ((int) ($oi['shipped_qty'] ?? 0) < $allowable) {
                            $allItemsSatisfied = false;
                            break;
                        }
                    }
                    $isAllShipped = $allItemsSatisfied;
                } elseif (!$requiresTracking) {
                    // 无明细的纯虚拟/自提履约单（测试或无商品行场景）仅允许非物流履约按标志推进
                    $isAllShipped = (bool) ($shipment['is_all_shipped'] ?? true);
                }

                $nextStatus = $this->mapper->resolveNextOrderStatus($curStatus, $isAllShipped);
                $orderUpdate = ['updated_at' => $now];
                if (array_key_exists('outbound_verify_status', $order)) {
                    $orderUpdate['outbound_verify_status'] = 'VERIFIED';
                }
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
                        'remark'        => sprintf('聚水潭出库单(%s)同步发货，履约方式:%s，包裹数:%d', $erpOutId, $fulfillmentType, count($packageIds)),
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
                    'idempotent'             => $idempotentHitCount > 0 && $idempotentHitCount === count($normalizedPackages) && $updatedTrackingCount === 0,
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

    private function hasAnyShipmentItems(array $shipment): bool
    {
        if (!empty($shipment['items']) && is_array($shipment['items'])) {
            return true;
        }
        if (!empty($shipment['packages']) && is_array($shipment['packages'])) {
            foreach ($shipment['packages'] as $pkg) {
                if (is_array($pkg) && !empty($pkg['items']) && is_array($pkg['items'])) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * 尝试通过聚水潭销售出库查询接口补齐缺失商品明细
     *
     * @return array<int, array<string, mixed>>
     */
    private function tryBackfillItemsFromErp(string $soId, string $erpOutId): array
    {
        try {
            $resp = $this->client->post(
                self::PATH_OUTBOUND_SIMPLE_QUERY,
                [
                    'so_ids'     => [$soId],
                    'page_index' => 1,
                    'page_size'  => 10,
                ],
                'OUTBOUND',
                'BACKFILL_' . $soId
            );
            if (!$resp->isSuccess() || !is_array($resp->data)) {
                return [];
            }
            $datas = is_array($resp->data['datas'] ?? null) ? $resp->data['datas'] : [];
            foreach ($datas as $row) {
                if (!is_array($row)) {
                    continue;
                }
                if ((string) ($row['io_id'] ?? '') === $erpOutId && !empty($row['items']) && is_array($row['items'])) {
                    $normalized = $this->mapper->mapToNormalizedShipment($row, 'out.simple.query');
                    return (array) ($normalized['items'] ?? []);
                }
            }
        } catch (Throwable) {
            // 补齐失败不抛错，由主流程进入 PENDING_VERIFY
        }
        return [];
    }

    /**
     * 组装每个包裹的标准化落库计划（保证多包裹时每个包裹都携带各自明细）
     *
     * @return array<int, array{erp_package_id:string, tracking_no:string, logistics:array{logistics_code:string, logistics_company:string}, items:array}>
     */
    private function hasPackageMissingStableId(array $shipment): bool
    {
        if (!empty($shipment['has_missing_stable_package_id'])) {
            return true;
        }
        $rawPackages = is_array($shipment['packages'] ?? null) ? $shipment['packages'] : [];
        if (empty($rawPackages)) {
            return false;
        }
        foreach ($rawPackages as $rp) {
            if (!is_array($rp)) {
                continue;
            }
            $erpPkgId = trim((string) ($rp['erp_package_id'] ?? $rp['package_id'] ?? $rp['sub_io_id'] ?? $rp['pack_id'] ?? ''));
            if ($erpPkgId === '') {
                return true;
            }
        }
        return false;
    }

    private function buildPackagePlan(
        array $shipment,
        string $erpOutId,
        string $fulfillmentType,
        bool $requiresTracking,
        array $defaultLogistics
    ): array {
        $plans = [];
        $rawPackages = is_array($shipment['packages'] ?? null) ? $shipment['packages'] : [];

        if (!empty($rawPackages)) {
            foreach ($rawPackages as $rp) {
                if (!is_array($rp)) {
                    continue;
                }
                $erpPkgId = trim((string) ($rp['erp_package_id'] ?? $rp['package_id'] ?? $rp['sub_io_id'] ?? $rp['pack_id'] ?? ''));
                $tNo = trim((string) ($rp['tracking_no'] ?? $rp['l_id'] ?? ''));
                if ($requiresTracking && $tNo === '') {
                    continue;
                }
                if (!$requiresTracking && $tNo === '') {
                    $tNo = ($fulfillmentType === JushuitanOutboundMapper::FULFILLMENT_SELF_PICKUP ? 'PICKUP_' : 'NOLOG_') . $erpOutId . '_' . $erpPkgId;
                }
                $pkgLog = (!empty($rp['erp_lc_id']) || !empty($rp['logistics_company']))
                    ? $this->resolveLogisticsMapping((string) ($rp['erp_lc_id'] ?? ''), (string) ($rp['logistics_company'] ?? ''))
                    : $defaultLogistics;

                $plans[] = [
                    'erp_package_id' => $erpPkgId,
                    'tracking_no'    => $tNo,
                    'logistics'      => $pkgLog,
                    'items'          => is_array($rp['items'] ?? null) ? $rp['items'] : [],
                ];
            }
            return $plans;
        }

        // 兼容仅有 tracking_nos + 顶层 items[] 的单/多单号报文：严禁使用数组下标生成 erp_package_id，
        // erp_package_id 留空（入库为 NULL），严格依赖 (shipment_batch_id, tracking_no) 唯一约束幂等去重
        $trackingNos = array_values(array_unique(array_filter(array_map('trim', (array) ($shipment['tracking_nos'] ?? [])))));
        if (!$requiresTracking && empty($trackingNos)) {
            $trackingNos = [($fulfillmentType === JushuitanOutboundMapper::FULFILLMENT_SELF_PICKUP ? 'PICKUP_' : 'NOLOG_') . $erpOutId];
        }
        $topItems = is_array($shipment['items'] ?? null) ? $shipment['items'] : [];
        foreach ($trackingNos as $idx => $tNo) {
            $plans[] = [
                'erp_package_id' => '',
                'tracking_no'    => $tNo,
                'logistics'      => $defaultLogistics,
                'items'          => ($idx === 0) ? $topItems : [],
            ];
        }
        return $plans;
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
        string $verifyStatus,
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
                'verify_status'     => $verifyStatus,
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
        string $erpPackageId,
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
                'erp_package_id'    => $erpPackageId !== '' ? $erpPackageId : null,
                'warehouse_id'      => $warehouseId,
                'package_no'        => sprintf('PKG_%d_%s', $batchId, substr(sha1($erpPackageId !== '' ? ('ERP:' . $erpPackageId) : ('TRK:' . $trackingNo)), 0, 12)),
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
                $existing = null;
                if ($erpPackageId !== '') {
                    $existing = Db::name('order_packages')
                        ->where('shipment_batch_id', $batchId)
                        ->where('erp_package_id', $erpPackageId)
                        ->find();
                }
                if (!$existing) {
                    $existing = Db::name('order_packages')
                        ->where('shipment_batch_id', $batchId)
                        ->where('tracking_no', $trackingNo)
                        ->find();
                }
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
     * 解析单条 ERP 出库明细对应的本地 order_items 索引
     */
    private function matchOrderItemIndex(array $orderItems, array $it): ?int
    {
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

        $outerOiId = trim((string) ($it['outer_oi_id'] ?? ''));
        $erpSkuId = trim((string) ($it['erp_sku_id'] ?? ''));
        $shopSkuId = trim((string) ($it['shop_sku_id'] ?? ''));

        if ($outerOiId !== '' && isset($byOuterOiId[$outerOiId])) {
            return $byOuterOiId[$outerOiId];
        }
        if ($erpSkuId !== '' && isset($byErpSku[$erpSkuId]) && count($byErpSku[$erpSkuId]) === 1) {
            return $byErpSku[$erpSkuId][0];
        }
        if ($shopSkuId !== '' && isset($bySkuCode[$shopSkuId]) && count($bySkuCode[$shopSkuId]) === 1) {
            return $bySkuCode[$shopSkuId][0];
        }
        return null;
    }

    /**
     * 重复回调时核对已有包裹明细：数量一致则幂等通过，数量不一致则告警并抛错（严禁静默忽略）
     */
    private function verifyExistingPackageItemsConsistent(
        int $orderId,
        int $packageId,
        array $orderItems,
        array $incomingItems,
        string $soId,
        string $erpOutId,
        string $now
    ): void {
        $existingRows = Db::name('order_package_items')
            ->where('package_id', $packageId)
            ->select()
            ->toArray();

        $existingByOiId = [];
        foreach ($existingRows as $row) {
            $existingByOiId[(int) $row['order_item_id']] = [
                'qty'             => (int) $row['qty'],
                'sku_id'          => (int) ($row['sku_id'] ?? 0),
                'erp_out_item_id' => trim((string) ($row['erp_out_item_id'] ?? '')),
            ];
        }

        $incomingByOiId = [];
        foreach ($incomingItems as $it) {
            $matchedIdx = $this->matchOrderItemIndex($orderItems, $it);
            if ($matchedIdx === null) {
                $this->recordOutboundAlert(
                    'OUTBOUND_PACKAGE_ITEMS_CONFLICT',
                    $soId,
                    "重复回调核对失败：包裹#{$packageId}包含未匹配订单明细",
                    ['erp_out_id' => $erpOutId, 'existing' => $existingByOiId, 'incoming' => $it],
                    $now
                );
                throw new RuntimeException("重复回调核对失败：未匹配本地订单明细(so_id={$soId}, package_id={$packageId})");
            }
            $oi = $orderItems[$matchedIdx];
            $oiId = (int) $oi['id'];
            $inQty = (int) ($it['shipped_qty'] ?? 0);
            $inErpSku = trim((string) ($it['erp_sku_id'] ?? ''));
            $inOutItemId = trim((string) ($it['erp_out_item_id'] ?? ''));

            if ($inErpSku !== '' && !empty($oi['erp_sku_id']) && (string) $oi['erp_sku_id'] !== $inErpSku) {
                $this->recordOutboundAlert(
                    'OUTBOUND_PACKAGE_ITEMS_CONFLICT',
                    $soId,
                    "重复出库回调包裹#{$packageId}SKU冲突(order_item_id={$oiId})",
                    ['erp_out_id' => $erpOutId, 'expected_erp_sku' => $oi['erp_sku_id'], 'incoming_erp_sku' => $inErpSku],
                    $now
                );
                throw new RuntimeException("重复出库回调包裹SKU冲突(so_id={$soId}, package_id={$packageId}, order_item_id={$oiId})");
            }

            $incomingByOiId[$oiId] = ($incomingByOiId[$oiId] ?? 0) + $inQty;

            if (
                isset($existingByOiId[$oiId])
                && $existingByOiId[$oiId]['erp_out_item_id'] !== ''
                && $inOutItemId !== ''
                && $existingByOiId[$oiId]['erp_out_item_id'] !== $inOutItemId
            ) {
                $this->recordOutboundAlert(
                    'OUTBOUND_PACKAGE_ITEMS_CONFLICT',
                    $soId,
                    "重复出库回调包裹#{$packageId}出库明细ID冲突(order_item_id={$oiId})",
                    ['erp_out_id' => $erpOutId, 'existing_out_item_id' => $existingByOiId[$oiId]['erp_out_item_id'], 'incoming_out_item_id' => $inOutItemId],
                    $now
                );
                throw new RuntimeException("重复出库回调包裹出库明细ID冲突(so_id={$soId}, package_id={$packageId}, order_item_id={$oiId})");
            }
        }

        // 双向核对：条目数、商品归属与发货数量必须完全一致（禁止多一条或少一条时静默跳过）
        if (count($incomingByOiId) !== count($existingByOiId)) {
            $this->recordOutboundAlert(
                'OUTBOUND_PACKAGE_ITEMS_CONFLICT',
                $soId,
                "重复出库回调包裹#{$packageId}商品明细条目数不一致",
                ['erp_out_id' => $erpOutId, 'existing' => $existingByOiId, 'incoming' => $incomingByOiId],
                $now
            );
            throw new RuntimeException(sprintf(
                '重复出库回调包裹明细条目数不一致(so_id=%s, package_id=%d, existing_count=%d, incoming_count=%d)',
                $soId,
                $packageId,
                count($existingByOiId),
                count($incomingByOiId)
            ));
        }

        foreach ($incomingByOiId as $oiId => $inQty) {
            if (!isset($existingByOiId[$oiId]) || $existingByOiId[$oiId]['qty'] !== $inQty) {
                $this->recordOutboundAlert(
                    'OUTBOUND_PACKAGE_ITEMS_CONFLICT',
                    $soId,
                    "重复出库回调包裹#{$packageId}明细数量冲突(order_item_id={$oiId})",
                    ['erp_out_id' => $erpOutId, 'existing' => $existingByOiId, 'incoming' => $incomingByOiId],
                    $now
                );
                throw new RuntimeException(sprintf(
                    '重复出库回调包裹明细数量冲突(so_id=%s, package_id=%d, order_item_id=%d, existing=%d, incoming=%d)',
                    $soId,
                    $packageId,
                    $oiId,
                    $existingByOiId[$oiId]['qty'] ?? -1,
                    $inQty
                ));
            }
        }
    }

    /**
     * 严格绑定单个包裹内的商品明细并更新 order_items.shipped_qty
     *
     * @param array<int, array<string, mixed>> $orderItems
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

            $matchedIdx = $this->matchOrderItemIndex($orderItems, $it);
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
                    (string) ($it['outer_oi_id'] ?? ''),
                    (string) ($it['erp_sku_id'] ?? '')
                ));
            }

            $oi = &$orderItems[$matchedIdx];
            $oiId = (int) $oi['id'];
            $localSkuId = (int) ($oi['sku_id'] ?? 0);
            $erpSkuId = trim((string) ($it['erp_sku_id'] ?? ''));

            if ($localSkuId <= 0 || (int) $oi['order_id'] !== $orderId) {
                throw new RuntimeException("订单明细归属或 SKU 校验失败(order_item_id={$oiId})");
            }
            if ($erpSkuId !== '' && !empty($oi['erp_sku_id']) && (string) $oi['erp_sku_id'] !== $erpSkuId) {
                throw new RuntimeException("出库明细 ERP SKU({$erpSkuId}) 与本地订单明细({$oi['erp_sku_id']})不一致");
            }

            $erpOutItemId = trim((string) ($it['erp_out_item_id'] ?? ''));
            if ($erpOutItemId !== '') {
                $dupOutItem = Db::name('order_package_items')
                    ->where('shipment_batch_id', $batchId)
                    ->where('erp_out_item_id', $erpOutItemId)
                    ->find();
                if ($dupOutItem) {
                    if ((int) $dupOutItem['package_id'] !== $packageId || (int) $dupOutItem['order_item_id'] !== $oiId || (int) $dupOutItem['qty'] !== $shipQty) {
                        $this->recordOutboundAlert(
                            'OUTBOUND_PACKAGE_ITEMS_CONFLICT',
                            $soId,
                            "出库明细ID({$erpOutItemId})跨包裹重复或数量冲突",
                            ['erp_out_id' => $erpOutId, 'existing' => $dupOutItem, 'incoming' => $it],
                            $now
                        );
                        throw new RuntimeException("出库明细ID({$erpOutItemId})归属或数量冲突(so_id={$soId})");
                    }
                    continue;
                }
            }

            $existsPkgItem = Db::name('order_package_items')
                ->where('package_id', $packageId)
                ->where('order_item_id', $oiId)
                ->find();
            if ($existsPkgItem) {
                if ((int) $existsPkgItem['qty'] !== $shipQty) {
                    throw new RuntimeException("包裹明细已存在且数量不一致(package_id={$packageId}, order_item_id={$oiId})");
                }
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
                    'erp_out_item_id'   => trim((string) ($it['erp_out_item_id'] ?? '')) ?: null,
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
                    $dupRow = Db::name('order_package_items')
                        ->where('package_id', $packageId)
                        ->where('order_item_id', $oiId)
                        ->find();
                    if ($dupRow && (int) $dupRow['qty'] !== $shipQty) {
                        throw new RuntimeException("并发包裹明细冲突(package_id={$packageId}, order_item_id={$oiId})");
                    }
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
