<?php

declare(strict_types=1);

namespace app\job;

use app\integration\Jushuitan\Legacy\JushuitanService;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 微信支付成功后异步推送订单到聚水潭奇门 ERP 的 Redis 队列消费者
 * 失败退避重试由 JushuitanService 精确控制（1m -> 5m -> 15m -> 30m -> 60m，超限转人工干预并告警）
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
            (new JushuitanService())->pushOrder($orderId, false);
        } catch (Throwable $e) {
            Log::channel('erp')->warning('PushOrderToErpQimenJobHandledError', [
                'order_id' => $orderId,
                'error'    => $e->getMessage(),
            ]);
        } finally {
            // 重试已由 JushuitanService 内部精准投递延时队列，当前消费任务直接 ACK 删除避免双重重试
            $job->delete();
        }
    }
}
