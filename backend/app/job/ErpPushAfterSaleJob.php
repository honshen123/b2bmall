<?php

declare(strict_types=1);

namespace app\job;

use app\integration\Jushuitan\Legacy\JushuitanAfterSaleService;

class ErpPushAfterSaleJob extends BaseQueueJob
{
    protected int $maxAttempts = 3;

    protected function execute(array $data): void
    {
        $afterSaleId = (int) ($data['after_sale_id'] ?? 0);
        if ($afterSaleId <= 0) {
            return;
        }
        (new JushuitanAfterSaleService())->pushAfterSale($afterSaleId, 'AUTO', 0);
    }
}
