<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Repository;

use think\facade\Db;
use Throwable;

/**
 * 聚水潭同步任务、原子租约状态机、脱敏审计日志与告警仓储层（V14.7）
 */
final class JushuitanSyncTaskRepository
{
    public const STATUS_PENDING        = 'PENDING';
    public const STATUS_RUNNING        = 'RUNNING';
    public const STATUS_SUCCESS        = 'SUCCESS';
    public const STATUS_FAILED         = 'FAILED';
    public const STATUS_RETRY_WAIT     = 'RETRY_WAIT';
    public const STATUS_TIMEOUT_VERIFY = 'TIMEOUT_VERIFY';
    public const STATUS_MANUAL_VERIFY  = 'MANUAL_VERIFY';

    public const ALL_ORDER_TASK_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_RUNNING,
        self::STATUS_SUCCESS,
        self::STATUS_FAILED,
        self::STATUS_RETRY_WAIT,
        self::STATUS_TIMEOUT_VERIFY,
        self::STATUS_MANUAL_VERIFY,
    ];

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
     * 幂等创建同步任务（数据库 uk_idempotency_key + uk_env_type_biz 双唯一约束防并发重复）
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
        $envNorm = strtolower($env);
        $typeNorm = strtoupper($taskType);

        $existing = Db::name('erp_sync_tasks')
            ->where('idempotency_key', $idempotencyKey)
            ->find();
        if ($existing) {
            return $existing;
        }

        $existingByBiz = Db::name('erp_sync_tasks')
            ->where('env', $envNorm)
            ->where('task_type', $typeNorm)
            ->where('biz_id', $bizId)
            ->find();
        if ($existingByBiz) {
            return $existingByBiz;
        }

        $now = date('Y-m-d H:i:s');
        try {
            $id = (int) Db::name('erp_sync_tasks')->insertGetId([
                'integration_id'        => $integrationId,
                'env'                   => $envNorm,
                'task_type'             => $typeNorm,
                'biz_id'                => $bizId,
                'biz_no'                => $bizNo,
                'idempotency_key'       => $idempotencyKey,
                'task_status'           => self::STATUS_PENDING,
                'retry_count'           => 0,
                'max_retry_count'       => $maxRetry,
                'next_retry_at'         => $now,
                'payload_snapshot_json' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
                'created_at'            => $now,
                'updated_at'            => $now,
            ]);

            return Db::name('erp_sync_tasks')->where('id', $id)->find() ?: ['id' => $id];
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            if (str_contains($msg, '1062') || str_contains($msg, 'SQLSTATE[23000]') || stripos($msg, 'Duplicate entry') !== false) {
                $row = Db::name('erp_sync_tasks')->where('idempotency_key', $idempotencyKey)->find()
                    ?: Db::name('erp_sync_tasks')->where('env', $envNorm)->where('task_type', $typeNorm)->where('biz_id', $bizId)->find();
                if ($row) {
                    return $row;
                }
            }
            throw $e;
        }
    }

    /**
     * 原子条件更新抢占任务进入 RUNNING 状态（严禁先读后无条件更新）
     * 仅允许处于 $allowedFromStatuses 的任务成功转入 RUNNING，同时写入 lease_owner / lease_token / lease_expires_at。
     *
     * @param string[] $allowedFromStatuses
     */
    public function claimTaskForRunning(
        int $taskId,
        string $leaseOwner,
        string $leaseToken,
        int $leaseSeconds = 60,
        array $allowedFromStatuses = [self::STATUS_PENDING, self::STATUS_RETRY_WAIT]
    ): bool {
        if ($taskId <= 0 || $leaseToken === '' || $leaseSeconds <= 0 || empty($allowedFromStatuses)) {
            return false;
        }

        $nowTs = time();
        $now = date('Y-m-d H:i:s', $nowTs);
        $expiresAt = date('Y-m-d H:i:s', $nowTs + $leaseSeconds);

        $affected = Db::name('erp_sync_tasks')
            ->where('id', $taskId)
            ->whereIn('task_status', array_values($allowedFromStatuses))
            ->update([
                'task_status'      => self::STATUS_RUNNING,
                'lease_owner'      => mb_substr($leaseOwner, 0, 64),
                'lease_token'      => mb_substr($leaseToken, 0, 64),
                'lease_expires_at' => $expiresAt,
                'running_started_at' => $now,
                'version'          => Db::raw('version + 1'),
                'updated_at'       => $now,
            ]);

        return (int) $affected === 1;
    }

    /**
     * 判断 RUNNING 任务租约是否仍在有效期内
     */
    public function isTaskLeaseActive(array $task, ?int $nowTs = null): bool
    {
        if ((string) ($task['task_status'] ?? '') !== self::STATUS_RUNNING) {
            return false;
        }
        $expiresRaw = trim((string) ($task['lease_expires_at'] ?? ''));
        if ($expiresRaw === '') {
            return false;
        }
        $expTs = strtotime($expiresRaw);
        if ($expTs === false) {
            return false;
        }
        return $expTs > ($nowTs ?? time());
    }

    /**
     * 原子条件将已超过租约期限的 RUNNING 任务转入 TIMEOUT_VERIFY（禁止直接重推）
     */
    public function transitionExpiredRunningToTimeoutVerify(int $taskId, ?string $now = null): bool
    {
        if ($taskId <= 0) {
            return false;
        }
        $nowStr = $now ?? date('Y-m-d H:i:s');

        $affected = Db::name('erp_sync_tasks')
            ->where('id', $taskId)
            ->where('task_status', self::STATUS_RUNNING)
            ->where(static function ($q) use ($nowStr): void {
                $q->whereNull('lease_expires_at')
                    ->whereOr('lease_expires_at', '<=', $nowStr);
            })
            ->update([
                'task_status'      => self::STATUS_TIMEOUT_VERIFY,
                'lease_owner'      => null,
                'lease_token'      => null,
                'lease_expires_at' => null,
                'last_error_code'  => 'RUNNING_LEASE_EXPIRED',
                'last_error_msg'   => 'RUNNING任务租约已过期，已强制转入TIMEOUT_VERIFY等待查单核实',
                'version'          => Db::raw('version + 1'),
                'updated_at'       => $nowStr,
            ]);

        return (int) $affected === 1;
    }

    /**
     * 原子续租数据库 RUNNING 租约（必须同时匹配 task_status=RUNNING 与当前 lease_token）
     */
    public function renewTaskLease(int $taskId, string $leaseToken, int $leaseSeconds = 60): bool
    {
        if ($taskId <= 0 || $leaseToken === '' || $leaseSeconds <= 0) {
            return false;
        }
        $nowTs = time();
        $now = date('Y-m-d H:i:s', $nowTs);
        $expiresAt = date('Y-m-d H:i:s', $nowTs + $leaseSeconds);

        $affected = Db::name('erp_sync_tasks')
            ->where('id', $taskId)
            ->where('task_status', self::STATUS_RUNNING)
            ->where('lease_token', $leaseToken)
            ->update([
                'lease_expires_at' => $expiresAt,
                'version'          => Db::raw('version + 1'),
                'updated_at'       => $now,
            ]);

        return (int) $affected === 1;
    }

    /**
     * 校验数据库任务租约是否仍由当前 Worker 合法持有
     */
    public function isLeaseOwnedBy(int $taskId, string $leaseToken): bool
    {
        if ($taskId <= 0 || $leaseToken === '') {
            return false;
        }
        $row = Db::name('erp_sync_tasks')
            ->where('id', $taskId)
            ->where('task_status', self::STATUS_RUNNING)
            ->where('lease_token', $leaseToken)
            ->find();

        return $row !== null && $this->isTaskLeaseActive($row);
    }

    /**
     * 租约保护下的条件状态回写：仅当任务仍由当前 leaseToken 持有时才允许更新
     *
     * @param array<string, mixed> $fields
     */
    public function updateTaskWithLeaseGuard(int $taskId, string $leaseToken, array $fields): bool
    {
        if ($taskId <= 0 || $leaseToken === '') {
            return false;
        }
        $fields['version'] = Db::raw('version + 1');
        $affected = Db::name('erp_sync_tasks')
            ->where('id', $taskId)
            ->where('task_status', self::STATUS_RUNNING)
            ->where('lease_token', $leaseToken)
            ->update($fields);

        return (int) $affected === 1;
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
