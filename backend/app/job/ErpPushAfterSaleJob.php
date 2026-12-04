<?php

declare(strict_types=1);

namespace app\job;

use app\integration\Jushuitan\Service\JushuitanAfterSaleService;

/**
 * 售后单异步推送至聚水潭新版 OpenAPI 队列任务（V14.7 统一入口，严禁调用 Legacy 服务）
 */
class ErpPushAfterSaleJob extends BaseQueueJob
{
    protected int $maxAttempts = 5;

    protected function execute(array $data): void
    {
        $afterSaleId = (int) ($data['after_sale_id'] ?? 0);
        if ($afterSaleId <= 0) {
            return;
        }
        $env = isset($data['env']) && is_string($data['env']) && trim($data['env']) !== '' ? trim($data['env']) : null;
        (new JushuitanAfterSaleService())->pushAfterSale($afterSaleId, $env);
    }
}
