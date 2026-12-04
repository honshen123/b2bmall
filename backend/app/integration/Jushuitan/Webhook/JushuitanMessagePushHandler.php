<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Webhook;

use app\integration\Jushuitan\Mapper\JushuitanOutboundMapper;
use app\integration\Jushuitan\Repository\JushuitanIntegrationRepository;
use app\integration\Jushuitan\Service\JushuitanOutboundService;
use think\facade\Db;
use Throwable;

/**
 * 聚水潭消息推送幂等消费处理器（支持 logistics.upload / sync_shipped 及收件箱失败补偿重放）
 */
final class JushuitanMessagePushHandler
{
    public function __construct(
        private readonly JushuitanOutboundMapper $outboundMapper = new JushuitanOutboundMapper(),
        private readonly JushuitanOutboundService $outboundService = new JushuitanOutboundService(),
        private readonly JushuitanIntegrationRepository $integrationRepo = new JushuitanIntegrationRepository()
    ) {
    }

    /**
     * 消费 erp_webhook_inbox 中的单条原始消息
     */
    public function processInboxMessage(int $inboxId): array
    {
        $inbox = Db::name('erp_webhook_inbox')->where('id', $inboxId)->find();
        if (!$inbox) {
            return ['status' => 'NOT_FOUND'];
        }
        if ((string) $inbox['process_status'] === 'SUCCESS') {
            return ['status' => 'IGNORED_DUPLICATE'];
        }
        if (!in_array((string) ($inbox['verify_status'] ?? ''), ['PASSED', 'BYPASSED_SANDBOX'], true)) {
            throw new \RuntimeException('拒绝消费未通过独立验签的 Webhook 消息(verify_status=' . (string) ($inbox['verify_status'] ?? '') . ')');
        }

        $now = date('Y-m-d H:i:s');
        Db::name('erp_webhook_inbox')->where('id', $inboxId)->update([
            'process_status' => 'PROCESSING',
        ]);

        try {
            $payload = json_decode((string) $inbox['raw_body'], true);
            if (!is_array($payload)) {
                throw new \RuntimeException('消息正文非合法 JSON 格式');
            }

            $method = strtolower((string) ($inbox['method'] ?: ($payload['method'] ?? 'logistics.upload')));
            $integration = $this->integrationRepo->getIntegration((string) $inbox['env']);

            // 兼容单条对象或批量数组推送
            $records = array_is_list($payload) ? $payload : [$payload];
            $results = [];

            foreach ($records as $record) {
                if (!is_array($record)) {
                    continue;
                }
                if (in_array($method, ['logistics.upload', 'sync_shipped', 'shipped'], true)) {
                    $normalized = $this->outboundMapper->mapToNormalizedShipment($record, $method);
                    $results[] = $this->outboundService->applyNormalizedShipment($normalized, (int) $integration['id']);
                }
            }

            Db::name('erp_webhook_inbox')->where('id', $inboxId)->update([
                'process_status' => 'SUCCESS',
                'error_msg'      => '',
                'processed_at'   => $now,
            ]);

            return ['status' => 'SUCCESS', 'results' => $results];
        } catch (Throwable $e) {
            Db::name('erp_webhook_inbox')->where('id', $inboxId)->update([
                'process_status' => 'FAILED',
                'retry_count'    => (int) $inbox['retry_count'] + 1,
                'error_msg'      => mb_substr($e->getMessage(), 0, 500),
            ]);
            throw $e;
        }
    }
}
