<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Queue;

use app\integration\Jushuitan\Service\JushuitanOutboundService;
use app\integration\Jushuitan\Webhook\JushuitanMessagePushHandler;
use think\facade\Db;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 聚水潭物流消息失败补偿重放 + 销售出库单定时对账队列消费者
 * 队列名：jst_openapi_outbound
 * - 临时网络/数据库异常支持最多 5 次指数退避重试（30s -> 60s -> 120s -> 240s -> 480s）；
 * - 超过最大次数后写入失败记录与 erp_alerts 告警工单，支持后台人工重放；
 * - 绝不在 finally 中无条件删除失败任务。
 */
final class JushuitanOutboundReconcileJob
{
    public const MAX_ATTEMPTS = 5;
    public const BASE_DELAY_SECONDS = 30;
    public const MAX_DELAY_SECONDS = 1800;

    public static function calculateBackoffSeconds(int $attempt): int
    {
        $exp = max(0, $attempt - 1);
        return min(self::MAX_DELAY_SECONDS, self::BASE_DELAY_SECONDS * (2 ** $exp));
    }

    public function fire(Job $job, array $data): void
    {
        $mode = strtoupper((string) ($data['mode'] ?? 'RECONCILE_POLL'));
        $inboxId = (int) ($data['inbox_id'] ?? 0);
        $attempts = max(1, (int) $job->attempts());

        try {
            if ($mode === 'REPLAY_INBOX' && $inboxId > 0) {
                // 幂等保护：已成功消费的物流回调直接删除任务
                $inbox = Db::name('erp_webhook_inbox')->where('id', $inboxId)->find();
                if ($inbox && (string) ($inbox['process_status'] ?? '') === 'SUCCESS') {
                    $job->delete();
                    return;
                }
                (new JushuitanMessagePushHandler())->processInboxMessage($inboxId);
            } else {
                $begin = (string) ($data['modified_begin'] ?? date('Y-m-d H:i:s', time() - 3600));
                $end = (string) ($data['modified_end'] ?? date('Y-m-d H:i:s'));
                $env = isset($data['env']) ? (string) $data['env'] : null;
                (new JushuitanOutboundService())->reconcileOutboundByTimeWindow($begin, $end, $env);
            }

            // 仅在执行成功时删除队列任务
            $job->delete();
        } catch (Throwable $e) {
            $now = date('Y-m-d H:i:s');
            $errCode = (string) ($e->getCode() ?: 'ERP_OUTBOUND_ERROR');
            $errMsg = mb_substr($e->getMessage(), 0, 500);

            Log::channel('erp')->error('JushuitanOutboundReconcileJobError', [
                'mode'       => $mode,
                'inbox_id'   => $inboxId,
                'attempts'   => $attempts,
                'error_code' => $errCode,
                'error_msg'  => $errMsg,
                'failed_at'  => $now,
            ]);

            if ($attempts < self::MAX_ATTEMPTS) {
                $delay = self::calculateBackoffSeconds($attempts);
                $this->recordRetryState($inboxId, $attempts, $errCode, $errMsg, 'RETRYING', $now);
                $job->release($delay);
                return;
            }

            // 超过最大重试次数：落失败状态与告警工单供后台人工重放，再从活跃队列移除
            $this->recordRetryState($inboxId, $attempts, $errCode, $errMsg, 'FAILED', $now);
            $this->writeDeadLetterAlert($mode, $inboxId, $attempts, $errCode, $errMsg, $data, $now);
            $job->delete();
        }
    }

    private function recordRetryState(int $inboxId, int $attempts, string $errCode, string $errMsg, string $status, string $now): void
    {
        if ($inboxId <= 0) {
            return;
        }
        try {
            Db::name('erp_webhook_inbox')->where('id', $inboxId)->update([
                'process_status' => $status,
                'retry_count'    => $attempts,
                'error_msg'      => sprintf('[attempt=%d code=%s at=%s] %s', $attempts, $errCode, $now, $errMsg),
            ]);
        } catch (Throwable) {
            // 忽略状态记录次级异常，避免阻断队列退避
        }
    }

    private function writeDeadLetterAlert(
        string $mode,
        int $inboxId,
        int $attempts,
        string $errCode,
        string $errMsg,
        array $data,
        string $now
    ): void {
        try {
            Db::name('erp_alert_records')->insert([
                'alert_level' => 'CRITICAL',
                'alert_type'  => 'OUTBOUND_RECONCILE_DEAD_LETTER',
                'biz_no'      => $inboxId > 0 ? ('INBOX-' . $inboxId) : $mode,
                'title'       => sprintf('ERP 出库补偿任务超过最大重试(%d次)，需人工重放', $attempts),
                'detail'      => json_encode([
                    'mode'       => $mode,
                    'inbox_id'   => $inboxId,
                    'attempts'   => $attempts,
                    'error_code' => $errCode,
                    'error_msg'  => $errMsg,
                    'payload'    => $data,
                    'failed_at'  => $now,
                ], JSON_UNESCAPED_UNICODE),
                'status'      => 'OPEN',
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);
        } catch (Throwable) {
            // 已写 error 日志兜底
        }
    }
}
