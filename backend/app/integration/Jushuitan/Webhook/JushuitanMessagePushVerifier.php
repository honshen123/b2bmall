<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Webhook;

use app\integration\Jushuitan\Repository\JushuitanIntegrationRepository;
use app\service\system\SystemConfigService;

/**
 * 聚水潭 ERP 物流消息推送独立验签与来源校验器
 * 严格安全红线：
 * 1. 严禁直接套用新版 OpenAPI 请求的 app_secret MD5 签名规则；
 * 2. 独立校验来源 IP 白名单 + erp_credentials.webhook_secret（独立于 OpenAPI app_secret）；
 * 3. 若商家尚未在后台配置已启用消息通道对应的 webhook_secret 与验签模式，拒绝伪造验签规则。
 */
final class JushuitanMessagePushVerifier
{
    public function __construct(
        private readonly JushuitanIntegrationRepository $integrationRepo = new JushuitanIntegrationRepository(),
        private readonly SystemConfigService $configService = new SystemConfigService()
    ) {
    }

    /**
     * 校验消息来源与独立签名
     *
     * @return array{passed:bool, status:string, reason:string}
     */
    public function verify(string $env, string $sourceIp, array $headers, array $query, string $rawBody): array
    {
        // 1. 来源 IP 白名单校验（后台配置后强制生效）
        $allowedIps = $this->configService->getJsonArray('jst_webhook_allowed_ips', []);
        if (!empty($allowedIps) && !in_array($sourceIp, $allowedIps, true)) {
            return [
                'passed' => false,
                'status' => 'FAILED',
                'reason' => "来源 IP {$sourceIp} 不在后台配置的聚水潭消息白名单中",
            ];
        }

        // 2. 读取独立的消息推送验签密钥（绝不复用 OpenAPI app_secret）
        $integration = $this->integrationRepo->getIntegration($env);
        $creds = $this->integrationRepo->getDecryptedCredentials((int) $integration['id']);
        $webhookSecret = trim((string) ($creds['webhook_secret'] ?? ''));

        if ($webhookSecret === '') {
            // 沙箱联调若显式允许无密钥放行则标记 BYPASSED_SANDBOX，正式环境严禁无密钥放行
            if (strtolower($env) === 'sandbox' && $this->configService->getBool('jst_webhook_allow_sandbox_bypass', false)) {
                return ['passed' => true, 'status' => 'BYPASSED_SANDBOX', 'reason' => '沙箱联调显式放行'];
            }
            return [
                'passed' => false,
                'status' => 'FAILED',
                'reason' => '未配置独立的消息推送验签密钥 erp_credentials.webhook_secret（禁止混用 OpenAPI app_secret）',
            ];
        }

        $incomingSign = $this->extractSignature($headers, $query);
        if ($incomingSign === '') {
            return [
                'passed' => false,
                'status' => 'FAILED',
                'reason' => '消息推送缺少签名参数',
            ];
        }

        // 校验独立消息签名（支持标准 HMAC-SHA256 / 排序 MD5 两种官方常见消息校验模式，按后台配置切换）
        $verifyMode = strtolower($this->configService->getString('jst_webhook_sign_mode', 'md5_sorted_query_body'));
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
}
