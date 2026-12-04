<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Auth;

use app\integration\Jushuitan\Client\JushuitanSigner;
use app\integration\Jushuitan\Exception\JushuitanTokenException;
use app\integration\Jushuitan\Repository\JushuitanIntegrationRepository;
use app\integration\Jushuitan\Repository\JushuitanSyncTaskRepository;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Throwable;

/**
 * 聚水潭新版开放平台授权初始化与 Token 刷新服务
 * 官方文档依据：
 * - 新版接入流程：https://openweb.jushuitan.com/doc?docId=2
 * - 商家自有商城获取/刷新 Token：https://openweb.jushuitan.com/doc?docId=23
 * - 公共请求严格使用 POST + application/x-www-form-urlencoded;charset=UTF-8
 */
final class JushuitanAuthService
{
    public const PATH_GET_INIT_TOKEN = '/openWeb/auth/getInitToken';
    public const PATH_REFRESH_TOKEN  = '/openWeb/auth/refreshToken';

    public function __construct(
        private readonly JushuitanIntegrationRepository $integrationRepo = new JushuitanIntegrationRepository(),
        private readonly JushuitanSyncTaskRepository $taskRepo = new JushuitanSyncTaskRepository(),
        private readonly JushuitanSigner $signer = new JushuitanSigner(),
        private readonly ?ClientInterface $httpClient = null
    ) {
    }

    /**
     * 商家自有商城初始化换取 access_token / refresh_token
     * 说明：不写死 30 天，严格依据官方返回 data.expires_in 动态保存有效期
     */
    public function initToken(string $env, string $code = ''): array
    {
        $integration = $this->integrationRepo->getIntegration($env);
        $creds = $this->integrationRepo->getDecryptedCredentials((int) $integration['id']);
        if (!$creds || $creds['app_key'] === '' || $creds['app_secret'] === '') {
            throw new JushuitanTokenException("环境 [{$env}] 尚未配置聚水潭 app_key / app_secret", 'CREDENTIALS_MISSING', true);
        }

        $params = [
            'app_key'    => $creds['app_key'],
            'timestamp'  => (string) time(),
            'grant_type' => 'authorization_code',
            'charset'    => (string) (($integration['charset'] ?? '') ?: 'utf-8'),
            'code'       => $code !== '' ? $code : bin2hex(random_bytes(3)),
        ];
        $params['sign'] = $this->signer->sign($creds['app_secret'], $params);

        $resp = $this->postAuthRequest($integration, self::PATH_GET_INIT_TOKEN, $params);
        $data = (array) ($resp['data'] ?? []);
        $accessToken = trim((string) ($data['access_token'] ?? ''));
        $refreshToken = trim((string) ($data['refresh_token'] ?? ''));
        $expiresIn = (int) ($data['expires_in'] ?? 0);

        if ($accessToken === '' || $expiresIn <= 0) {
            throw new JushuitanTokenException(
                '聚水潭 getInitToken 未返回有效的 access_token 或 expires_in，请核查官方授权响应',
                'INVALID_TOKEN_PAYLOAD',
                true
            );
        }

        $saved = $this->integrationRepo->saveTokenResult((int) $integration['id'], $accessToken, $refreshToken, $expiresIn, false);

        return [
            'env'               => $integration['env'],
            'token_ttl_seconds' => $saved['token_ttl_seconds'],
            'token_expires_at'  => $saved['token_expires_at'],
        ];
    }

    /**
     * 执行官方 refreshToken 调用并持久化动态有效期
     * 注意：并发分布式锁由 JushuitanTokenManager 统一持有，外部业务不应绕过 TokenManager 直接刷 Token
     */
    public function executeRefresh(
        array $integration,
        array $creds,
        ?string $fencingToken = null,
        ?int $fencingVersion = null,
        ?callable $lockStillValidCheck = null
    ): array {
        if (empty($creds['refresh_token'])) {
            throw new JushuitanTokenException('缺少 refresh_token，需在后台重新完成授权', 'REFRESH_TOKEN_MISSING', true);
        }

        $params = [
            'app_key'       => $creds['app_key'],
            'timestamp'     => (string) time(),
            'grant_type'    => 'refresh_token',
            'charset'       => (string) (($integration['charset'] ?? '') ?: 'utf-8'),
            'refresh_token' => $creds['refresh_token'],
            'scope'         => 'all',
        ];
        $params['sign'] = $this->signer->sign($creds['app_secret'], $params);

        $resp = $this->postAuthRequest($integration, self::PATH_REFRESH_TOKEN, $params);
        $data = (array) ($resp['data'] ?? []);
        $newAccessToken = trim((string) ($data['access_token'] ?? ''));
        $newRefreshToken = trim((string) ($data['refresh_token'] ?? $creds['refresh_token']));
        $expiresIn = (int) ($data['expires_in'] ?? 0);

        if ($newAccessToken === '' || $expiresIn <= 0) {
            throw new JushuitanTokenException('聚水潭 refreshToken 未返回有效的 access_token 或 expires_in', 'REFRESH_PAYLOAD_INVALID', true);
        }

        // 写库前二次校验分布式锁仍由当前 Worker 持有，失锁绝不覆写数据库
        if ($lockStillValidCheck !== null && !$lockStillValidCheck()) {
            return [
                'saved'             => false,
                'access_token'      => $newAccessToken,
                'token_ttl_seconds' => $expiresIn,
                'token_expires_at'  => date('Y-m-d H:i:s', time() + max(60, $expiresIn)),
            ];
        }

        $saved = $this->integrationRepo->saveTokenResult(
            (int) $integration['id'],
            $newAccessToken,
            $newRefreshToken,
            $expiresIn,
            true,
            $fencingToken,
            $fencingVersion
        );

        return [
            'saved'             => (bool) ($saved['saved'] ?? false),
            'access_token'      => $newAccessToken,
            'token_ttl_seconds' => $saved['token_ttl_seconds'],
            'token_expires_at'  => $saved['token_expires_at'],
        ];
    }

    private function postAuthRequest(array $integration, string $path, array $formParams): array
    {
        $started = microtime(true);
        $client = $this->httpClient ?? new Client([
            'base_uri'        => rtrim((string) $integration['base_url'], '/'),
            'connect_timeout' => (int) ($integration['connect_timeout'] ?? 5),
            'timeout'         => (int) ($integration['read_timeout'] ?? 15),
        ]);

        try {
            $response = $client->request('POST', $path, [
                'headers' => [
                    'Content-Type' => 'application/x-www-form-urlencoded;charset=UTF-8',
                    'Accept'       => 'application/json',
                ],
                'form_params' => $formParams,
                'http_errors' => false,
            ]);
            $httpStatus = $response->getStatusCode();
            $rawBody = (string) $response->getBody();
            $costMs = (int) round((microtime(true) - $started) * 1000);
        } catch (Throwable $e) {
            $costMs = (int) round((microtime(true) - $started) * 1000);
            $this->taskRepo->logSyncCall(
                (int) $integration['id'],
                (string) $integration['env'],
                0,
                'OUTBOUND',
                $path,
                'AUTH',
                (string) $integration['env'],
                0,
                'HTTP_EXCEPTION',
                false,
                [],
                $formParams,
                '',
                $e->getMessage(),
                $costMs
            );
            throw new JushuitanTokenException('聚水潭授权接口通信异常: ' . $e->getMessage(), 'HTTP_ERROR', false);
        }

        $decoded = json_decode($rawBody, true);
        $bizCode = is_array($decoded) && isset($decoded['code']) ? (int) $decoded['code'] : -1;
        $bizMsg = is_array($decoded) ? (string) ($decoded['msg'] ?? '') : '非合法JSON响应';
        $ok = $httpStatus >= 200 && $httpStatus < 300 && $bizCode === 0;

        $this->taskRepo->logSyncCall(
            (int) $integration['id'],
            (string) $integration['env'],
            0,
            'OUTBOUND',
            $path,
            'AUTH',
            (string) $integration['env'],
            $httpStatus,
            (string) $bizCode,
            $ok,
            ['Content-Type' => 'application/x-www-form-urlencoded;charset=UTF-8'],
            $formParams,
            $rawBody,
            $ok ? '' : $bizMsg,
            $costMs
        );

        if (!$ok) {
            $lower = mb_strtolower($bizMsg);
            $reauth = str_contains($lower, '过期') || str_contains($lower, 'expired') || str_contains($lower, 'invalid');
            throw new JushuitanTokenException(
                "聚水潭授权接口返回失败(HTTP {$httpStatus}, code={$bizCode}): {$bizMsg}",
                'AUTH_API_FAILED',
                $reauth
            );
        }

        return (array) $decoded;
    }
}
