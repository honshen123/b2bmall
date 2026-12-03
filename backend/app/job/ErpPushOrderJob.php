<?php

declare(strict_types=1);

namespace app\job;

use app\integration\Jushuitan\Legacy\JushuitanOrderService;
use think\facade\Db;
use Throwable;

/**
 * 支付成功后异步推送订单至聚水潭 ERP 队列任务（失败指数退避重试，超限转人工干预）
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
        (new JushuitanOrderService())->pushOrder($orderId);
    }

    protected function onExhausted(array $data, Throwable $e): void
    {
        parent::onExhausted($data, $e);
        $orderId = (int) ($data['order_id'] ?? 0);
        if ($orderId > 0) {
            $now = date('Y-m-d H:i:s');
            Db::name('erp_order_syncs')->where('order_id', $orderId)->update([
                'sync_status'    => 'MANUAL_INTERVENE',
                'last_error_msg' => mb_substr('重试耗尽: ' . $e->getMessage(), 0, 500),
                'updated_at'     => $now,
            ]);
            Db::name('orders')->where('id', $orderId)->update([
                'erp_push_status' => 'MANUAL_INTERVENE',
                'updated_at'      => $now,
            ]);
        }
    }
}
