<?php

declare(strict_types=1);

namespace app\integration\wechat;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use app\service\system\SystemConfigService;
use GuzzleHttp\Client;
use think\facade\Log;
use Throwable;

/**
 * 微信支付 API v3 官方规范适配器（100% 后台动态配置驱动）
 * 每次实例化从 SystemConfigService (Redis+AES-256-GCM DB) 实时加载：
 * - 商户号、证书序列号、APIv3 密钥、商户私钥 PEM 内容、微信支付平台证书/公钥 PEM 内容
 * - 无需在服务器放置静态密钥配置文件，后台「支付管理 -> 微信支付」修改即热生效
 */
final class WechatPayV3Client
{
    private Client $http;
    private string $mchid;
    private string $serialNo;
    private string $privateKeyPem;
    private string $apiV3Key;
    private string $platformCertPem;
    private string $platformPubKeyId;

    public function __construct(?SystemConfigService $cfg = null)
    {
        $cfg = $cfg ?? new SystemConfigService();

        $this->mchid = trim($cfg->getString('wxpay_mchid', ''));
        $this->serialNo = trim($cfg->getString('wxpay_serial_no', ''));
        $this->privateKeyPem = trim($cfg->getString('wxpay_private_key_pem', ''));
        $this->apiV3Key = $cfg->getString('wxpay_api_v3_key', '');
        $this->platformCertPem = trim($cfg->getString('wxpay_platform_cert_pem', ''));
        $this->platformPubKeyId = trim($cfg->getString('wxpay_platform_pub_key_id', ''));

        $this->http = new Client([
            'base_uri' => $cfg->getString('wxpay_api_base', 'https://api.mch.weixin.qq.com'),
            'timeout'  => max(3, $cfg->getInt('wxpay_timeout_seconds', 15)),
        ]);
    }

    /**
     * JSAPI / 小程序下单 (/v3/pay/transactions/jsapi) 并生成前端调起签名参数
     */
    public function jsapiPrepay(
        string $appid,
        string $outTradeNo,
        int $totalFen,
        string $description,
        string $payerOpenid,
        string $notifyUrl,
        string $timeExpireIso8601 = ''
    ): array {
        $payload = [
            'appid'        => $appid,
            'mchid'        => $this->mchid,
            'description'  => mb_substr($description, 0, 120),
            'out_trade_no' => $outTradeNo,
            'notify_url'   => $notifyUrl,
            'amount'       => ['total' => $totalFen, 'currency' => 'CNY'],
            'payer'        => ['openid' => $payerOpenid],
        ];
        if ($timeExpireIso8601 !== '') {
            $payload['time_expire'] = $timeExpireIso8601;
        }

        $body = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $resp = $this->request('POST', '/v3/pay/transactions/jsapi', $body);
        $prepayId = (string) ($resp['prepay_id'] ?? '');
        if ($prepayId === '') {
            throw new BusinessException(ErrorCode::PAYMENT_FAILED, '微信预下单未返回 prepay_id');
        }

        return [
            'prepay_id'  => $prepayId,
            'pay_params' => $this->buildClientPayParams($appid, $prepayId),
        ];
    }

    /**
     * 主动查询商户订单支付状态 (/v3/pay/transactions/out-trade-no/{out_trade_no})
     */
    public function queryByOutTradeNo(string $outTradeNo): array
    {
        $path = "/v3/pay/transactions/out-trade-no/{$outTradeNo}?mchid={$this->mchid}";
        return $this->request('GET', $path, '');
    }

    /**
     * 微信支付原路退款申请 (/v3/refund/domestic/refunds)
     */
    public function createRefund(
        string $outTradeNo,
        string $outRefundNo,
        int $refundFen,
        int $totalFen,
        string $reason,
        string $notifyUrl
    ): array {
        $payload = [
            'out_trade_no'  => $outTradeNo,
            'out_refund_no' => $outRefundNo,
            'reason'        => mb_substr($reason, 0, 80),
            'notify_url'    => $notifyUrl,
            'amount'        => [
                'refund'   => $refundFen,
                'total'    => $totalFen,
                'currency' => 'CNY',
            ],
        ];
        return $this->request('POST', '/v3/refund/domestic/refunds', (string) json_encode($payload, JSON_UNESCAPED_UNICODE));
    }

    /**
     * 主动查询微信退款单状态 (/v3/refund/domestic/refunds/{out_refund_no})
     */
    public function queryRefundByOutRefundNo(string $outRefundNo): array
    {
        $path = "/v3/refund/domestic/refunds/{$outRefundNo}";
        return $this->request('GET', $path, '');
    }

    /**
     * 微信回调通知验签 + AEAD_AES_256_GCM 密文解密
     */
    public function verifyAndDecryptNotify(array $headers, string $rawBody): array
    {
        $normalized = [];
        foreach ($headers as $k => $v) {
            $normalized[strtolower((string) $k)] = is_array($v) ? (string) ($v[0] ?? '') : (string) $v;
        }

        $timestamp = $normalized['wechatpay-timestamp'] ?? '';
        $nonce = $normalized['wechatpay-nonce'] ?? '';
        $signature = $normalized['wechatpay-signature'] ?? '';
        $incomingSerial = $normalized['wechatpay-serial'] ?? '';

        if ($timestamp === '' || $nonce === '' || $signature === '') {
            throw new BusinessException(ErrorCode::PAYMENT_FAILED, '缺少微信支付回调签名头', null, 401);
        }

        if (abs(time() - (int) $timestamp) > 300) {
            throw new BusinessException(ErrorCode::PAYMENT_FAILED, '微信回调时间戳超时，疑似重放攻击', null, 401);
        }

        // 若后台配置了新版微信支付公钥ID，校验回调头 Wechatpay-Serial 一致性
        if ($this->platformPubKeyId !== '' && $incomingSerial !== '' && $incomingSerial !== $this->platformPubKeyId) {
            Log::channel('payment')->warning('WechatPaySerialMismatch', [
                'expected' => $this->platformPubKeyId,
                'received' => $incomingSerial,
            ]);
        }

        $signMessage = "{$timestamp}\n{$nonce}\n{$rawBody}\n";
        $pubKey = $this->loadPlatformPublicKey();
        $ok = openssl_verify($signMessage, base64_decode($signature, true) ?: '', $pubKey, OPENSSL_ALGO_SHA256);
        if ($ok !== 1) {
            throw new BusinessException(ErrorCode::PAYMENT_FAILED, '微信支付回调验签失败', null, 401);
        }

        $envelope = json_decode($rawBody, true);
        if (!is_array($envelope) || empty($envelope['resource'])) {
            throw new BusinessException(ErrorCode::PAYMENT_FAILED, '微信回调报文结构异常', null, 400);
        }

        $resource = $envelope['resource'];
        $decrypted = $this->decryptAesGcm(
            (string) ($resource['ciphertext'] ?? ''),
            (string) ($resource['nonce'] ?? ''),
            (string) ($resource['associated_data'] ?? '')
        );

        $data = json_decode($decrypted, true);
        if (!is_array($data)) {
            throw new BusinessException(ErrorCode::PAYMENT_FAILED, '微信回调解密结果非合法JSON', null, 400);
        }

        return [
            'event_type' => (string) ($envelope['event_type'] ?? ''),
            'resource'   => $data,
        ];
    }

    /**
     * 供后台「一键配置自检」调用的本地 RSA 签名与平台公钥加载演练
     */
    public function selfCheckCrypto(): array
    {
        $sig = $this->rsaSign('B2B-MALL-SELF-CHECK-' . time());
        $pub = $this->loadPlatformPublicKey();
        return [
            'rsa_sign_ok'     => $sig !== '',
            'platform_pub_ok' => $pub instanceof \OpenSSLAsymmetricKey,
        ];
    }

    private function request(string $method, string $path, string $body): array
    {
        $authHeader = $this->buildAuthorizationHeader($method, $path, $body);
        try {
            $options = [
                'headers' => [
                    'Authorization' => $authHeader,
                    'Accept'        => 'application/json',
                    'Content-Type'  => 'application/json',
                    'User-Agent'    => 'B2B-Mall-PHP83/1.0',
                ],
            ];
            if ($body !== '') {
                $options['body'] = $body;
            }
            $resp = $this->http->request($method, $path, $options);
            return json_decode((string) $resp->getBody(), true) ?: [];
        } catch (Throwable $e) {
            Log::channel('payment')->error('WechatPayV3RequestError', [
                'method' => $method,
                'path'   => $path,
                'error'  => $e->getMessage(),
            ]);
            throw new BusinessException(ErrorCode::PAYMENT_FAILED, '微信支付接口通信失败: ' . $e->getMessage());
        }
    }

    private function buildAuthorizationHeader(string $method, string $path, string $body): string
    {
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $message = "{$method}\n{$path}\n{$timestamp}\n{$nonce}\n{$body}\n";
        $signature = $this->rsaSign($message);

        return sprintf(
            'WECHATPAY2-SHA256-RSA2048 mchid="%s",nonce_str="%s",timestamp="%s",serial_no="%s",signature="%s"',
            $this->mchid,
            $nonce,
            $timestamp,
            $this->serialNo,
            $signature
        );
    }

    private function buildClientPayParams(string $appid, string $prepayId): array
    {
        $timeStamp = (string) time();
        $nonceStr = bin2hex(random_bytes(16));
        $package = "prepay_id={$prepayId}";
        $message = "{$appid}\n{$timeStamp}\n{$nonceStr}\n{$package}\n";

        return [
            'timeStamp' => $timeStamp,
            'nonceStr'  => $nonceStr,
            'package'   => $package,
            'signType'  => 'RSA',
            'paySign'   => $this->rsaSign($message),
        ];
    }

    private function rsaSign(string $message): string
    {
        $pem = $this->resolvePemContent($this->privateKeyPem, '商户私钥');
        $privateKey = @openssl_pkey_get_private($pem);
        if ($privateKey === false) {
            throw new BusinessException(ErrorCode::INTERNAL_ERROR, '后台配置的微信支付商户私钥无法解析，请重新上传 apiclient_key.pem');
        }
        $signature = '';
        if (!openssl_sign($message, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new BusinessException(ErrorCode::INTERNAL_ERROR, '微信支付 RSA-SHA256 签名失败');
        }
        return base64_encode($signature);
    }

    private function loadPlatformPublicKey(): \OpenSSLAsymmetricKey
    {
        $pem = $this->resolvePemContent($this->platformCertPem, '微信支付平台证书/公钥');
        $key = @openssl_pkey_get_public($pem);
        if ($key === false) {
            throw new BusinessException(ErrorCode::INTERNAL_ERROR, '后台配置的微信支付平台证书/公钥无法解析');
        }
        return $key;
    }

    /**
     * 支持后台直接保存的 PEM 文本（首选），同时向下兼容服务器本地文件路径
     */
    private function resolvePemContent(string $raw, string $label): string
    {
        if ($raw === '') {
            throw new BusinessException(ErrorCode::INTERNAL_ERROR, "请在后台「支付管理 -> 微信支付」中配置{$label}");
        }
        if (str_contains($raw, '-----BEGIN ')) {
            return $raw;
        }
        if (is_file($raw)) {
            return (string) file_get_contents($raw);
        }
        throw new BusinessException(ErrorCode::INTERNAL_ERROR, "{$label}配置无效，请上传标准 PEM 内容");
    }

    private function decryptAesGcm(string $ciphertextB64, string $nonce, string $associatedData): string
    {
        if (strlen($this->apiV3Key) !== 32) {
            throw new BusinessException(ErrorCode::INTERNAL_ERROR, '后台配置的微信支付 APIv3 密钥长度必须为 32 字节');
        }
        $raw = base64_decode($ciphertextB64, true);
        if ($raw === false || strlen($raw) <= 16) {
            throw new BusinessException(ErrorCode::PAYMENT_FAILED, '微信回调密文损坏');
        }
        $tag = substr($raw, -16);
        $cipher = substr($raw, 0, -16);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', $this->apiV3Key, OPENSSL_RAW_DATA, $nonce, $tag, $associatedData);
        if ($plain === false) {
            throw new BusinessException(ErrorCode::PAYMENT_FAILED, '微信回调密文解密失败');
        }
        return $plain;
    }
}
