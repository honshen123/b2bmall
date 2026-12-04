<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Qimen\Service;

use think\facade\Db;

/**
 * 聚水潭 ERP 全量接口审计日志服务（自动脱敏所有密钥与签名字段）
 */
final class ErpApiLogService
{
    private const SENSITIVE_KEYS = ['app_secret', 'secret', 'sign', 'access_token', 'refresh_token', 'authorization'];

    public function record(
        string $direction,
        string $apiName,
        string $bizType,
        string $bizNo,
        array $headers,
        string $requestBody,
        int $httpCode,
        string $responseBody,
        bool $isSuccess,
        string $errorCode = '',
        string $errorMsg = '',
        int $costMs = 0
    ): int {
        return (int) Db::name('erp_api_logs')->insertGetId([
            'direction'            => strtoupper($direction),
            'api_name'             => mb_substr($apiName, 0, 128),
            'biz_type'             => strtoupper($bizType),
            'biz_no'               => mb_substr($bizNo, 0, 64),
            'request_headers_json' => json_encode($this->maskHeaders($headers), JSON_UNESCAPED_UNICODE),
            'request_body'         => mb_substr($requestBody, 0, 60000),
            'response_http_code'   => max(0, min(65535, $httpCode)),
            'response_body'        => mb_substr($responseBody, 0, 60000),
            'is_success'           => $isSuccess ? 1 : 0,
            'error_code'           => mb_substr($errorCode, 0, 64),
            'error_msg'            => mb_substr($errorMsg, 0, 500),
            'cost_ms'              => max(0, $costMs),
            'created_at'           => date('Y-m-d H:i:s'),
        ]);
    }

    private function maskHeaders(array $headers): array
    {
        $masked = [];
        foreach ($headers as $k => $v) {
            $lower = strtolower((string) $k);
            $isSecret = false;
            foreach (self::SENSITIVE_KEYS as $sk) {
                if (str_contains($lower, $sk)) {
                    $isSecret = true;
                    break;
                }
            }
            $masked[(string) $k] = $isSecret ? '***MASKED***' : $v;
        }
        return $masked;
    }
}
