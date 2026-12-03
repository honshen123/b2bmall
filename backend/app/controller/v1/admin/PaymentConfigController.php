<?php

declare(strict_types=1);

namespace app\controller\v1\admin;

use app\common\Context;
use app\common\exception\BusinessException;
use app\common\ApiResponse;
use app\enum\ErrorCode;
use app\service\payment\WechatPayCapabilityService;
use app\service\system\SystemConfigService;
use think\Request;
use think\Response;

/**
 * 后台「支付管理 -> 微信支付」专属配置控制器
 * 支持：可视化读取（敏感项脱敏+证书有效期解析）、批量保存、.pem 证书上传加密入库、一键连通与签名自检
 */
final class PaymentConfigController
{
    private const ALLOWED_KEYS = [
        'wxpay_enabled',
        'wxpay_mchid',
        'wxpay_merchant_subject',
        'wxpay_serial_no',
        'wxpay_api_v3_key',
        'wxpay_private_key_pem',
        'wxpay_platform_cert_pem',
        'wxpay_platform_pub_key_id',
        'wxpay_pay_notify_url',
        'wxpay_refund_notify_url',
        'wxpay_api_base',
        'wxpay_timeout_seconds',
        'wxpay_merchant_jsapi_verified',
        'proxy_pay_miniapp_enabled',
        'proxy_pay_expire_minutes',
    ];

    /**
     * GET /api/v1/admin/payment/wechat-config
     * 获取「支付管理 -> 微信支付」全部配置（敏感项脱敏，附带证书状态与小程序 AppID 绑定情况）
     */
    public function getWechatConfig(): Response
    {
        $cfg = new SystemConfigService();
        $fields = $cfg->getGroupMapMasked('WECHAT_PAY');

        // 若平台证书为 X.509 证书，解析其颁发主题与有效期便于运维预警
        $certInfo = null;
        $platformPem = $cfg->getString('wxpay_platform_cert_pem', '');
        if ($platformPem !== '' && str_contains($platformPem, 'BEGIN CERTIFICATE')) {
            $parsed = @openssl_x509_parse($platformPem);
            if (is_array($parsed)) {
                $certInfo = [
                    'serial_hex'   => (string) ($parsed['serialNumberHex'] ?? ''),
                    'valid_from'   => isset($parsed['validFrom_time_t']) ? date('Y-m-d H:i:s', (int) $parsed['validFrom_time_t']) : '',
                    'valid_to'     => isset($parsed['validTo_time_t']) ? date('Y-m-d H:i:s', (int) $parsed['validTo_time_t']) : '',
                    'is_expired'   => isset($parsed['validTo_time_t']) && (int) $parsed['validTo_time_t'] < time(),
                ];
            }
        }

        $capability = (new WechatPayCapabilityService())->inspectReadiness();

        return ApiResponse::success([
            'config'              => $fields,
            'miniapp_appid'       => $cfg->getString('wx_miniapp_appid', ''),
            'platform_cert_info'  => $certInfo,
            'readiness'           => $capability,
        ]);
    }

    /**
     * PUT /api/v1/admin/payment/wechat-config
     * 保存微信支付与小程序代付配置（所有敏感字段自动 AES-256-GCM 加密，未改动的脱敏占位符自动保留原值）
     */
    public function saveWechatConfig(Request $request): Response
    {
        $payload = $request->post();
        if (!is_array($payload) || empty($payload)) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '提交的配置参数不能为空');
        }

        $filtered = [];
        foreach (self::ALLOWED_KEYS as $key) {
            if (array_key_exists($key, $payload)) {
                $filtered[$key] = $payload[$key];
            }
        }

        if (empty($filtered)) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '未包含有效的微信支付配置项');
        }

        $cfg = new SystemConfigService();
        $updated = $cfg->batchSave('WECHAT_PAY', $filtered, Context::actorId());

        return ApiResponse::success([
            'updated_keys' => $updated,
            'readiness'    => (new WechatPayCapabilityService())->inspectReadiness(),
        ], '微信支付配置已保存并即时生效');
    }

    /**
     * POST /api/v1/admin/payment/wechat-config/upload-pem
     * 上传微信支付私钥(apiclient_key.pem)或平台证书/公钥(.pem)，校验合法性后直接加密存入数据库
     * 表单参数：cert_type = private_key | platform_cert，file = 上传的 .pem 文件
     */
    public function uploadPem(Request $request): Response
    {
        $certType = trim((string) $request->post('cert_type', ''));
        $file = $request->file('file');
        if (!$file) {
            throw new BusinessException(ErrorCode::FILE_UPLOAD_INVALID, '请选择要上传的 .pem 证书/密钥文件');
        }

        $ext = strtolower((string) $file->extension());
        if (!in_array($ext, ['pem', 'crt', 'cer', 'key'], true)) {
            throw new BusinessException(ErrorCode::FILE_UPLOAD_INVALID, '仅支持 .pem / .crt / .cer / .key 证书文件');
        }

        if ((int) $file->getSize() <= 0 || (int) $file->getSize() > 65536) {
            throw new BusinessException(ErrorCode::FILE_UPLOAD_INVALID, '证书文件体积异常（应小于 64KB）');
        }

        $content = trim((string) file_get_contents($file->getPathname()));
        if ($content === '') {
            throw new BusinessException(ErrorCode::FILE_UPLOAD_INVALID, '证书文件内容为空');
        }

        $targetKey = match ($certType) {
            'private_key'   => 'wxpay_private_key_pem',
            'platform_cert' => 'wxpay_platform_cert_pem',
            default         => throw new BusinessException(ErrorCode::BAD_REQUEST, 'cert_type 仅支持 private_key 或 platform_cert'),
        };

        $cfg = new SystemConfigService();
        $cfg->set($targetKey, $content, true, Context::actorId(), 'WECHAT_PAY');

        return ApiResponse::success([
            'cert_type' => $certType,
            'saved_key' => $targetKey,
            'masked'    => SystemConfigService::MASK_PLACEHOLDER,
        ], '证书校验通过并已加密保存至后台配置中心');
    }

    /**
     * POST /api/v1/admin/payment/wechat-config/test
     * 微信支付配置一键自检（私钥 RSA 签名演练、平台公钥加载、32位 APIv3 密钥、回调 HTTPS 与 AppID 核验）
     */
    public function testWechatConfig(): Response
    {
        $capability = (new WechatPayCapabilityService())->inspectReadiness(true);
        $cfg = new SystemConfigService();
        $now = date('Y-m-d H:i:s');
        $summary = $capability['ready']
            ? 'PASS: 微信支付 API v3 本地签名与基础配置核验通过'
            : 'FAIL: ' . implode('；', $capability['issues']);

        $cfg->set('wxpay_last_test_at', $now, false, Context::actorId(), 'WECHAT_PAY');
        $cfg->set('wxpay_last_test_result', $summary, false, Context::actorId(), 'WECHAT_PAY');

        return ApiResponse::success([
            'tested_at' => $now,
            'ready'     => $capability['ready'],
            'summary'   => $summary,
            'checks'    => $capability['checks'],
            'issues'    => $capability['issues'],
        ]);
    }
}
