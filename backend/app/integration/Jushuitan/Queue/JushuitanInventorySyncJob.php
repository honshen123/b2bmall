<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Queue;

use app\integration\Jushuitan\Service\JushuitanInventoryService;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 聚水潭新版 OpenAPI 库存增量同步与定时全量对账队列消费者
 * 队列名：jst_openapi_inventory_sync
 */
final class JushuitanInventorySyncJob
{
    public function fire(Job $job, array $data): void
    {
        $mode = strtoupper((string) ($data['mode'] ?? 'INCREMENTAL'));
        $warehouseId = (int) ($data['warehouse_id'] ?? 0);
        $env = isset($data['env']) ? (string) $data['env'] : null;

        if ($warehouseId <= 0) {
            $job->delete();
            return;
        }

        try {
            $service = new JushuitanInventoryService();
            if ($mode === 'FULL_RECONCILE') {
                $service->reconcileFullByWarehouse($warehouseId, $env);
            } else {
                $begin = (string) ($data['modified_begin'] ?? date('Y-m-d H:i:s', time() - 1800));
                $end = (string) ($data['modified_end'] ?? date('Y-m-d H:i:s'));
                $service->syncIncrementalByWarehouse($warehouseId, $begin, $end, $env);
            }
        } catch (Throwable $e) {
            Log::channel('erp')->error('JushuitanInventorySyncJobFailed', [
                'mode'         => $mode,
                'warehouse_id' => $warehouseId,
                'error'        => $e->getMessage(),
            ]);
        } finally {
            $job->delete();
        }
    }
}
