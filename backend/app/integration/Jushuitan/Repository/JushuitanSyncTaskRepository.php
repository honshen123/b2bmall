<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Repository;

use think\facade\Db;

/**
 * 聚水潭同步任务、脱敏审计日志、幂等事件与收件箱仓储层
 */
final class JushuitanSyncTaskRepository
{
    private const SENSITIVE_FIELDS = ['app_secret', 'access_token', 'refresh_token', 'sign', 'authorization'];

    /**
     * 记录 OpenAPI 出站或入站脱敏审计日志到 erp_sync_logs
     */
    public function logSyncCall(
        int $integrationId,
        string $env,
        int $taskId,
        string $direction,
        string $apiPath,
        string $bizType,
        string $bizNo,
        int $httpStatus,
        string $bizCode,
        bool $isSuccess,
        array $headers,
        array|string $requestBody,
        string $responseBody,
        string $errorMsg,
        int $costMs
    ): int {
        $reqStr = is_array($requestBody)
            ? (string) json_encode($this->maskSensitiveArray($requestBody), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : $this->maskSensitiveString($requestBody);

        return (int) Db::name('erp_sync_logs')->insertGetId([
            'integration_id'       => $integrationId,
            'env'                  => strtolower($env),
            'task_id'              => $taskId,
            'direction'            => strtoupper($direction),
            'api_path'             => mb_substr($apiPath, 0, 128),
            'biz_type'             => strtoupper($bizType),
            'biz_no'               => mb_substr($bizNo, 0, 64),
            'http_status'          => max(0, min(65535, $httpStatus)),
            'biz_code'             => mb_substr($bizCode, 0, 32),
            'is_success'           => $isSuccess ? 1 : 0,
            'request_headers_json' => json_encode($this->maskSensitiveArray($headers), JSON_UNESCAPED_UNICODE),
            'request_body'         => mb_substr($reqStr, 0, 60000),
            'response_body'        => mb_substr($responseBody, 0, 60000),
            'error_msg'            => mb_substr($errorMsg, 0, 500),
            'cost_ms'              => max(0, $costMs),
            'created_at'           => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 幂等创建同步任务（存在则返回既有任务记录）
     */
    public function upsertTask(
        int $integrationId,
        string $env,
        string $taskType,
        int $bizId,
        string $bizNo,
        string $idempotencyKey,
        array $snapshot = [],
        int $maxRetry = 5
    ): array {
        $existing = Db::name('erp_sync_tasks')->where('idempotency_key', $idempotencyKey)->find();
        if ($existing) {
            return $existing;
        }

        $now = date('Y-m-d H:i:s');
        $id = (int) Db::name('erp_sync_tasks')->insertGetId([
            'integration_id'        => $integrationId,
            'env'                   => strtolower($env),
            'task_type'             => strtoupper($taskType),
            'biz_id'                => $bizId,
            'biz_no'                => $bizNo,
            'idempotency_key'       => $idempotencyKey,
            'task_status'           => 'PENDING',
            'retry_count'           => 0,
            'max_retry_count'       => $maxRetry,
            'next_retry_at'         => $now,
            'payload_snapshot_json' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            'created_at'            => $now,
            'updated_at'            => $now,
        ]);

        return Db::name('erp_sync_tasks')->where('id', $id)->find() ?: ['id' => $id];
    }

    public function raiseReauthAlert(string $env, string $title, string $detail): void
    {
        $now = date('Y-m-d H:i:s');
        $bizNo = 'JST_TOKEN_' . strtoupper($env);
        $exists = Db::name('erp_alert_records')
            ->where('alert_type', 'TOKEN_REAUTH_REQUIRED')
            ->where('biz_no', $bizNo)
            ->where('status', 'OPEN')
            ->find();

        if ($exists) {
            Db::name('erp_alert_records')->where('id', $exists['id'])->update([
                'title'      => mb_substr($title, 0, 128),
                'detail'     => $detail,
                'updated_at' => $now,
            ]);
            return;
        }

        Db::name('erp_alert_records')->insert([
            'alert_level' => 'CRITICAL',
            'alert_type'  => 'TOKEN_REAUTH_REQUIRED',
            'biz_no'      => $bizNo,
            'title'       => mb_substr($title, 0, 128),
            'detail'      => $detail,
            'status'      => 'OPEN',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
    }

    private function maskSensitiveArray(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            $lower = strtolower((string) $k);
            $sensitive = false;
            foreach (self::SENSITIVE_FIELDS as $sf) {
                if (str_contains($lower, $sf)) {
                    $sensitive = true;
                    break;
                }
            }
            $out[(string) $k] = $sensitive ? '***MASKED***' : (is_array($v) ? $this->maskSensitiveArray($v) : $v);
        }
        return $out;
    }

    private function maskSensitiveString(string $raw): string
    {
        return (string) preg_replace(
            '/(app_secret|access_token|refresh_token|sign)=([^&]+)/i',
            '$1=***MASKED***',
            $raw
        );
    }
}
