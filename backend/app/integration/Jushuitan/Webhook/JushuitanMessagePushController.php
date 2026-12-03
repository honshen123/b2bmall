<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Webhook;

use app\integration\Jushuitan\Queue\JushuitanOutboundReconcileJob;
use think\facade\Db;
use think\facade\Queue;
use think\Request;
use think\Response;
use Throwable;

/**
 * 聚水潭 ERP 物流消息推送独立 HTTP 入口（POST /api/v1/callback/jushuitan/message-push）
 * 严格遵循：先原样落库 erp_webhook_inbox -> 独立验签 -> 幂等消费 -> 按官方格式返回回执；
 * 消费失败时保留原文并投递补偿队列，绝不丢失物流消息。
 */
final class JushuitanMessagePushController
{
    public function receive(Request $request): Response
    {
        $rawBody = (string) $request->getContent();
        $headers = $request->header();
        $query = $request->get();
        $sourceIp = $request->ip();
        $env = strtolower(trim((string) ($query['env'] ?? 'prod')));
        $decoded = json_decode($rawBody, true);

        $method = trim((string) ($query['method'] ?? (is_array($decoded) ? ($decoded['method'] ?? '') : '') ?: 'logistics.upload'));
        $bizNo = is_array($decoded) ? trim((string) ($decoded['so_id'] ?? $decoded['online_order_id'] ?? '')) : '';
        $msgId = trim((string) ($query['msg_id'] ?? (is_array($decoded) ? ($decoded['msg_id'] ?? '') : '')));
        if ($msgId === '') {
            $msgId = hash('sha256', $method . '|' . $rawBody);
        }

        $ack = new JushuitanMessagePushAck();
        $verifier = new JushuitanMessagePushVerifier();
        $verifyRes = $verifier->verify($env, $sourceIp, $headers, $query, $rawBody);

        // 1. 无论验签或消费结果如何，先幂等留存原始消息至 erp_webhook_inbox
        $existing = Db::name('erp_webhook_inbox')
            ->where('env', $env)
            ->where('method', $method)
            ->where('msg_id', $msgId)
            ->find();

        if ($existing) {
            if ((string) $existing['process_status'] === 'SUCCESS') {
                return json($ack->success($method, '重复消息幂等忽略'), 200);
            }
            $inboxId = (int) $existing['id'];
        } else {
            $inboxId = (int) Db::name('erp_webhook_inbox')->insertGetId([
                'env'            => $env,
                'method'         => mb_substr($method, 0, 64),
                'msg_id'         => mb_substr($msgId, 0, 128),
                'biz_no'         => mb_substr($bizNo, 0, 64),
                'source_ip'      => $sourceIp,
                'headers_json'   => json_encode($this->sanitizeHeaders($headers), JSON_UNESCAPED_UNICODE),
                'query_json'     => json_encode($query, JSON_UNESCAPED_UNICODE),
                'raw_body'       => mb_substr($rawBody, 0, 60000),
                'verify_status'  => $verifyRes['status'],
                'process_status' => $verifyRes['passed'] ? 'PENDING' : 'FAILED',
                'error_msg'      => $verifyRes['passed'] ? '' : $verifyRes['reason'],
                'received_at'    => date('Y-m-d H:i:s'),
            ]);
        }

        if (!$verifyRes['passed']) {
            $failAck = $ack->failure('401', $verifyRes['reason']);
            Db::name('erp_webhook_inbox')->where('id', $inboxId)->update([
                'ack_body' => (string) json_encode($failAck, JSON_UNESCAPED_UNICODE),
            ]);
            return json($failAck, 401);
        }

        // 2. 同步幂等消费；若瞬时失败则投递补偿队列并返回非 0 让上游按需重试
        try {
            (new JushuitanMessagePushHandler())->processInboxMessage($inboxId);
            $okAck = $ack->success($method);
            Db::name('erp_webhook_inbox')->where('id', $inboxId)->update([
                'ack_body' => (string) json_encode($okAck, JSON_UNESCAPED_UNICODE),
            ]);
            return json($okAck, 200);
        } catch (Throwable $e) {
            Queue::later(60, JushuitanOutboundReconcileJob::class, [
                'mode'     => 'REPLAY_INBOX',
                'inbox_id' => $inboxId,
            ], 'jst_openapi_outbound');

            $errAck = $ack->failure('500', '消息处理失败已进入补偿队列: ' . $e->getMessage());
            Db::name('erp_webhook_inbox')->where('id', $inboxId)->update([
                'ack_body' => (string) json_encode($errAck, JSON_UNESCAPED_UNICODE),
            ]);
            return json($errAck, 500);
        }
    }

    private function sanitizeHeaders(array $headers): array
    {
        $out = [];
        foreach ($headers as $k => $v) {
            $lower = strtolower((string) $k);
            $out[(string) $k] = str_contains($lower, 'sign') || str_contains($lower, 'secret') || str_contains($lower, 'auth')
                ? '***MASKED***'
                : $v;
        }
        return $out;
    }
}
