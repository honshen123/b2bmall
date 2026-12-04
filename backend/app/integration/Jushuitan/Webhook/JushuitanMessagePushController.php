<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Webhook;

use app\integration\Jushuitan\Queue\JushuitanOutboundReconcileJob;
use app\service\system\SystemConfigService;
use think\facade\Db;
use think\facade\Queue;
use think\Request;
use think\Response;
use Throwable;

/**
 * 聚水潭 ERP 物流消息推送唯一生产 HTTP 入口（POST /api/v1/callback/jushuitan/message-push）
 * V14.7 安全加固：
 * 1. 强制请求体大小限制（默认 512KB，超限 413 拒绝）；
 * 2. 路由层配合 RateLimitMiddleware 限流保护；
 * 3. 先执行独立验签 + 来源 IP 白名单 + 重放窗口校验，验签失败绝不进入业务处理与补偿队列；
 * 4. 重复 msg_id 严格执行消息内容一致性（SHA-256）校验，篡改重放返回 409 并告警，内容一致幂等返回 200。
 */
final class JushuitanMessagePushController
{
    public const DEFAULT_MAX_BODY_BYTES = 524288; // 512 KB

    public function receive(Request $request): Response
    {
        $headers = $request->header();
        $query = $request->get();
        $sourceIp = $request->ip();
        $env = strtolower(trim((string) ($query['env'] ?? 'prod')));
        $ack = new JushuitanMessagePushAck();

        // 1. 前置 Content-Length 检查（读取正文之前即拦截超大请求，配合 Nginx client_max_body_size 形成双层防护）
        $maxBytes = max(4096, (new SystemConfigService())->getInt('jst_webhook_max_body_bytes', self::DEFAULT_MAX_BODY_BYTES));
        $contentLength = (int) ($request->header('content-length', 0) ?: ($request->server('CONTENT_LENGTH', 0) ?: 0));
        if ($contentLength > $maxBytes) {
            return json($ack->failure('413', sprintf('Webhook 请求体 Content-Length(%d) 超过最大限制(%d bytes)', $contentLength, $maxBytes)), 413);
        }

        $rawBody = (string) $request->getContent();
        if (strlen($rawBody) > $maxBytes) {
            return json($ack->failure('413', sprintf('Webhook 请求体超过最大限制(%d bytes)', $maxBytes)), 413);
        }

        $decoded = json_decode($rawBody, true);
        $method = trim((string) ($query['method'] ?? (is_array($decoded) ? ($decoded['method'] ?? '') : '') ?: 'logistics.upload'));
        $bizNo = is_array($decoded) ? trim((string) ($decoded['so_id'] ?? $decoded['online_order_id'] ?? '')) : '';
        $msgId = trim((string) ($query['msg_id'] ?? (is_array($decoded) ? ($decoded['msg_id'] ?? '') : '')));
        if ($msgId === '') {
            $msgId = hash('sha256', $method . '|' . $rawBody);
        }

        $verifier = new JushuitanMessagePushVerifier();
        $verifyRes = $verifier->verify($env, $sourceIp, $headers, $query, $rawBody);

        // 2. 验签失败：仅记录审计收件箱（标记 verify_status=FAILED），绝不覆盖已成功记录，绝不进入业务处理队列
        if (!$verifyRes['passed']) {
            $failAck = $ack->failure('401', $verifyRes['reason']);
            $existing = Db::name('erp_webhook_inbox')
                ->where('env', $env)
                ->where('method', $method)
                ->where('msg_id', $msgId)
                ->find();
            if (!$existing) {
                Db::name('erp_webhook_inbox')->insert([
                    'env'            => $env,
                    'method'         => mb_substr($method, 0, 64),
                    'msg_id'         => mb_substr($msgId, 0, 128),
                    'biz_no'         => mb_substr($bizNo, 0, 64),
                    'source_ip'      => $sourceIp,
                    'headers_json'   => json_encode($this->sanitizeHeaders($headers), JSON_UNESCAPED_UNICODE),
                    'query_json'     => json_encode($this->sanitizeHeaders($query), JSON_UNESCAPED_UNICODE),
                    'raw_body'       => mb_substr($rawBody, 0, 60000),
                    'verify_status'  => $verifyRes['status'],
                    'process_status' => 'FAILED',
                    'error_msg'      => mb_substr($verifyRes['reason'], 0, 500),
                    'ack_body'       => (string) json_encode($failAck, JSON_UNESCAPED_UNICODE),
                    'received_at'    => date('Y-m-d H:i:s'),
                ]);
            }
            return json($failAck, 401);
        }

        // 3. 验签通过后检查重复 msg_id 与消息内容一致性（防同 msg_id 篡改重放）
        $incomingHash = hash('sha256', mb_substr($rawBody, 0, 60000));
        $existing = Db::name('erp_webhook_inbox')
            ->where('env', $env)
            ->where('method', $method)
            ->where('msg_id', $msgId)
            ->find();

        if ($existing) {
            $existingHash = hash('sha256', (string) ($existing['raw_body'] ?? ''));
            if (!hash_equals($existingHash, $incomingHash)) {
                $now = date('Y-m-d H:i:s');
                Db::name('erp_alert_records')->insert([
                    'alert_type'  => 'WEBHOOK_PAYLOAD_CONFLICT',
                    'env'         => $env,
                    'alert_level' => 'CRITICAL',
                    'biz_no'      => mb_substr($bizNo !== '' ? $bizNo : $msgId, 0, 64),
                    'title'       => 'Webhook 重复 msg_id 报文内容不一致，已拦截疑似篡改重放',
                    'detail'      => json_encode([
                        'env'           => $env,
                        'method'        => $method,
                        'msg_id'        => $msgId,
                        'existing_hash' => $existingHash,
                        'incoming_hash' => $incomingHash,
                        'source_ip'     => $sourceIp,
                    ], JSON_UNESCAPED_UNICODE),
                    'status'      => 'OPEN',
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ]);
                return json($ack->failure('409', '重复 msg_id 报文内容与原始记录不一致，已拒绝处理'), 409);
            }
            if ((string) $existing['process_status'] === 'SUCCESS') {
                return json($ack->success($method, '重复消息内容一致，幂等忽略'), 200);
            }
            $inboxId = (int) $existing['id'];
            Db::name('erp_webhook_inbox')->where('id', $inboxId)->update([
                'verify_status' => $verifyRes['status'],
            ]);
        } else {
            $inboxId = (int) Db::name('erp_webhook_inbox')->insertGetId([
                'env'            => $env,
                'method'         => mb_substr($method, 0, 64),
                'msg_id'         => mb_substr($msgId, 0, 128),
                'biz_no'         => mb_substr($bizNo, 0, 64),
                'source_ip'      => $sourceIp,
                'headers_json'   => json_encode($this->sanitizeHeaders($headers), JSON_UNESCAPED_UNICODE),
                'query_json'     => json_encode($this->sanitizeHeaders($query), JSON_UNESCAPED_UNICODE),
                'raw_body'       => mb_substr($rawBody, 0, 60000),
                'verify_status'  => $verifyRes['status'],
                'process_status' => 'PENDING',
                'error_msg'      => '',
                'received_at'    => date('Y-m-d H:i:s'),
            ]);
        }

        // 4. 同步幂等消费；若瞬时失败则投递补偿队列并返回非 0 让上游按需重试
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
            $out[(string) $k] = str_contains($lower, 'sign') || str_contains($lower, 'secret') || str_contains($lower, 'auth') || str_contains($lower, 'token')
                ? '***MASKED***'
                : $v;
        }
        return $out;
    }
}
