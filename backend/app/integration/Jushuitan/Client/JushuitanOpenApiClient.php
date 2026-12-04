<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Client;

use app\integration\Jushuitan\Auth\JushuitanTokenManager;
use app\integration\Jushuitan\Exception\JushuitanApiException;
use app\integration\Jushuitan\Repository\JushuitanIntegrationRepository;
use app\integration\Jushuitan\Repository\JushuitanSyncTaskRepository;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use Throwable;

/**
 * 聚水潭新版开放平台 OpenAPI 统一公共客户端
 * 严格规范：
 * 1. 仅允许 POST + Content-Type: application/x-www-form-urlencoded;charset=UTF-8；
 * 2. 公共参数固定为 app_key / access_token / timestamp / version / charset / sign / biz；
 * 3. biz 必须为合法 JSON 字符串，禁止将业务参数放入 URL Query；
 * 4. 统一限流、识别 HTTP 状态码与业务 code、区分网络超时异常、自动记录脱敏审计日志。
 */
final class JushuitanOpenApiClient
{
    public function __construct(
        private readonly JushuitanIntegrationRepository $integrationRepo = new JushuitanIntegrationRepository(),
        private readonly JushuitanSyncTaskRepository $taskRepo = new JushuitanSyncTaskRepository(),
        private readonly JushuitanSigner $signer = new JushuitanSigner(),
        private readonly JushuitanRateLimiter $rateLimiter = new JushuitanRateLimiter(),
        private readonly ?JushuitanTokenManager $tokenManager = null,
        private readonly ?ClientInterface $httpClient = null
    ) {
    }

    /**
     * 发起新版 OpenAPI 请求
     *
     * @param string $apiPath 接口路径（例如 /open/jushuitan/orders/upload，禁止携带业务 Query 参数）
     * @param array<int|string, mixed> $biz 业务参数数组（将自动编码为 JSON 字符串）
     * @param string $bizType 审计分类（ORDER/INVENTORY/OUTBOUND/AFTERSALE/ITEM）
     * @param string $bizNo 业务单号
     * @param string|null $env 环境覆盖（sandbox | prod；为空则取当前激活环境）
     * @param int $taskId 关联异步任务 ID
     */
    public function post(
        string $apiPath,
        array $biz,
        string $bizType = 'COMMON',
        string $bizNo = '',
        ?string $env = null,
        int $taskId = 0
    ): OpenApiResponse {
        // 严禁将业务参数拼接到 URL Query
        if (str_contains($apiPath, '?')) {
            throw new JushuitanApiException('禁止在聚水潭新版 OpenAPI 路径中拼接 URL Query 参数', $apiPath);
        }

        $integration = $this->integrationRepo->getIntegration($env);
        $integrationId = (int) $integration['id'];
        $envNorm = (string) $integration['env'];

        // 1. 统一限流保护（按商家实际权限包配置）
        $this->rateLimiter->acquire(
            $envNorm,
            $integrationId,
            (int) ($integration['rate_limit_per_sec'] ?? 5),
            (int) ($integration['rate_limit_per_min'] ?? 100)
        );

        // 2. 读取加密凭据与有效动态 Token
        $creds = $this->integrationRepo->getDecryptedCredentials($integrationId);
        if (!$creds || $creds['app_key'] === '' || $creds['app_secret'] === '') {
            throw new JushuitanApiException("环境 [{$envNorm}] 缺少聚水潭 app_key 或 app_secret", $apiPath);
        }

        $tokenMgr = $this->tokenManager ?? new JushuitanTokenManager($this->integrationRepo, $this->taskRepo);
        $accessToken = $tokenMgr->getValidAccessToken($envNorm);

        // 3. 构造标准新版 OpenAPI 公共参数（绝不混入奇门参数）
        $bizJson = $this->signer->encodeBiz($biz);
        $formParams = [
            'app_key'      => (string) $creds['app_key'],
            'access_token' => $accessToken,
            'timestamp'    => (string) time(),
            'version'      => (string) (($integration['api_version'] ?? '') ?: '2'),
            'charset'      => (string) (($integration['charset'] ?? '') ?: 'utf-8'),
            'biz'          => $bizJson,
        ];
        $formParams['sign'] = $this->signer->sign((string) $creds['app_secret'], $formParams);

        $headers = [
            'Content-Type' => 'application/x-www-form-urlencoded;charset=UTF-8',
            'Accept'       => 'application/json',
            'User-Agent'   => 'B2B-Mall-JstOpenApi-PHP83/2.0',
        ];

        $client = $this->httpClient ?? new Client([
            'base_uri'        => rtrim((string) $integration['base_url'], '/'),
            'connect_timeout' => (int) ($integration['connect_timeout'] ?? 5),
            'timeout'         => (int) ($integration['read_timeout'] ?? 15),
        ]);

        $started = microtime(true);
        try {
            $httpResp = $client->request('POST', $apiPath, [
                'headers'     => $headers,
                'form_params' => $formParams,
                'http_errors' => false,
            ]);
            $httpStatus = $httpResp->getStatusCode();
            $rawBody = (string) $httpResp->getBody();
            $costMs = (int) round((microtime(true) - $started) * 1000);
        } catch (ConnectException $e) {
            $costMs = (int) round((microtime(true) - $started) * 1000);
            $this->taskRepo->logSyncCall(
                $integrationId, $envNorm, $taskId, 'OUTBOUND', $apiPath, $bizType, $bizNo,
                0, 'NETWORK_TIMEOUT', false, $headers, $formParams, '', $e->getMessage(), $costMs
            );
            throw new JushuitanApiException(
                '聚水潭 OpenAPI 网络连接超时（请先核实上游是否已收单，禁止盲目重复创建）: ' . $e->getMessage(),
                apiPath: $apiPath,
                httpStatus: 0,
                bizCode: 'NETWORK_TIMEOUT',
                isTimeout: true,
                previous: $e
            );
        } catch (Throwable $e) {
            $costMs = (int) round((microtime(true) - $started) * 1000);
            $isTimeout = str_contains(strtolower($e->getMessage()), 'timed out') || str_contains(strtolower($e->getMessage()), 'curl error 28');
            $this->taskRepo->logSyncCall(
                $integrationId, $envNorm, $taskId, 'OUTBOUND', $apiPath, $bizType, $bizNo,
                0, $isTimeout ? 'NETWORK_TIMEOUT' : 'HTTP_ERROR', false, $headers, $formParams, '', $e->getMessage(), $costMs
            );
            throw new JushuitanApiException(
                '聚水潭 OpenAPI 请求异常: ' . $e->getMessage(),
                apiPath: $apiPath,
                httpStatus: 0,
                bizCode: $isTimeout ? 'NETWORK_TIMEOUT' : 'HTTP_ERROR',
                isTimeout: $isTimeout,
                previous: $e
            );
        }

        $decoded = json_decode($rawBody, true);
        $bizCode = is_array($decoded) && isset($decoded['code']) ? (int) $decoded['code'] : -1;
        $bizMsg = is_array($decoded) ? (string) ($decoded['msg'] ?? '') : '响应非合法JSON';
        $data = is_array($decoded) ? ($decoded['data'] ?? null) : null;

        $responseObj = new OpenApiResponse($httpStatus, $bizCode, $bizMsg, $data, $rawBody, $costMs);

        $this->taskRepo->logSyncCall(
            $integrationId,
            $envNorm,
            $taskId,
            'OUTBOUND',
            $apiPath,
            $bizType,
            $bizNo,
            $httpStatus,
            (string) $bizCode,
            $responseObj->isSuccess(),
            $headers,
            $formParams,
            $rawBody,
            $responseObj->isSuccess() ? '' : "HTTP {$httpStatus} / code={$bizCode}: {$bizMsg}",
            $costMs
        );

        // 若识别为 Token 失效，立即触发熔断与重授权提醒
        if ($responseObj->isTokenInvalid()) {
            $tokenMgr->handleRuntimeTokenInvalid($envNorm, $bizMsg);
            throw new JushuitanApiException(
                "聚水潭 OpenAPI 返回 Token 失效(code={$bizCode}): {$bizMsg}",
                apiPath: $apiPath,
                httpStatus: $httpStatus,
                bizCode: (string) $bizCode,
                isTokenError: true,
                rawBody: $rawBody
            );
        }

        if ($httpStatus < 200 || $httpStatus >= 300) {
            throw new JushuitanApiException(
                "聚水潭 OpenAPI HTTP 状态异常({$httpStatus}): {$bizMsg}",
                apiPath: $apiPath,
                httpStatus: $httpStatus,
                bizCode: (string) $bizCode,
                rawBody: $rawBody
            );
        }

        return $responseObj;
    }
}
