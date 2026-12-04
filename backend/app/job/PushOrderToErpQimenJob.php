<?php

declare(strict_types=1);

namespace app\job;

use app\integration\Jushuitan\Service\JushuitanOrderService;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * @deprecated V14.7 历史奇门队列兼容壳：禁止再调用 Legacy/奇门服务。
 * 若队列中仍有历史遗留消息，统一转交聚水潭新版 OpenAPI JushuitanOrderService 幂等处理，防止新旧 ERP 重复推单。
 */
final class PushOrderToErpQimenJob
{
    public function fire(Job $job, array $data): void
    {
        $orderId = (int) ($data['order_id'] ?? 0);
        if ($orderId <= 0) {
            $job->delete();
            return;
        }

        try {
            $env = isset($data['env']) && is_string($data['env']) && trim($data['env']) !== '' ? trim($data['env']) : null;
            (new JushuitanOrderService())->uploadOrderBatch([$orderId], $env, false);
        } catch (Throwable $e) {
            Log::channel('erp')->warning('PushOrderToErpQimenJobRedirectedToOpenApiError', [
                'order_id' => $orderId,
                'error'    => $e->getMessage(),
            ]);
        } finally {
            $job->delete();
        }
    }
}
