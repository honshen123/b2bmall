<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Webhook;

use app\integration\Jushuitan\Repository\JushuitanIntegrationRepository;
use app\service\system\SystemConfigService;

/**
 * 聚水潭 ERP 物流消息推送独立验签、IP白名单与重放保护校验器（V14.7 安全加固版）
 * 严格安全红线：
 * 1. 严禁复用 OpenAPI app_secret 签名规则，独立校验 erp_credentials.webhook_secret；
 * 2. 正式环境 (prod) 必须同时配置 webhook_secret 与来源 IP 白名单 (jst_webhook_allowed_ips)，白名单为空直接拒绝；
 * 3. 支持消息时间戳重放窗口保护（默认 ±300 秒，可通过 jst_webhook_replay_window_seconds 配置）。
 */
final class JushuitanMessagePushVerifier
{
    public const DEFAULT_REPLAY_WINDOW_SECONDS = 300;

    public function __construct(
        private readonly JushuitanIntegrationRepository $integrationRepo = new JushuitanIntegrationRepository(),
        private readonly SystemConfigService $configService = new SystemConfigService()
    ) {
    }

    /**
     * 校验消息来源 IP 白名单、独立 webhook_secret、时间戳重放窗口与独立签名
     *
     * @return array{passed:bool, status:string, reason:string}
     */
    public function verify(string $env, string $sourceIp, array $headers, array $query, string $rawBody, ?int $nowTs = null): array
    {
        $envNorm = strtolower(trim($env));
        $isProd = ($envNorm === 'prod');

        // 1. 来源 IP 白名单校验（正式环境强制要求非空白名单；白名单为空直接拒绝）
        $allowedIps = array_values(array_filter(array_map(
            static fn ($ip): string => trim((string) $ip),
            $this->configService->getJsonArray('jst_webhook_allowed_ips', [])
        )));
        if ($isProd && empty($allowedIps)) {
            return [
                'passed' => false,
                'status' => 'FAILED',
                'reason' => '正式环境未配置聚水潭消息来源 IP 白名单(jst_webhook_allowed_ips)，拒绝接收消息',
            ];
        }
        if (!empty($allowedIps) && !in_array(trim($sourceIp), $allowedIps, true)) {
            return [
                'passed' => false,
                'status' => 'FAILED',
                'reason' => "来源 IP {$sourceIp} 不在后台配置的聚水潭消息白名单中",
            ];
        }

        // 2. 读取独立的消息推送验签密钥（严禁复用 OpenAPI app_secret）
        $integration = $this->integrationRepo->getIntegration($envNorm);
        $creds = $this->integrationRepo->getDecryptedCredentials((int) $integration['id']);
        $webhookSecret = trim((string) ($creds['webhook_secret'] ?? ''));
        $openApiAppSecret = trim((string) ($creds['app_secret'] ?? ''));

        if ($webhookSecret === '') {
            if (!$isProd && $envNorm === 'sandbox' && $this->configService->getBool('jst_webhook_allow_sandbox_bypass', false)) {
                return ['passed' => true, 'status' => 'BYPASSED_SANDBOX', 'reason' => '沙箱联调显式放行'];
            }
            return [
                'passed' => false,
                'status' => 'FAILED',
                'reason' => '未配置独立的消息推送验签密钥 erp_credentials.webhook_secret（禁止混用 OpenAPI app_secret）',
            ];
        }
        if ($isProd && $openApiAppSecret !== '' && hash_equals($openApiAppSecret, $webhookSecret)) {
            return [
                'passed' => false,
                'status' => 'FAILED',
                'reason' => '正式环境禁止将 webhook_secret 与 OpenAPI app_secret 配置为相同密钥',
            ];
        }

        // 3. 读取签名模式并执行“签名覆盖的时间戳”防重放保护（绝不轻信未纳入签名的 Header）
        $verifyMode = strtolower($this->configService->getString('jst_webhook_sign_mode', 'md5_sorted_query_body'));
        $tsVal = $this->extractSignedTimestamp($verifyMode, $query, $rawBody);
        if ($tsVal !== null) {
            $window = max(30, $this->configService->getInt('jst_webhook_replay_window_seconds', self::DEFAULT_REPLAY_WINDOW_SECONDS));
            $now = $nowTs ?? time();
            if (abs($now - $tsVal) > $window) {
                return [
                    'passed' => false,
                    'status' => 'FAILED',
                    'reason' => sprintf('消息时间戳超出允许重放窗口(±%d秒)，疑似重放攻击已拒绝', $window),
                ];
            }
        } elseif ($isProd) {
            return [
                'passed' => false,
                'status' => 'FAILED',
                'reason' => '正式环境缺少纳入签名保护的消息时间戳(timestamp/ts)，拒绝处理',
            ];
        }

        // 4. 独立消息签名校验（保留官方原签名算法，不擅自篡改）
        $incomingSign = $this->extractSignature($headers, $query);
        if ($incomingSign === '') {
            return [
                'passed' => false,
                'status' => 'FAILED',
                'reason' => '消息推送缺少签名参数',
            ];
        }

        $expected = $this->computeExpectedSignature($verifyMode, $webhookSecret, $query, $rawBody);

        if (!hash_equals(strtolower($expected), strtolower($incomingSign))) {
            return [
                'passed' => false,
                'status' => 'FAILED',
                'reason' => '消息推送独立签名校验不通过',
            ];
        }

        return ['passed' => true, 'status' => 'PASSED', 'reason' => 'OK'];
    }

    /**
     * 供单元测试直接验证独立签名计算逻辑
     */
    public function computeExpectedSignature(string $mode, string $webhookSecret, array $query, string $rawBody): string
    {
        if ($mode === 'hmac_sha256') {
            return hash_hmac('sha256', $rawBody, $webhookSecret);
        }

        // 默认：按 Query 键名 ASCII 升序（排除 sign）拼接 webhookSecret + k1v1... + rawBody 后 MD5
        $filtered = [];
        foreach ($query as $k => $v) {
            $ks = (string) $k;
            if ($ks === '' || $ks === 'sign' || $v === null || (string) $v === '') {
                continue;
            }
            $filtered[$ks] = (string) $v;
        }
        ksort($filtered, SORT_STRING);
        $base = $webhookSecret;
        foreach ($filtered as $k => $v) {
            $base .= $k . $v;
        }
        $base .= $rawBody;
        return strtolower(md5($base));
    }

    private function extractSignature(array $headers, array $query): string
    {
        if (!empty($query['sign'])) {
            return trim((string) $query['sign']);
        }
        foreach ($headers as $k => $v) {
            if (in_array(strtolower((string) $k), ['x-jst-sign', 'sign', 'x-signature'], true)) {
                return trim(is_array($v) ? (string) ($v[0] ?? '') : (string) $v);
            }
        }
        return '';
    }

    /**
     * 仅从已纳入当前签名算法保护范围的字段中提取时间戳（绝不读取未参与签名的裸 HTTP Header）
     * - md5_sorted_query_body: 签名覆盖全部 query 参数 + rawBody，因此仅信任 query['timestamp'] / query['ts'] 或 rawBody 内时间戳
     * - hmac_sha256: 签名覆盖完整 rawBody，因此仅信任 rawBody JSON 内的 timestamp / ts
     */
    private function extractSignedTimestamp(string $verifyMode, array $query, string $rawBody): ?int
    {
        if ($verifyMode !== 'hmac_sha256') {
            foreach (['timestamp', 'ts'] as $k) {
                if (isset($query[$k]) && is_numeric($query[$k])) {
                    $v = (int) $query[$k];
                    return $v > 9999999999 ? (int) floor($v / 1000) : $v;
                }
            }
        }
        $decoded = json_decode($rawBody, true);
        if (is_array($decoded)) {
            foreach (['timestamp', 'ts'] as $k) {
                if (isset($decoded[$k]) && is_numeric($decoded[$k])) {
                    $v = (int) $decoded[$k];
                    return $v > 9999999999 ? (int) floor($v / 1000) : $v;
                }
            }
        }
        return null;
    }
}
