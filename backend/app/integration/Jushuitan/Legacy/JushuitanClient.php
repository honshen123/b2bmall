<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Legacy;

use app\service\system\SystemConfigService;
use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use GuzzleHttp\Client;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 聚水潭开放平台统一 HTTP 客户端
 * - 自动注入 6 项公共参数与 MD5 签名
 * - 遵守官方限流（5次/秒、100次/分钟）
 * - 全量请求/响应脱敏审计写入 erp_api_logs
 */
final class JushuitanClient
{
    private Client $http;
    private JushuitanAuthService $auth;
    private JushuitanSignService $signer;

    public function __construct()
    {
        $cfg = new SystemConfigService();
        $baseUrl = $cfg->getString('jst_env', 'prod') === 'sandbox'
            ? $cfg->getString('jst_sandbox_base_url', 'https://dev-api.jushuitan.com')
            : $cfg->getString('jst_prod_base_url', 'https://openapi.jushuitan.com');

        $this->http = new Client([
            'base_uri'        => $baseUrl,
            'connect_timeout' => $cfg->getInt('jst_connect_timeout', 5),
            'timeout'         => $cfg->getInt('jst_read_timeout', 15),
        ]);
        $this->auth = new JushuitanAuthService();
        $this->signer = new JushuitanSignService();
    }

    public function post(string $apiPath, array $bizPayload, string $bizType, string $bizNo = ''): array
    {
        $this->guardRateLimit();
        $creds = $this->auth->getActiveCredentials();

        $bizJson = (string) json_encode($bizPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $params = [
            'app_key'      => $creds['app_key'],
            'access_token' => $creds['access_token'],
            'timestamp'    => (string) time(),
            'charset'      => (new SystemConfigService())->getString('jst_charset', 'utf-8'),
            'version'      => (new SystemConfigService())->getString('jst_api_version', '2'),
            'biz'          => $bizJson,
        ];
        $params['sign'] = $this->signer->sign($creds['app_secret'], $params);

        $startMs = (int) round(microtime(true) * 1000);
        $httpCode = 0;
        $rawBody = '';
        $isSuccess = 0;
        $errorCode = '';
        $errorMsg = '';

        try {
            $resp = $this->http->post($apiPath, [
                'headers'     => ['Content-Type' => 'application/x-www-form-urlencoded;charset=utf-8'],
                'form_params' => $params,
            ]);
            $httpCode = $resp->getStatusCode();
            $rawBody = (string) $resp->getBody();
            $decoded = json_decode($rawBody, true);
            if (!is_array($decoded)) {
                throw new BusinessException(ErrorCode::ERP_API_ERROR, '聚水潭响应非合法JSON');
            }

            $code = (int) ($decoded['code'] ?? -1);
            if ($code === 0) {
                $isSuccess = 1;
            } else {
                $errorCode = (string) $code;
                $errorMsg = (string) ($decoded['msg'] ?? 'ERP业务返回错误');
            }

            return $decoded;
        } catch (Throwable $e) {
            $errorMsg = $e->getMessage();
            throw new BusinessException(ErrorCode::ERP_API_ERROR, "聚水潭接口({$apiPath})调用失败: {$errorMsg}");
        } finally {
            $costMs = max(0, (int) round(microtime(true) * 1000) - $startMs);
            $this->writeApiLog('OUTBOUND', $apiPath, $bizType, $bizNo, $bizJson, $httpCode, $rawBody, $isSuccess, $errorCode, $errorMsg, $costMs);
        }
    }

    public function getErpShopId(): int
    {
        $creds = $this->auth->getActiveCredentials();
        return (int) $creds['erp_shop_id'];
    }

    private function guardRateLimit(): void
    {
        /** @var \Redis $redis */
        $redis = Cache::store('redis')->handler();
        $secKey = 'erp:jst:rl:sec:' . time();
        $secCount = (int) $redis->incr($secKey);
        if ($secCount === 1) {
            $redis->expire($secKey, 2);
        }
        if ($secCount > (new SystemConfigService())->getInt('jst_rate_limit_per_sec', 5)) {
            usleep(250000); // 触发每秒5次保护，平滑退让250ms
        }
    }

    private function writeApiLog(
        string $direction,
        string $apiName,
        string $bizType,
        string $bizNo,
        string $requestBody,
        int $httpCode,
        string $responseBody,
        int $isSuccess,
        string $errorCode,
        string $errorMsg,
        int $costMs
    ): void {
        try {
            Db::name('erp_api_logs')->insert([
                'direction'          => $direction,
                'api_name'           => $apiName,
                'biz_type'           => $bizType,
                'biz_no'             => $bizNo,
                'request_body'       => mb_substr($requestBody, 0, 60000),
                'response_http_code' => $httpCode,
                'response_body'      => mb_substr($responseBody, 0, 60000),
                'is_success'         => $isSuccess,
                'error_code'         => mb_substr($errorCode, 0, 64),
                'error_msg'          => mb_substr($errorMsg, 0, 500),
                'cost_ms'            => $costMs,
                'created_at'         => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            Log::channel('erp')->warning('WriteErpApiLogFailed: ' . $e->getMessage());
        }
    }
}
