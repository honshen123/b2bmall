<?php

declare(strict_types=1);

namespace app\job;

use app\integration\Jushuitan\Service\JushuitanOrderService;
use think\facade\Db;
use Throwable;

/**
 * 支付成功后异步推送订单至聚水潭新版 OpenAPI 队列任务（V14.7 统一入口，严禁调用 Legacy 服务）
 */
class ErpPushOrderJob extends BaseQueueJob
{
    protected int $maxAttempts = 5;

    protected function execute(array $data): void
    {
        $orderId = (int) ($data['order_id'] ?? 0);
        if ($orderId <= 0) {
            return;
        }
        $env = isset($data['env']) && is_string($data['env']) && trim($data['env']) !== '' ? trim($data['env']) : null;
        (new JushuitanOrderService())->uploadOrderBatch([$orderId], $env, false);
    }

    protected function onExhausted(array $data, Throwable $e): void
    {
        parent::onExhausted($data, $e);
        $orderId = (int) ($data['order_id'] ?? 0);
        if ($orderId > 0) {
            $now = date('Y-m-d H:i:s');
            Db::name('erp_sync_tasks')
                ->where('task_type', 'ORDER_PUSH')
                ->where('biz_id', $orderId)
                ->where('task_status', '<>', 'SUCCESS')
                ->update([
                    'task_status'    => 'MANUAL_VERIFY',
                    'last_error_msg' => mb_substr('队列重试耗尽: ' . $e->getMessage(), 0, 500),
                    'updated_at'     => $now,
                ]);
            Db::name('orders')->where('id', $orderId)->where('erp_push_status', '<>', 'SUCCESS')->update([
                'erp_push_status' => 'MANUAL_VERIFY',
                'updated_at'      => $now,
            ]);
            Db::name('erp_alert_records')->insert([
                'alert_type'  => 'ORDER_PUSH_MANUAL_VERIFY',
                'alert_level' => 'CRITICAL',
                'biz_no'      => 'ORDER_' . $orderId,
                'title'       => 'ERP 推单队列重试耗尽，已转入人工核实(MANUAL_VERIFY)',
                'detail'      => json_encode(['order_id' => $orderId, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE),
                'status'      => 'OPEN',
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);
        }
    }
}
