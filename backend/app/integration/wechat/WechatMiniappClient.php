<?php

declare(strict_types=1);

namespace app\integration\wechat;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use app\service\system\SystemConfigService;
use GuzzleHttp\Client;
use think\facade\Cache;
use think\facade\Log;
use Throwable;

/**
 * 微信小程序开放接口客户端（100% 后台动态配置驱动）
 */
final class WechatMiniappClient
{
    private Client $http;
    private string $appid;
    private string $secret;

    public function __construct(?SystemConfigService $cfg = null)
    {
        $cfg = $cfg ?? new SystemConfigService();
        $this->appid = trim($cfg->getString('wx_miniapp_appid', ''));
        $this->secret = trim($cfg->getString('wx_miniapp_secret', ''));
        $this->http = new Client([
            'base_uri' => $cfg->getString('wx_miniapp_api_base', 'https://api.weixin.qq.com'),
            'timeout'  => max(3, $cfg->getInt('wx_miniapp_timeout', 10)),
        ]);
    }

    public function code2Session(string $code): array
    {
        $this->ensureConfigured();

        try {
            $resp = $this->http->get('/sns/jscode2session', [
                'query' => [
                    'appid'      => $this->appid,
                    'secret'     => $this->secret,
                    'js_code'    => $code,
                    'grant_type' => 'authorization_code',
                ],
            ]);
            $data = json_decode((string) $resp->getBody(), true) ?: [];
        } catch (Throwable $e) {
            Log::error('WechatCode2SessionHttpError', ['error' => $e->getMessage()]);
            throw new BusinessException(ErrorCode::INTERNAL_ERROR, '微信登录接口通信失败');
        }

        if (!empty($data['errcode']) || empty($data['openid'])) {
            Log::warning('WechatCode2SessionFailed', ['resp' => $data]);
            throw new BusinessException(
                ErrorCode::UNAUTHORIZED,
                '微信授权凭证无效: ' . (string) ($data['errmsg'] ?? 'unknown')
            );
        }

        return [
            'appid'       => $this->appid,
            'openid'      => (string) $data['openid'],
            'unionid'     => (string) ($data['unionid'] ?? ''),
            'session_key' => (string) ($data['session_key'] ?? ''),
        ];
    }

    public function getPhoneNumber(string $phoneCode): string
    {
        $accessToken = $this->getAccessToken();

        try {
            $resp = $this->http->post('/wxa/business/getuserphonenumber', [
                'query' => ['access_token' => $accessToken],
                'json'  => ['code' => $phoneCode],
            ]);
            $data = json_decode((string) $resp->getBody(), true) ?: [];
        } catch (Throwable $e) {
            Log::error('WechatGetPhoneHttpError', ['error' => $e->getMessage()]);
            throw new BusinessException(ErrorCode::INTERNAL_ERROR, '获取微信手机号失败');
        }

        if ((int) ($data['errcode'] ?? -1) !== 0 || empty($data['phone_info']['purePhoneNumber'])) {
            Log::warning('WechatGetPhoneFailed', ['resp' => $data]);
            throw new BusinessException(
                ErrorCode::BAD_REQUEST,
                '微信手机号授权失败: ' . (string) ($data['errmsg'] ?? 'unknown')
            );
        }

        return (string) $data['phone_info']['purePhoneNumber'];
    }

    public function getAccessToken(): string
    {
        $this->ensureConfigured();
        $cacheKey = 'wechat:miniapp:access_token:' . $this->appid;
        $cached = Cache::store('redis')->get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        try {
            $resp = $this->http->get('/cgi-bin/token', [
                'query' => [
                    'grant_type' => 'client_credential',
                    'appid'      => $this->appid,
                    'secret'     => $this->secret,
                ],
            ]);
            $data = json_decode((string) $resp->getBody(), true) ?: [];
        } catch (Throwable $e) {
            Log::error('WechatAccessTokenHttpError', ['error' => $e->getMessage()]);
            throw new BusinessException(ErrorCode::INTERNAL_ERROR, '获取微信AccessToken失败');
        }

        if (empty($data['access_token'])) {
            throw new BusinessException(
                ErrorCode::INTERNAL_ERROR,
                '微信AccessToken获取异常: ' . (string) ($data['errmsg'] ?? 'unknown')
            );
        }

        $ttl = max(300, (int) ($data['expires_in'] ?? 7200) - 300);
        Cache::store('redis')->set($cacheKey, (string) $data['access_token'], $ttl);
        return (string) $data['access_token'];
    }

    private function ensureConfigured(): void
    {
        if ($this->appid === '' || $this->secret === '') {
            throw new BusinessException(ErrorCode::INTERNAL_ERROR, '请在后台「系统设置 -> 微信与短信」配置微信小程序 AppID 与 AppSecret');
        }
    }
}
