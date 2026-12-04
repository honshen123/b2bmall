<?php

declare(strict_types=1);

namespace app\service\payment;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use app\integration\wechat\WechatPayV3Client;
use app\service\system\SystemConfigService;
use Throwable;

/**
 * 微信支付商户主体资质与后台动态配置完整性预检服务
 * 全部配置实时读取自「支付管理 -> 微信支付」及「系统设置 -> 微信小程序」
 */
final class WechatPayCapabilityService
{
    public function assertMiniappPayReady(): void
    {
        $report = $this->inspectReadiness(false);
        if (!$report['ready']) {
            throw new BusinessException(
                ErrorCode::PAYMENT_FAILED,
                '微信支付暂不可用：' . implode('；', $report['issues'])
            );
        }
    }

    public function assertProxyPayAllowed(): void
    {
        $this->assertMiniappPayReady();

        $cfg = new SystemConfigService();
        if (!$cfg->getBool('proxy_pay_miniapp_enabled', false)) {
            throw new BusinessException(ErrorCode::FORBIDDEN, '后台「支付管理 -> 微信支付」尚未启用小程序找人代付功能');
        }
        if (!$cfg->getBool('wxpay_merchant_jsapi_verified', false)) {
            throw new BusinessException(
                ErrorCode::FORBIDDEN,
                '请先在微信支付商户平台确认已开通小程序 JSAPI 并完成 AppID 绑定后，在后台「支付管理 -> 微信支付」开启资质确认开关'
            );
        }
    }

    /**
     * 供后台「支付管理 -> 微信支付」展示配置完备度与一键自检报告
     */
    public function inspectReadiness(bool $runCryptoSelfTest = false): array
    {
        $cfg = new SystemConfigService();
        $enabled = $cfg->getBool('wxpay_enabled', false);
        $mchid = trim($cfg->getString('wxpay_mchid', ''));
        $serialNo = trim($cfg->getString('wxpay_serial_no', ''));
        $apiV3Key = $cfg->getString('wxpay_api_v3_key', '');
        $privPem = trim($cfg->getString('wxpay_private_key_pem', ''));
        $platPem = trim($cfg->getString('wxpay_platform_cert_pem', ''));
        $payNotify = trim($cfg->getString('wxpay_pay_notify_url', ''));
        $appid = trim($cfg->getString('wx_miniapp_appid', ''));

        $checks = [
            'wxpay_enabled'        => $enabled,
            'mchid_configured'     => $mchid !== '',
            'serial_no_configured' => $serialNo !== '',
            'miniapp_appid_bound'  => $appid !== '',
            'api_v3_key_32bytes'   => strlen($apiV3Key) === 32,
            'private_key_valid'    => $privPem !== '' && @openssl_pkey_get_private($privPem) !== false,
            'platform_cert_valid'  => $platPem !== '' && @openssl_pkey_get_public($platPem) !== false,
            'pay_notify_https'     => str_starts_with(strtolower($payNotify), 'https://'),
        ];

        $issues = [];
        if (!$enabled) {
            $issues[] = '微信支付总开关未开启';
        }
        if (!$checks['mchid_configured']) {
            $issues[] = '商户号(mchid)未填写';
        }
        if (!$checks['serial_no_configured']) {
            $issues[] = '商户API证书序列号未填写';
        }
        if (!$checks['miniapp_appid_bound']) {
            $issues[] = '微信小程序 AppID 未配置';
        }
        if (!$checks['api_v3_key_32bytes']) {
            $issues[] = 'APIv3密钥未配置或长度非32字节';
        }
        if (!$checks['private_key_valid']) {
            $issues[] = '商户私钥 PEM 未上传或格式无效';
        }
        if (!$checks['platform_cert_valid']) {
            $issues[] = '微信支付平台证书/公钥 PEM 未上传或格式无效';
        }
        if (!$checks['pay_notify_https']) {
            $issues[] = '支付异步回调地址未配置合法 HTTPS URL';
        }

        if ($runCryptoSelfTest && empty($issues)) {
            try {
                $crypto = (new WechatPayV3Client($cfg))->selfCheckCrypto();
                $checks['rsa_sign_selftest'] = $crypto['rsa_sign_ok'];
                $checks['platform_pub_selftest'] = $crypto['platform_pub_ok'];
            } catch (Throwable $e) {
                $checks['rsa_sign_selftest'] = false;
                $issues[] = 'RSA 签名自检失败: ' . $e->getMessage();
            }
        }

        return [
            'ready'  => empty($issues),
            'checks' => $checks,
            'issues' => $issues,
        ];
    }
}
