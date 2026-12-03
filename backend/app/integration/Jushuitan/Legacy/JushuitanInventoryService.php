<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Legacy;

use app\integration\Jushuitan\Mapper\JushuitanInventoryMapper;
use app\service\stock\StockService;
use app\service\system\SystemConfigService;
use think\facade\Db;

/**
 * 聚水潭多仓库存查询、推送消费与对账服务 (/open/inventory/query + docId=302)
 * 核心规范：
 * 1. 严禁直接将 qty 作为可售库存！
 * 2. 纯计算逻辑委托 JushuitanInventoryMapper（零 ThinkPHP/Cache/DB 依赖），动态配置通过可选依赖注入传入。
 * 3. 库存口径：
 *    ERP可配货数 = max(0, qty - order_lock - lock_qty - (deduct_pick_lock ? pick_lock : 0) + (include_virtual ? virtual_qty : 0))
 *    （默认不含 defective_qty 次品与虚拟库存）
 *    商城可售库存 = max(0, ERP可配货数 - 本地15分钟预占 reserved_qty - 本地已付锁定 confirmed_qty)
 */
final class JushuitanInventoryService
{
    private ?JushuitanClient $client;
    private ?StockService $stockService;
    private ?SystemConfigService $configService;
    private JushuitanInventoryMapper $mapper;

    public function __construct(
        ?JushuitanClient $client = null,
        ?StockService $stockService = null,
        ?SystemConfigService $configService = null,
        ?JushuitanInventoryMapper $mapper = null
    ) {
        $this->client = $client;
        $this->stockService = $stockService;
        $this->configService = $configService;
        $this->mapper = $mapper ?? new JushuitanInventoryMapper();
    }

    /**
     * 纯库存口径计算（显式传参时不触发任何 Cache/DB/Facade）
     */
    public function calculateOrderAllocatableQty(array $erpRow, ?bool $deductPickLock = null, ?bool $includeVirtual = null): int
    {
        $usePickLock = $deductPickLock ?? $this->getConfigService()->getBool('jst_inv_deduct_pick_lock', false);
        $useVirtual = $includeVirtual ?? $this->getConfigService()->getBool('jst_inv_include_virtual_qty', false);

        return $this->mapper->calculateAllocatableQty(
            (int) ($erpRow['qty'] ?? 0),
            (int) ($erpRow['order_lock'] ?? 0),
            (int) ($erpRow['pick_lock'] ?? 0),
            (int) ($erpRow['virtual_qty'] ?? 0),
            (int) ($erpRow['purchase_qty'] ?? 0),
            (int) ($erpRow['return_qty'] ?? 0),
            (int) ($erpRow['in_qty'] ?? 0),
            (int) ($erpRow['lock_qty'] ?? 0),
            [
                'deduct_pick_lock'    => $usePickLock,
                'include_virtual_qty' => $useVirtual,
            ]
        );
    }

    /**
     * 按修改时间窗口分页拉取库存并执行本地预占扣减与对账（窗口不得超过 7 天）
     */
    public function syncInventoryByWindow(int $warehouseId, string $modifiedBegin, string $modifiedEnd): array
    {
        $warehouse = Db::name('warehouses')->where('id', $warehouseId)->find();
        $wmsCoId = (int) ($warehouse['erp_wms_co_id'] ?? 0);
        $pageSize = $this->getConfigService()->getInt('jst_inv_page_size', 30);
        $batchNo = 'INV_' . date('YmdHis') . '_' . $warehouseId;

        $pageIndex = 1;
        $processed = 0;

        do {
            $biz = [
                'page_index'     => $pageIndex,
                'page_size'      => $pageSize,
                'modified_begin' => $modifiedBegin,
                'modified_end'   => $modifiedEnd,
                'has_lock_qty'   => true,
            ];
            if ($wmsCoId > 0) {
                $biz['wms_co_id'] = $wmsCoId;
            }

            $resp = $this->getClient()->post('/open/inventory/query', $biz, 'STOCK', "{$batchNo}_P{$pageIndex}");
            $inventoryList = (array) ($resp['data']['inventorys'] ?? $resp['data']['datas'] ?? []);

            foreach ($inventoryList as $row) {
                $erpSkuId = trim((string) ($row['sku_id'] ?? ''));
                if ($erpSkuId === '') {
                    continue;
                }
                $localSkuId = (int) Db::name('erp_sku_mappings')
                    ->where('erp_platform', 'JUSHUITAN')
                    ->where('sync_status', 1)
                    ->where('erp_sku_id', $erpSkuId)
                    ->value('sku_id', 0);

                if ($localSkuId <= 0) {
                    continue;
                }

                $allocatableQty = $this->calculateOrderAllocatableQty((array) $row);
                $this->getStockService()->applyErpStockSnapshot($warehouseId, $localSkuId, $erpSkuId, $allocatableQty, $batchNo);
                $processed++;
            }

            $hasNext = (bool) ($resp['data']['has_next'] ?? false);
            $pageIndex++;
        } while ($hasNext && $pageIndex <= 200);

        return ['batch_no' => $batchNo, 'warehouse_id' => $warehouseId, 'processed' => $processed];
    }

    /**
     * 消费聚水潭库存变动推送消息（严格按映射匹配仓库与 SKU，不默认回退仓 ID=1）
     */
    public function handleInventoryPush(array $payload): int
    {
        $datas = (array) ($payload['datas'] ?? []);
        $batchNo = 'PUSH_INV_' . date('YmdHis');
        $updated = 0;

        foreach ($datas as $row) {
            $erpSkuId = trim((string) ($row['sku_id'] ?? ''));
            if ($erpSkuId === '') {
                continue;
            }
            $localSkuId = (int) Db::name('erp_sku_mappings')
                ->where('erp_platform', 'JUSHUITAN')
                ->where('sync_status', 1)
                ->where('erp_sku_id', $erpSkuId)
                ->value('sku_id', 0);

            if ($localSkuId <= 0) {
                continue;
            }

            $wmsCoId = trim((string) ($row['wms_co_id'] ?? ''));
            if ($wmsCoId === '') {
                continue;
            }
            $warehouseId = (int) Db::name('erp_warehouse_mappings')
                ->where('erp_wms_co_id', (int) $wmsCoId)
                ->where('status', 1)
                ->value('warehouse_id', 0);
            if ($warehouseId <= 0) {
                $warehouseId = (int) Db::name('warehouses')->where('erp_wms_co_id', $wmsCoId)->value('id', 0);
            }
            if ($warehouseId <= 0) {
                continue;
            }

            $erpAvailable = $this->calculateOrderAllocatableQty((array) $row);
            $this->getStockService()->applyErpStockSnapshot($warehouseId, $localSkuId, $erpSkuId, $erpAvailable, $batchNo);
            $updated++;
        }

        return $updated;
    }

    private function getClient(): JushuitanClient
    {
        return $this->client ??= new JushuitanClient();
    }

    private function getStockService(): StockService
    {
        return $this->stockService ??= new StockService();
    }

    private function getConfigService(): SystemConfigService
    {
        return $this->configService ??= new SystemConfigService();
    }
}
