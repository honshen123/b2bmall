<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Legacy;

use app\service\system\SystemConfigService;
use app\common\exception\BusinessException;
use app\common\service\CryptoService;
use app\enum\ErrorCode;
use GuzzleHttp\Client;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 聚水潭开放平台授权与 30 天 Token 生命周期管理服务（遵循 docId=23）
 * - app_secret / access_token / refresh_token 全量 AES-256-GCM 加密入库
 * - 15天内禁止无效刷新，过期前12小时窗口内带分布式锁自动刷新（旧Token 5分钟平滑过渡）
 * - 授权过期错误码立即熔断停止刷新并发出告警
 */
final class JushuitanAuthService
{
    private const CACHE_KEY = 'erp:jst:active_auth';
    private const REFRESH_LOCK_KEY = 'erp:jst:token_refresh_lock';

    private CryptoService $crypto;
    private JushuitanSignService $signer;

    public function __construct()
    {
        $this->crypto = new CryptoService();
        $this->signer = new JushuitanSignService();
    }

    /**
     * 后台加密保存 app_key / app_secret 与自有商城 shop_id
     */
    public function saveAppCredentials(string $appKey, string $appSecret, string $erpShopId, int $adminId, string $appName = '自有商城应用'): array
    {
        $now = date('Y-m-d H:i:s');
        $encSecret = $this->crypto->encrypt($appSecret);

        $existing = Db::name('erp_auth_tokens')
            ->where('erp_platform', 'JUSHUITAN')
            ->where('app_key', $appKey)
            ->find();

        $data = [
            'app_name'       => $appName,
            'erp_shop_id'    => $erpShopId,
            'app_secret_enc' => $encSecret,
            'updated_by'     => $adminId,
            'updated_at'     => $now,
        ];

        if ($existing) {
            Db::name('erp_auth_tokens')->where('id', (int) $existing['id'])->update($data);
            $id = (int) $existing['id'];
        } else {
            $data['erp_platform'] = 'JUSHUITAN';
            $data['app_key'] = $appKey;
            $data['status'] = 'INIT';
            $data['created_at'] = $now;
            $id = (int) Db::name('erp_auth_tokens')->insertGetId($data);
        }

        Cache::store('redis')->delete(self::CACHE_KEY);
        return ['id' => $id, 'app_key' => $appKey, 'erp_shop_id' => $erpShopId];
    }

    /**
     * 初始授权：调用 /openWeb/auth/getInitToken 获取 30 天 access_token 与 refresh_token
     */
    public function getInitToken(string $appKey, string $customSixCharCode = ''): array
    {
        $record = $this->requireRecordByAppKey($appKey);
        $appSecret = $this->crypto->decrypt((string) $record['app_secret_enc']);
        $code = $customSixCharCode !== '' ? $customSixCharCode : substr(str_shuffle('ABCDEFGHJKLMNPQRSTUVWXYZ23456789'), 0, 6);

        $params = [
            'app_key'    => $appKey,
            'timestamp'  => (string) time(),
            'grant_type' => 'authorization_code',
            'charset'    => 'utf-8',
            'code'       => $code,
        ];
        $params['sign'] = $this->signer->sign($appSecret, $params);

        $resp = $this->postAuthEndpoint('/openWeb/auth/getInitToken', $params);
        return $this->persistTokenResponse((int) $record['id'], $resp);
    }

    /**
     * 刷新令牌：调用 /openWeb/auth/refreshToken（强制检查 15 天禁刷窗口与 Redis 分布式锁）
     */
    public function refreshToken(string $appKey, bool $force = false): array
    {
        /** @var \Redis $redis */
        $redis = Cache::store('redis')->handler();
        if (!$redis->set(self::REFRESH_LOCK_KEY, '1', ['nx', 'ex' => 30])) {
            throw new BusinessException(ErrorCode::DUPLICATE_REQUEST, '聚水潭Token正在刷新中，请勿并发操作');
        }

        try {
            $record = $this->requireRecordByAppKey($appKey);
            if ($record['status'] === 'EXPIRED' && !$force) {
                throw new BusinessException(ErrorCode::ERP_API_ERROR, '令牌已过期熔断，请重新调用初始授权接口');
            }

            if (!$force && !empty($record['refresh_window_start_at']) && time() < strtotime((string) $record['refresh_window_start_at'])) {
                throw new BusinessException(ErrorCode::BAD_REQUEST, '距离上次授权未满15天，聚水潭限制15天内刷新无效');
            }

            $appSecret = $this->crypto->decrypt((string) $record['app_secret_enc']);
            $refreshToken = $this->crypto->decrypt((string) $record['refresh_token_enc']);

            $params = [
                'app_key'       => $appKey,
                'timestamp'     => (string) time(),
                'grant_type'    => 'refresh_token',
                'charset'       => 'utf-8',
                'refresh_token' => $refreshToken,
                'scope'         => 'all',
            ];
            $params['sign'] = $this->signer->sign($appSecret, $params);

            $resp = $this->postAuthEndpoint('/openWeb/auth/refreshToken', $params);
            if ((int) ($resp['code'] ?? -1) !== 0) {
                // 授权/刷新失效立即熔断停止持续刷新
                Db::name('erp_auth_tokens')->where('id', (int) $record['id'])->update([
                    'status'         => 'EXPIRED',
                    'last_error_msg' => mb_substr((string) ($resp['msg'] ?? 'Token刷新失败'), 0, 500),
                    'alert_sent_at'  => date('Y-m-d H:i:s'),
                    'updated_at'     => date('Y-m-d H:i:s'),
                ]);
                Cache::store('redis')->delete(self::CACHE_KEY);
                Log::channel('erp')->error('JstTokenRefreshCircuitBreaker', ['app_key' => $appKey, 'resp' => $resp]);
                throw new BusinessException(ErrorCode::ERP_API_ERROR, '聚水潭Token刷新失败已熔断: ' . (string) ($resp['msg'] ?? ''));
            }

            return $this->persistTokenResponse((int) $record['id'], $resp);
        } finally {
            $redis->del(self::REFRESH_LOCK_KEY);
        }
    }

    /**
     * 定时监控入口：距过期 <= 12 小时自动刷新；<= 48 小时标记预警
     */
    public function monitorAndAutoRefresh(): array
    {
        $record = Db::name('erp_auth_tokens')
            ->where('erp_platform', 'JUSHUITAN')
            ->whereIn('status', ['ACTIVE', 'EXPIRING_SOON'])
            ->order('id', 'desc')
            ->find();

        if (!$record || empty($record['token_expires_at'])) {
            return ['action' => 'NO_ACTIVE_TOKEN'];
        }

        $remainSeconds = strtotime((string) $record['token_expires_at']) - time();
        if ($remainSeconds <= 0) {
            Db::name('erp_auth_tokens')->where('id', (int) $record['id'])->update([
                'status'     => 'EXPIRED',
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            return ['action' => 'MARKED_EXPIRED'];
        }

        if ($remainSeconds <= 12 * 3600) {
            $res = $this->refreshToken((string) $record['app_key']);
            return ['action' => 'REFRESHED', 'expires_at' => $res['token_expires_at']];
        }

        if ($remainSeconds <= 48 * 3600 && $record['status'] !== 'EXPIRING_SOON') {
            Db::name('erp_auth_tokens')->where('id', (int) $record['id'])->update([
                'status'        => 'EXPIRING_SOON',
                'alert_sent_at' => date('Y-m-d H:i:s'),
                'updated_at'    => date('Y-m-d H:i:s'),
            ]);
            return ['action' => 'MARKED_EXPIRING_SOON'];
        }

        return ['action' => 'HEALTHY', 'remain_hours' => round($remainSeconds / 3600, 1)];
    }

    /**
     * 获取当前解密后的有效授权上下文（供 JushuitanClient 调用）
     */
    public function getActiveCredentials(): array
    {
        $cached = Cache::store('redis')->get(self::CACHE_KEY);
        if (is_array($cached) && !empty($cached['access_token'])) {
            return $cached;
        }

        $record = Db::name('erp_auth_tokens')
            ->where('erp_platform', 'JUSHUITAN')
            ->whereIn('status', ['ACTIVE', 'EXPIRING_SOON'])
            ->order('id', 'desc')
            ->find();

        if (!$record || empty($record['access_token_enc'])) {
            throw new BusinessException(ErrorCode::ERP_API_ERROR, '聚水潭ERP尚未完成有效授权');
        }

        $creds = [
            'id'           => (int) $record['id'],
            'app_key'      => (string) $record['app_key'],
            'app_secret'   => $this->crypto->decrypt((string) $record['app_secret_enc']),
            'access_token' => $this->crypto->decrypt((string) $record['access_token_enc']),
            'erp_shop_id'  => (string) $record['erp_shop_id'],
            'expires_at'   => (string) $record['token_expires_at'],
        ];

        // 缓存 5 分钟（对齐旧 Token 刷新后的 5 分钟平滑过渡期）
        Cache::store('redis')->set(self::CACHE_KEY, $creds, 300);
        return $creds;
    }

    private function postAuthEndpoint(string $path, array $formParams): array
    {
        $cfg = new SystemConfigService();
        $baseUrl = $cfg->getString('jst_env', 'prod') === 'sandbox'
            ? $cfg->getString('jst_sandbox_base_url', 'https://dev-api.jushuitan.com')
            : $cfg->getString('jst_prod_base_url', 'https://openapi.jushuitan.com');

        $client = new Client([
            'base_uri'        => $baseUrl,
            'connect_timeout' => $cfg->getInt('jst_connect_timeout', 5),
            'timeout'         => $cfg->getInt('jst_read_timeout', 15),
        ]);

        try {
            $resp = $client->post($path, ['form_params' => $formParams]);
            return json_decode((string) $resp->getBody(), true) ?: [];
        } catch (Throwable $e) {
            Log::channel('erp')->error('JstAuthHttpError', ['path' => $path, 'error' => $e->getMessage()]);
            throw new BusinessException(ErrorCode::ERP_API_ERROR, '聚水潭授权接口通信异常: ' . $e->getMessage());
        }
    }

    private function persistTokenResponse(int $recordId, array $resp): array
    {
        $data = (array) ($resp['data'] ?? []);
        if ((int) ($resp['code'] ?? -1) !== 0 || empty($data['access_token']) || empty($data['refresh_token'])) {
            throw new BusinessException(ErrorCode::ERP_API_ERROR, '聚水潭授权返回异常: ' . (string) ($resp['msg'] ?? 'unknown'));
        }

        $nowTs = time();
        $expiresIn = max(3600, (int) ($data['expires_in'] ?? 2592000));
        $expiresAt = date('Y-m-d H:i:s', $nowTs + $expiresIn);
        $refreshStart = date('Y-m-d H:i:s', $nowTs + 15 * 86400);
        $now = date('Y-m-d H:i:s', $nowTs);

        Db::name('erp_auth_tokens')->where('id', $recordId)->update([
            'access_token_enc'        => $this->crypto->encrypt((string) $data['access_token']),
            'refresh_token_enc'       => $this->crypto->encrypt((string) $data['refresh_token']),
            'token_expires_at'        => $expiresAt,
            'refresh_window_start_at' => $refreshStart,
            'last_refreshed_at'       => $now,
            'status'                  => 'ACTIVE',
            'last_error_msg'          => '',
            'updated_at'              => $now,
        ]);

        Cache::store('redis')->delete(self::CACHE_KEY);
        return ['status' => 'ACTIVE', 'token_expires_at' => $expiresAt, 'refresh_window_start_at' => $refreshStart];
    }

    private function requireRecordByAppKey(string $appKey): array
    {
        $record = Db::name('erp_auth_tokens')
            ->where('erp_platform', 'JUSHUITAN')
            ->where('app_key', $appKey)
            ->find();
        if (!$record) {
            throw new BusinessException(ErrorCode::NOT_FOUND, "未找到 app_key={$appKey} 的聚水潭授权配置");
        }
        return (array) $record;
    }
}
