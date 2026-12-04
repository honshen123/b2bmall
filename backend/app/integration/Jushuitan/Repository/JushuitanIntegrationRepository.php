<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Repository;

use app\common\service\CryptoService;
use app\integration\Jushuitan\Exception\JushuitanTokenException;
use think\facade\Db;

/**
 * 聚水潭集成实例与加密凭据仓储层（严格隔离 sandbox 与 prod 环境）
 */
final class JushuitanIntegrationRepository
{
    public function __construct(
        private readonly ?CryptoService $crypto = null
    ) {
    }

    /**
     * 获取指定环境（或当前激活环境）的集成实例配置
     */
    public function getIntegration(?string $env = null): array
    {
        $query = Db::name('erp_integrations')
            ->where('provider', 'JUSHUITAN')
            ->where('driver', 'openapi');

        if ($env !== null && $env !== '') {
            $row = $query->where('env', strtolower($env))->find();
        } else {
            $row = (clone $query)->where('is_active', 1)->find()
                ?: $query->where('env', 'prod')->find();
        }

        if (!$row) {
            throw new JushuitanTokenException('未找到聚水潭新版 OpenAPI 集成实例配置，请先执行数据库迁移并在后台配置');
        }

        $row['inventory_rule'] = !empty($row['inventory_rule_json'])
            ? (json_decode((string) $row['inventory_rule_json'], true) ?: [])
            : [];

        return $row;
    }

    /**
     * 读取解密后的凭据记录（仅供服务端内部调用，严禁直接返回前端）
     */
    public function getDecryptedCredentials(int $integrationId): ?array
    {
        $row = Db::name('erp_credentials')->where('integration_id', $integrationId)->find();
        if (!$row) {
            return null;
        }

        $crypto = $this->crypto ?? new CryptoService();
        $row['app_secret'] = !empty($row['app_secret_enc']) ? $crypto->decrypt((string) $row['app_secret_enc']) : '';
        $row['access_token'] = !empty($row['access_token_enc']) ? $crypto->decrypt((string) $row['access_token_enc']) : '';
        $row['refresh_token'] = !empty($row['refresh_token_enc']) ? $crypto->decrypt((string) $row['refresh_token_enc']) : '';
        $row['webhook_secret'] = !empty($row['webhook_secret_enc']) ? $crypto->decrypt((string) $row['webhook_secret_enc']) : '';

        return $row;
    }

    /**
     * 保存基础授权凭据（app_key / app_secret / 可选独立 webhook_secret），敏感字段强制 AES-256-GCM 加密
     */
    public function saveAppCredentials(
        int $integrationId,
        string $env,
        string $appKey,
        string $appSecret,
        string $authMode = 'SELF_MALL',
        ?string $webhookSecret = null,
        int $adminId = 0
    ): void {
        $crypto = $this->crypto ?? new CryptoService();
        $now = date('Y-m-d H:i:s');
        $exists = Db::name('erp_credentials')->where('integration_id', $integrationId)->find();

        $data = [
            'env'        => strtolower($env),
            'auth_mode'  => strtoupper($authMode),
            'app_key'    => trim($appKey),
            'updated_by' => $adminId,
            'updated_at' => $now,
        ];

        if ($appSecret !== '' && $appSecret !== '***ENCRYPTED***') {
            $data['app_secret_enc'] = $crypto->encrypt($appSecret);
        }
        if ($webhookSecret !== null && $webhookSecret !== '' && $webhookSecret !== '***ENCRYPTED***') {
            $data['webhook_secret_enc'] = $crypto->encrypt($webhookSecret);
        }

        if ($exists) {
            Db::name('erp_credentials')->where('id', $exists['id'])->update($data);
            return;
        }

        $data['integration_id'] = $integrationId;
        $data['app_secret_enc'] = $data['app_secret_enc'] ?? '';
        $data['created_at'] = $now;
        Db::name('erp_credentials')->insert($data);
    }

    /**
     * 持久化动态 Token 刷新结果（动态保存官方返回的 expires_in 与到期时间，不写死 30 天）
     */
    /**
     * 原子递增 token_version 并登记当前持锁 Worker 的 fencing_token（防止过期 Worker 覆盖新 Worker 刷新结果）
     */
    public function claimRefreshFencingToken(int $integrationId, string $fencingToken): int
    {
        $now = date('Y-m-d H:i:s');
        Db::name('erp_credentials')
            ->where('integration_id', $integrationId)
            ->update([
                'token_version'         => Db::raw('token_version + 1'),
                'refresh_fencing_token' => mb_substr($fencingToken, 0, 64),
                'updated_at'            => $now,
            ]);

        return (int) Db::name('erp_credentials')
            ->where('integration_id', $integrationId)
            ->value('token_version');
    }

    /**
     * 持久化动态 Token 刷新结果（支持数据库 Fencing Token 条件更新，旧 Worker 失锁后绝对无法覆盖新结果）
     */
    public function saveTokenResult(
        int $integrationId,
        string $accessToken,
        string $refreshToken,
        int $expiresInSeconds,
        bool $isRefresh = false,
        ?string $expectedFencingToken = null,
        ?int $expectedTokenVersion = null
    ): array {
        $crypto = $this->crypto ?? new CryptoService();
        $nowTs = time();
        $now = date('Y-m-d H:i:s', $nowTs);
        $ttl = max(60, $expiresInSeconds);
        $expiresAt = date('Y-m-d H:i:s', $nowTs + $ttl);

        $update = [
            'access_token_enc'      => $crypto->encrypt($accessToken),
            'token_ttl_seconds'     => $ttl,
            'token_expires_at'      => $expiresAt,
            'token_version'         => Db::raw('token_version + 1'),
            'refresh_fencing_token' => null,
            'refresh_fail_count'    => 0,
            'circuit_open_until'    => null,
            'reauth_required'       => 0,
            'last_error_msg'        => '',
            'updated_at'            => $now,
        ];

        if ($refreshToken !== '') {
            $update['refresh_token_enc'] = $crypto->encrypt($refreshToken);
        }
        if ($isRefresh) {
            $update['last_refreshed_at'] = $now;
        } else {
            $update['token_obtained_at'] = $now;
        }

        $q = Db::name('erp_credentials')->where('integration_id', $integrationId);
        if ($expectedFencingToken !== null && $expectedFencingToken !== '') {
            $q->where('refresh_fencing_token', $expectedFencingToken);
        }
        if ($expectedTokenVersion !== null && $expectedTokenVersion > 0) {
            $q->where('token_version', $expectedTokenVersion);
        }
        $affected = (int) $q->update($update);

        return [
            'saved'             => $affected === 1,
            'token_ttl_seconds' => $ttl,
            'token_expires_at'  => $expiresAt,
            'updated_at'        => $now,
        ];
    }

    /**
     * 记录 Token 刷新失败、熔断与重新授权标记
     */
    public function recordRefreshFailure(
        int $integrationId,
        string $errorMsg,
        bool $requireReauth,
        int $circuitBreakMinutes = 10
    ): int {
        $row = Db::name('erp_credentials')->where('integration_id', $integrationId)->find();
        $failCount = (int) ($row['refresh_fail_count'] ?? 0) + 1;
        $now = date('Y-m-d H:i:s');

        $update = [
            'refresh_fail_count' => $failCount,
            'last_error_msg'     => mb_substr($errorMsg, 0, 500),
            'updated_at'         => $now,
        ];

        if ($requireReauth) {
            $update['reauth_required'] = 1;
        }
        if ($requireReauth || $failCount >= 3) {
            $update['circuit_open_until'] = date('Y-m-d H:i:s', time() + ($circuitBreakMinutes * 60));
        }

        Db::name('erp_credentials')->where('integration_id', $integrationId)->update($update);
        return $failCount;
    }
}
