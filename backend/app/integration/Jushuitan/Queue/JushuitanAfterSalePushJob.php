<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Queue;

use app\integration\Jushuitan\Service\JushuitanAfterSaleService;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 聚水潭新版 OpenAPI 售后单异步推送队列消费者
 * 队列名：jst_openapi_aftersale_push
 */
final class JushuitanAfterSalePushJob
{
    public function fire(Job $job, array $data): void
    {
        $afterSaleId = (int) ($data['after_sale_id'] ?? 0);
        $env = isset($data['env']) ? (string) $data['env'] : null;

        if ($afterSaleId <= 0) {
            $job->delete();
            return;
        }

        try {
            (new JushuitanAfterSaleService())->pushAfterSale($afterSaleId, $env);
            $job->delete();
        } catch (Throwable $e) {
            Log::channel('erp')->error('JushuitanAfterSalePushJobFailed', [
                'after_sale_id' => $afterSaleId,
                'attempts'      => $job->attempts(),
                'error'         => $e->getMessage(),
            ]);
            if ($job->attempts() >= 3) {
                $job->delete();
            } else {
                $job->release(120 * $job->attempts());
            }
        }
    }
}
