<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Queue;

use app\integration\Jushuitan\Service\JushuitanOrderService;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 聚水潭新版 OpenAPI 订单上传异步队列消费者
 * 队列名：jst_openapi_order_push，支持单单或批量（≤50单）消费
 */
final class JushuitanOrderPushJob
{
    public function fire(Job $job, array $data): void
    {
        $orderIds = (array) ($data['order_ids'] ?? []);
        if (empty($orderIds) && !empty($data['order_id'])) {
            $orderIds = [(int) $data['order_id']];
        }
        $env = isset($data['env']) ? (string) $data['env'] : null;

        if (empty($orderIds)) {
            $job->delete();
            return;
        }

        try {
            (new JushuitanOrderService())->uploadOrderBatch($orderIds, $env, false);
        } catch (Throwable $e) {
            Log::channel('erp')->error('JushuitanOrderPushJobUnexpectedError', [
                'order_ids' => $orderIds,
                'env'       => $env,
                'error'     => $e->getMessage(),
            ]);
        } finally {
            // 指数退避与超时核实均由 JushuitanOrderService 精确调度，消费完即删除当前消息防重
            $job->delete();
        }
    }
}
