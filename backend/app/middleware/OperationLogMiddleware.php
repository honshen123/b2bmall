<?php

declare(strict_types=1);

namespace app\middleware;

use app\common\Context;
use Closure;
use think\facade\Db;
use think\facade\Log;
use think\Request;
use think\Response;
use Throwable;

/**
 * 管理后台与 H5 写操作自动审计留痕中间件（写入 operation_logs 表，强制敏感字段脱敏）
 */
class OperationLogMiddleware
{
    private const SENSITIVE_KEYS = [
        'password', 'password_hash', 'new_password', 'old_password',
        'secret', 'app_secret', 'webhook_secret', 'api_v3_key',
        'private_key', 'mch_key', 'token', 'access_token', 'refresh_token',
        'authorization', 'cert', 'pem',
    ];

    public function handle(Request $request, Closure $next, string $module = 'system'): Response
    {
        $isWrite = in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
        $beforeData = $isWrite ? $this->captureSnapshot($request, $module) : null;

        try {
            /** @var Response $response */
            $response = $next($request);
            if (Context::actorType() === 'ADMIN' && $isWrite) {
                $statusCode = $response->getCode();
                $resultStatus = $statusCode >= 400 ? 'FAILED' : 'SUCCESS';
                $this->writeAuditLog($request, $module, $beforeData, $resultStatus, $statusCode);
            }
            return $response;
        } catch (Throwable $e) {
            if (Context::actorType() === 'ADMIN' && $isWrite) {
                $this->writeAuditLog($request, $module, $beforeData, 'FAILED', (int) ($e->getCode() ?: 500));
            }
            throw $e;
        }
    }

    private function captureSnapshot(Request $request, string $module): ?array
    {
        $id = (int) ($request->param('id') ?? 0);
        if ($id <= 0) {
            return null;
        }
        $tableMap = [
            'store' => 'stores', 'store_audit' => 'stores', 'product' => 'products',
            'category' => 'categories', 'order' => 'orders', 'picking' => 'picking_lists',
            'aftersale' => 'after_sales', 'role' => 'roles', 'admin' => 'admins',
        ];
        $table = $tableMap[$module] ?? null;
        if ($table === null) {
            return null;
        }
        try {
            $row = Db::name($table)->where('id', $id)->find();
            return is_array($row) ? $this->maskSensitive($row) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function writeAuditLog(
        Request $request,
        string $module,
        ?array $beforeData,
        string $resultStatus,
        int $responseCode
    ): void {
        try {
            $params = $this->maskSensitive($request->param());
            $afterData = $resultStatus === 'SUCCESS' ? $this->captureSnapshot($request, $module) : null;

            Db::name('operation_logs')->insert([
                'admin_id'       => Context::actorId(),
                'admin_name'     => Context::actorName(),
                'module'         => $module,
                'action'         => $request->method() . ' ' . $request->rule()->getRule(),
                'target_type'    => $module,
                'target_id'      => (string) ($request->param('id') ?? $request->param('storeId') ?? ''),
                'request_method' => $request->method(),
                'request_path'   => substr($request->baseUrl(), 0, 255),
                'request_params' => json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'before_data'    => $beforeData ? json_encode($beforeData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                'after_data'     => $afterData ? json_encode($afterData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                'ip'             => $request->ip(),
                'result_status'  => $resultStatus,
                'response_code'  => $responseCode,
                'created_at'     => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            Log::warning('WriteOperationLogFailed: ' . $e->getMessage());
        }
    }

    public function maskSensitive(array $data): array
    {
        foreach ($data as $key => $value) {
            $lk = strtolower((string) $key);
            if (is_array($value)) {
                $data[$key] = $this->maskSensitive($value);
            } elseif (
                in_array($lk, self::SENSITIVE_KEYS, true)
                || str_contains($lk, 'password')
                || str_contains($lk, 'secret')
                || str_contains($lk, 'token')
                || str_contains($lk, 'private_key')
            ) {
                $data[$key] = '***MASKED***';
            }
        }
        return $data;
    }
}
