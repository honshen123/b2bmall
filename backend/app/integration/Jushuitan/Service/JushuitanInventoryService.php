<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Service;

use app\integration\Jushuitan\Client\JushuitanOpenApiClient;
use app\integration\Jushuitan\Mapper\JushuitanInventoryMapper;
use app\integration\Jushuitan\Mapper\JushuitanProductMapper;
use app\integration\Jushuitan\Repository\JushuitanIntegrationRepository;
use RuntimeException;
use think\facade\Cache;
use think\facade\Db;
use Throwable;

/**
 * 聚水潭新版 OpenAPI 库存同步与商品 SKU 映射服务 (/open/inventory/query & /open/sku/query)
 * 严格实现：
 * 1. 商品 SKU 映射核验与同步；
 * 2. 分仓库存查询（按 erp_warehouse_mappings.erp_wms_co_id 隔离）；
 * 3. 增量同步（7天窗口切片 + modified_begin/modified_end）与定时全量对账；
 * 4. 全字段库存快照落库 (erp_inventory_snapshots) 与差异留痕 (stock_logs)；
 * 5. 强防归零护栏：接口失败、HTTP异常、code!=0 或返回结构异常时立即中止，严禁将商城库存误覆盖为 0。
 */
final class JushuitanInventoryService
{
    public const PATH_INVENTORY_QUERY = '/open/inventory/query';
    public const PATH_SKU_QUERY       = '/open/sku/query';
    public const DEFAULT_PAGE_SIZE    = 30;

    public function __construct(
        private readonly JushuitanOpenApiClient $client = new JushuitanOpenApiClient(),
        private readonly JushuitanInventoryMapper $inventoryMapper = new JushuitanInventoryMapper(),
        private readonly JushuitanProductMapper $productMapper = new JushuitanProductMapper(),
        private readonly JushuitanIntegrationRepository $integrationRepo = new JushuitanIntegrationRepository()
    ) {
    }

    /**
     * 查询聚水潭商品资料并校验/辅助建立 erp_sku_mappings
     */
    public function queryErpSkus(array $erpSkuIds, ?string $env = null): array
    {
        $erpSkuIds = array_values(array_unique(array_filter(array_map('trim', $erpSkuIds))));
        if (empty($erpSkuIds)) {
            return [];
        }

        $resp = $this->client->post(
            self::PATH_SKU_QUERY,
            [
                'sku_ids'    => implode(',', array_slice($erpSkuIds, 0, 50)),
                'page_index' => 1,
                'page_size'  => 50,
            ],
            'ITEM',
            'SKU_QUERY',
            $env
        );

        if (!$resp->isSuccess()) {
            throw new RuntimeException("聚水潭商品资料查询失败(code={$resp->bizCode}): {$resp->bizMessage}");
        }

        return $this->productMapper->parseSkuQueryResponse($resp->data);
    }

    /**
     * 分仓增量库存同步（按时间窗口分页拉取，仅更新 ERP 实际返回且已映射的 SKU）
     */
    public function syncIncrementalByWarehouse(
        int $warehouseId,
        string $modifiedBegin,
        string $modifiedEnd,
        ?string $env = null
    ): array {
        $integration = $this->integrationRepo->getIntegration($env);
        $envNorm = (string) $integration['env'];
        $whMap = $this->getWarehouseMapping((int) $integration['id'], $warehouseId);
        $batchNo = sprintf('INC_%s_W%d', date('YmdHis'), $warehouseId);

        $windows = $this->inventoryMapper->splitTimeWindow($modifiedBegin, $modifiedEnd, 7);
        $stats = ['batch_no' => $batchNo, 'warehouse_id' => $warehouseId, 'fetched' => 0, 'updated' => 0, 'diff_count' => 0];

        foreach ($windows as $win) {
            $pageIndex = 1;
            do {
                $biz = [
                    'page_index'     => $pageIndex,
                    'page_size'      => self::DEFAULT_PAGE_SIZE,
                    'modified_begin' => $win['begin'],
                    'modified_end'   => $win['end'],
                    'has_lock_qty'   => true,
                ];
                if ($whMap['erp_wms_co_id'] > 0) {
                    $biz['wms_co_id'] = (int) $whMap['erp_wms_co_id'];
                }

                $extracted = $this->fetchInventoryPageSafely($biz, $batchNo, $warehouseId, $envNorm);
                $stats['fetched'] += count($extracted['items']);

                $apply = $this->applyInventoryRows(
                    $extracted['items'],
                    $warehouseId,
                    (int) $whMap['erp_wms_co_id'],
                    (array) $integration['inventory_rule'],
                    $batchNo,
                    'INCREMENTAL'
                );
                $stats['updated'] += $apply['updated'];
                $stats['diff_count'] += $apply['diff_count'];

                $pageIndex++;
            } while ($extracted['has_next'] && $pageIndex <= 500);
        }

        Cache::store('redis')->set("jst:openapi:{$envNorm}:inv_last_sync:wh:{$warehouseId}", $modifiedEnd, 86400 * 7);
        return $stats;
    }

    /**
     * 分仓定时全量库存对账（按已生效 erp_sku_mappings 每批 30 个 SKU 精确查询）
     * 防归零保障：任何一批查询失败直接中止，不覆盖未成功查回的 SKU 库存
     */
    public function reconcileFullByWarehouse(int $warehouseId, ?string $env = null): array
    {
        $integration = $this->integrationRepo->getIntegration($env);
        $envNorm = (string) $integration['env'];
        $whMap = $this->getWarehouseMapping((int) $integration['id'], $warehouseId);
        $batchNo = sprintf('FULL_%s_W%d', date('YmdHis'), $warehouseId);

        $mappings = Db::name('erp_sku_mappings')
            ->where('erp_platform', 'JUSHUITAN')
            ->where('sync_status', 1)
            ->select()
            ->toArray();

        $erpSkuIds = array_values(array_unique(array_filter(array_column($mappings, 'erp_sku_id'))));
        $stats = ['batch_no' => $batchNo, 'warehouse_id' => $warehouseId, 'total_skus' => count($erpSkuIds), 'updated' => 0, 'diff_count' => 0];

        foreach (array_chunk($erpSkuIds, self::DEFAULT_PAGE_SIZE) as $skuChunk) {
            $biz = [
                'sku_ids'      => implode(',', $skuChunk),
                'page_index'   => 1,
                'page_size'    => self::DEFAULT_PAGE_SIZE,
                'has_lock_qty' => true,
            ];
            if ($whMap['erp_wms_co_id'] > 0) {
                $biz['wms_co_id'] = (int) $whMap['erp_wms_co_id'];
            }

            $extracted = $this->fetchInventoryPageSafely($biz, $batchNo, $warehouseId, $envNorm);

            // 防归零核心护栏：指定 sku_ids 查询若异常返回空列表，绝不视为“全员库存为0”，立即中断并告警
            if (empty($extracted['items'])) {
                $this->raiseInventoryAlert(
                    $batchNo,
                    "分仓#{$warehouseId} 全量库存对账返回空列表，已触发防归零保护",
                    '指定 SKU 批次查询返回空 inventorys，系统已拒绝覆盖商城库存，请核查分仓编码 wms_co_id 与 SKU 映射。'
                );
                continue;
            }

            $apply = $this->applyInventoryRows(
                $extracted['items'],
                $warehouseId,
                (int) $whMap['erp_wms_co_id'],
                (array) $integration['inventory_rule'],
                $batchNo,
                'FULL_RECONCILE'
            );
            $stats['updated'] += $apply['updated'];
            $stats['diff_count'] += $apply['diff_count'];
        }

        return $stats;
    }

    /**
     * 安全拉取单页库存：接口失败或结构异常时立即抛错中止，严禁向下游传递“伪零库存”
     */
    private function fetchInventoryPageSafely(array $biz, string $batchNo, int $warehouseId, string $env): array
    {
        try {
            $resp = $this->client->post(self::PATH_INVENTORY_QUERY, $biz, 'INVENTORY', $batchNo, $env);
            if (!$resp->isSuccess()) {
                throw new RuntimeException("code={$resp->bizCode}, msg={$resp->bizMessage}");
            }

            $extracted = $this->inventoryMapper->extractInventoryList($resp->data);
            if (!$extracted['valid']) {
                throw new RuntimeException('聚水潭库存响应缺少合法的 inventorys 数组结构');
            }
            return $extracted;
        } catch (Throwable $e) {
            $this->raiseInventoryAlert(
                $batchNo,
                "分仓#{$warehouseId} 聚水潭库存查询失败（已保护商城库存不被清零）",
                "批次 {$batchNo} 查询异常：{$e->getMessage()}。本批次未对商城库存执行任何覆盖操作。"
            );
            throw $e;
        }
    }

    private function applyInventoryRows(
        array $erpRows,
        int $warehouseId,
        int $wmsCoId,
        array $rule,
        string $batchNo,
        string $syncMode
    ): array {
        if (empty($erpRows)) {
            return ['updated' => 0, 'diff_count' => 0];
        }

        $erpSkuIds = array_values(array_unique(array_filter(array_map(
            static fn (array $r): string => trim((string) ($r['sku_id'] ?? '')),
            $erpRows
        ))));

        $mapRows = Db::name('erp_sku_mappings')
            ->where('erp_platform', 'JUSHUITAN')
            ->where('sync_status', 1)
            ->whereIn('erp_sku_id', $erpSkuIds)
            ->select()
            ->toArray();

        $erpToLocal = [];
        foreach ($mapRows as $m) {
            $erpToLocal[(string) $m['erp_sku_id']] = (int) $m['sku_id'];
        }

        $updated = 0;
        $diffCount = 0;
        $now = date('Y-m-d H:i:s');

        foreach ($erpRows as $rawRow) {
            if (!is_array($rawRow)) {
                continue;
            }
            $mapped = $this->inventoryMapper->mapInventoryRow($rawRow, $rule);
            $localSkuId = $erpToLocal[$mapped['erp_sku_id']] ?? 0;
            if ($localSkuId <= 0) {
                continue;
            }

            $this->runInventoryTxWithConcurrencyRetry(function () use ($warehouseId, $wmsCoId, $localSkuId, $mapped, $batchNo, $syncMode, $now, &$updated, &$diffCount) {
                $stock = Db::name('sku_stocks')
                    ->where('warehouse_id', $warehouseId)
                    ->where('sku_id', $localSkuId)
                    ->lock(true)
                    ->find();

                // V14.7 严格库存快照版本保护（基于官方 /open/inventory/query 的 ts 与 modified 字段）：
                // 1. 合法化 erp_modified（格式非法视作无版本）；
                // 2. 已有版本记录拒绝被无版本快照或不可比较版本盲目覆盖；
                // 3. 旧版本拒绝覆盖，相同版本按幂等跳过不重复改写库存。
                $incomingTs = (int) ($mapped['erp_ts'] ?? 0);
                $rawMod = trim((string) ($mapped['erp_modified'] ?? ''));
                $incomingModTs = ($rawMod !== '' && strtotime($rawMod) !== false) ? strtotime($rawMod) : 0;
                $validIncomingMod = $incomingModTs > 0 ? date('Y-m-d H:i:s', $incomingModTs) : null;
                $hasIncomingVersion = ($incomingTs > 0 || $incomingModTs > 0);

                if ($stock) {
                    $lastTs = (int) ($stock['erp_last_ts'] ?? 0);
                    $lastModRaw = trim((string) ($stock['erp_last_modified'] ?? ''));
                    $lastModTs = ($lastModRaw !== '' && strtotime($lastModRaw) !== false) ? strtotime($lastModRaw) : 0;
                    $hasExistingVersion = ($lastTs > 0 || $lastModTs > 0);

                    if ($hasExistingVersion && !$hasIncomingVersion) {
                        return; // 缺少版本信息严禁盲目覆盖已有新快照
                    }
                    if ($lastTs > 0 && $incomingTs === 0 && $lastModTs === 0) {
                        return; // 已有 ts 版本但新快照缺失 ts 且无基准 modified 可比，拒绝覆盖
                    }
                    if ($incomingTs > 0 && $lastTs > 0) {
                        if ($incomingTs <= $lastTs) {
                            return; // 旧快照拒绝，相同时间戳幂等跳过
                        }
                    } elseif ($incomingModTs > 0 && $lastModTs > 0 && $incomingModTs <= $lastModTs) {
                        return;
                    }
                }

                $beforeAvail = (int) ($stock['available_qty'] ?? 0);
                $localReserved = (int) ($stock['reserved_qty'] ?? 0);
                $localConfirmed = (int) ($stock['confirmed_qty'] ?? 0);
                // 防止重复扣减 ERP 已锁定库存：已成功推送至聚水潭(orders.erp_order_id非空)的已确认占用已计入 ERP order_lock，不得再次扣减
                $pushedConfirmed = $this->getPushedConfirmedQty($warehouseId, $localSkuId);
                $unpushedConfirmed = max(0, $localConfirmed - $pushedConfirmed);
                $finalAvail = $this->inventoryMapper->calculateMallFinalAvailable($mapped['calc_allocatable_qty'], $localReserved + $unpushedConfirmed);
                $diff = $finalAvail - $beforeAvail;

                // 1. 写入全字段库存快照表 erp_inventory_snapshots
                Db::name('erp_inventory_snapshots')->insert([
                    'sync_batch_no'        => $batchNo,
                    'sync_mode'            => $syncMode,
                    'warehouse_id'         => $warehouseId,
                    'erp_wms_co_id'        => $wmsCoId,
                    'sku_id'               => $localSkuId,
                    'erp_sku_id'           => $mapped['erp_sku_id'],
                    'erp_i_id'             => $mapped['erp_i_id'],
                    'erp_qty'              => $mapped['erp_qty'],
                    'erp_order_lock'       => $mapped['erp_order_lock'],
                    'erp_pick_lock'        => $mapped['erp_pick_lock'],
                    'erp_virtual_qty'      => $mapped['erp_virtual_qty'],
                    'erp_purchase_qty'     => $mapped['erp_purchase_qty'],
                    'erp_return_qty'       => $mapped['erp_return_qty'],
                    'erp_in_qty'           => $mapped['erp_in_qty'],
                    'erp_defective_qty'    => $mapped['erp_defective_qty'],
                    'erp_lock_qty'         => $mapped['erp_lock_qty'],
                    'calc_allocatable_qty' => $mapped['calc_allocatable_qty'],
                    'mall_stock_before'    => $beforeAvail,
                    'mall_stock_after'     => $finalAvail,
                    'diff_qty'             => $diff,
                    'erp_modified'         => $mapped['erp_modified'],
                    'erp_ts'               => $mapped['erp_ts'],
                    'created_at'           => $now,
                ]);

                // 2. 更新 sku_stocks 分仓主表并严格保留本地预占与已付确认占用
                if ($stock) {
                    $updateRow = [
                        'erp_stock_qty' => $mapped['calc_allocatable_qty'],
                        'available_qty' => $finalAvail,
                        'erp_synced_at' => $now,
                        'version'       => (int) ($stock['version'] ?? 1) + 1,
                        'updated_at'    => $now,
                    ];
                    if (array_key_exists('erp_last_ts', $stock) && $incomingTs > 0) {
                        $updateRow['erp_last_ts'] = $incomingTs;
                    }
                    if (array_key_exists('erp_last_modified', $stock) && $validIncomingMod !== null) {
                        $updateRow['erp_last_modified'] = $validIncomingMod;
                    }
                    Db::name('sku_stocks')->where('id', $stock['id'])->update($updateRow);
                } else {
                    // 首次插入同步完整写入 erp_last_ts 与 erp_last_modified
                    Db::name('sku_stocks')->insert([
                        'warehouse_id'      => $warehouseId,
                        'sku_id'            => $localSkuId,
                        'erp_stock_qty'     => $mapped['calc_allocatable_qty'],
                        'reserved_qty'      => 0,
                        'confirmed_qty'     => 0,
                        'available_qty'     => $finalAvail,
                        'allow_oversell'    => 0,
                        'erp_synced_at'     => $now,
                        'erp_last_ts'       => $incomingTs,
                        'erp_last_modified' => $validIncomingMod,
                        'version'           => 1,
                        'created_at'        => $now,
                        'updated_at'        => $now,
                    ]);
                }

                // 3. 存在库存差异时按真实 stock_logs 字段写入独立库存变动流水
                if ($diff !== 0) {
                    $diffCount++;
                    Db::name('stock_logs')->insert([
                        'warehouse_id'         => $warehouseId,
                        'sku_id'               => $localSkuId,
                        'biz_type'             => 'ERP_SYNC_PUSH',
                        'biz_no'               => $batchNo,
                        'change_qty'           => $diff,
                        'before_available_qty' => $beforeAvail,
                        'after_available_qty'  => $finalAvail,
                        'before_reserved_qty'  => $localReserved,
                        'after_reserved_qty'   => $localReserved,
                        'before_confirmed_qty' => $localConfirmed,
                        'after_confirmed_qty'  => $localConfirmed,
                        'operator_type'        => 'ERP',
                        'operator_id'          => 0,
                        'remark'               => sprintf('聚水潭库存校准(qty=%d,order_lock=%d,pick_lock=%d,lock=%d,calc=%d)', $mapped['erp_qty'], $mapped['erp_order_lock'], $mapped['erp_pick_lock'], $mapped['erp_lock_qty'], $mapped['calc_allocatable_qty']),
                        'created_at'           => $now,
                    ]);
                }

                $updated++;
            });
        }

        return ['updated' => $updated, 'diff_count' => $diffCount];
    }

    /**
     * 事务级并发重试：处理全量与增量并发首次插入同一 (sku_id, warehouse_id) 触发的 1062 唯一键竞争以及 1213/1205 锁竞争
     */
    private function runInventoryTxWithConcurrencyRetry(callable $fn, int $maxAttempts = 3): void
    {
        $attempt = 0;
        while (true) {
            try {
                Db::transaction($fn);
                return;
            } catch (Throwable $e) {
                $attempt++;
                $msg = $e->getMessage();
                $retryable = str_contains($msg, '1062')
                    || str_contains($msg, 'SQLSTATE[23000]')
                    || stripos($msg, 'Duplicate entry') !== false
                    || str_contains($msg, '1213')
                    || str_contains($msg, '1205')
                    || str_contains($msg, 'SQLSTATE[40001]')
                    || stripos($msg, 'Deadlock found') !== false;
                if ($attempt >= $maxAttempts || !$retryable) {
                    throw $e;
                }
                usleep($attempt * 30000);
            }
        }
    }

    /**
     * 查询当前分仓该 SKU 已成功推送至 ERP（erp_order_id 非空）且本地仍处于 CONFIRMED 的占用数，
     * 避免与聚水潭 /open/inventory/query 返回的 order_lock 发生重复扣减。
     */
    private function getPushedConfirmedQty(int $warehouseId, int $skuId): int
    {
        return (int) Db::name('stock_reservations')
            ->alias('sr')
            ->join('orders o', 'o.id = sr.order_id')
            ->where('sr.warehouse_id', $warehouseId)
            ->where('sr.sku_id', $skuId)
            ->where('sr.status', 'CONFIRMED')
            ->whereNotNull('o.erp_order_id')
            ->where('o.erp_order_id', '<>', '')
            ->sum('sr.qty');
    }

    private function getWarehouseMapping(int $integrationId, int $warehouseId): array
    {
        $row = Db::name('erp_warehouse_mappings')
            ->where('integration_id', $integrationId)
            ->where('warehouse_id', $warehouseId)
            ->where('status', 1)
            ->find();

        if (!$row || (int) ($row['erp_wms_co_id'] ?? 0) <= 0) {
            $this->raiseInventoryAlert(
                'WH_MAP_' . $warehouseId,
                "分仓#{$warehouseId} 缺失聚水潭仓库映射(erp_wms_co_id)",
                '拒绝执行未映射仓库的库存覆盖，请先在后台维护 erp_warehouse_mappings。'
            );
            throw new RuntimeException("分仓#{$warehouseId} 缺失聚水潭仓库映射(erp_wms_co_id)");
        }
        return $row;
    }

    private function raiseInventoryAlert(string $batchNo, string $title, string $detail): void
    {
        $now = date('Y-m-d H:i:s');
        Db::name('erp_alert_records')->insert([
            'alert_level' => 'CRITICAL',
            'alert_type'  => 'INVENTORY_SYNC_FAIL',
            'biz_no'      => $batchNo,
            'title'       => mb_substr($title, 0, 128),
            'detail'      => $detail,
            'status'      => 'OPEN',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
    }
}
