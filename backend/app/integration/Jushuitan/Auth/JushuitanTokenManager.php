<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Auth;

use app\common\service\RedisDistributedLock;
use app\integration\Jushuitan\Exception\JushuitanTokenException;
use app\integration\Jushuitan\Repository\JushuitanIntegrationRepository;
use app\integration\Jushuitan\Repository\JushuitanSyncTaskRepository;
use think\facade\Cache;
use Throwable;

/**
 * 聚水潭新版 OpenAPI 动态 Token 生命周期管理器
 * 严格实现 8 项核心要求：
 * 1. 动态 Token 到期时间管理（兼容 30 天自有商城与 1 年正式商家授权模式，绝不写死 30 天）；
 * 2. Redis 分布式刷新锁（防止多 Worker 并发重复刷新）；
 * 3. 刷新结果 AES-256-GCM 持久化至 erp_credentials；
 * 4. 连续失败熔断保护（circuit_open_until）；
 * 5. 重新授权提醒（reauth_required + erp_alert_records CRITICAL 告警）；
 * 6. 刷新后短暂缓存等待与未抢到锁 Worker 的双检重读；
 * 7. 测试环境 (sandbox) 与正式环境 (prod) 彻底隔离（独立库记录 + 独立 Redis 键前缀）。
 */
final class JushuitanTokenManager
{
    /** 提前刷新窗口上限：12 小时（若实际 TTL 较短则动态取 TTL 的 1/4） */
    private const MAX_REFRESH_LEAD_SECONDS = 43200;
    /** 分布式刷新锁 TTL（秒） */
    public const REFRESH_LOCK_TTL_SECONDS = 45;
    /** 刷新完成后短暂缓存平滑等待（微秒，避免新旧 Token 瞬间切换抖动） */
    private const POST_REFRESH_SETTLE_US = 300000; // 300ms

    private RedisDistributedLock $lock;
    private int $refreshLockTtlSeconds;

    public function __construct(
        private readonly JushuitanIntegrationRepository $integrationRepo = new JushuitanIntegrationRepository(),
        private readonly JushuitanSyncTaskRepository $taskRepo = new JushuitanSyncTaskRepository(),
        private readonly ?JushuitanAuthService $authService = null,
        ?RedisDistributedLock $lock = null,
        int $refreshLockTtlSeconds = self::REFRESH_LOCK_TTL_SECONDS
    ) {
        $this->lock = $lock ?? new RedisDistributedLock();
        $this->refreshLockTtlSeconds = max(1, $refreshLockTtlSeconds);
    }

    /**
     * 获取指定环境当前可用的 access_token（自动判定动态到期时间并在安全窗口内单点刷新）
     */
    public function getValidAccessToken(string $env): string
    {
        $integration = $this->integrationRepo->getIntegration($env);
        $integrationId = (int) $integration['id'];
        $envNorm = (string) $integration['env'];

        // 1. 优先读当前环境隔离的 Redis 热缓存
        $cacheKey = $this->tokenCacheKey($envNorm, $integrationId);
        $cached = Cache::store('redis')->get($cacheKey);
        if (is_array($cached) && !empty($cached['access_token']) && !$this->needsRefresh((int) ($cached['expires_ts'] ?? 0), (int) ($cached['ttl'] ?? 0))) {
            return (string) $cached['access_token'];
        }

        // 2. 回源读取加密数据库凭据
        $creds = $this->integrationRepo->getDecryptedCredentials($integrationId);
        if (!$creds || empty($creds['access_token'])) {
            throw new JushuitanTokenException("环境 [{$envNorm}] 尚未获取聚水潭 access_token，请在后台完成授权初始化", 'TOKEN_EMPTY', true);
        }

        if ((int) ($creds['reauth_required'] ?? 0) === 1) {
            throw new JushuitanTokenException("环境 [{$envNorm}] 授权已失效，需要管理员在后台重新授权", 'REAUTH_REQUIRED', true);
        }

        $expiresTs = !empty($creds['token_expires_at']) ? (int) strtotime((string) $creds['token_expires_at']) : 0;
        $ttlSeconds = (int) ($creds['token_ttl_seconds'] ?? 0);

        if (!$this->needsRefresh($expiresTs, $ttlSeconds)) {
            $this->writeTokenCache($cacheKey, (string) $creds['access_token'], $expiresTs, $ttlSeconds);
            return (string) $creds['access_token'];
        }

        // 3. 进入分布式单点刷新流程
        return $this->refreshWithDistributedLock($integration, $creds, $cacheKey);
    }

    /**
     * 计算当前 Token 是否进入提前刷新窗口（动态兼容 30 天 / 1 年 / 短周期测试 Token）
     */
    public function needsRefresh(int $expiresTimestamp, int $ttlSeconds, ?int $now = null): bool
    {
        $now = $now ?? time();
        if ($expiresTimestamp <= 0) {
            return true;
        }
        $lead = $ttlSeconds > 0
            ? min(self::MAX_REFRESH_LEAD_SECONDS, max(60, (int) floor($ttlSeconds / 4)))
            : self::MAX_REFRESH_LEAD_SECONDS;

        return ($expiresTimestamp - $now) <= $lead;
    }

    /**
     * 当业务接口明确返回 Token 失效时，标记需人工核查/熔断并清除热缓存
     */
    public function handleRuntimeTokenInvalid(string $env, string $reason): void
    {
        $integration = $this->integrationRepo->getIntegration($env);
        $integrationId = (int) $integration['id'];
        $envNorm = (string) $integration['env'];

        Cache::store('redis')->delete($this->tokenCacheKey($envNorm, $integrationId));
        $this->integrationRepo->recordRefreshFailure($integrationId, $reason, true, 10);
        $this->taskRepo->raiseReauthAlert(
            $envNorm,
            "聚水潭 [{$envNorm}] access_token 失效，需重新授权",
            "业务接口返回 Token 失效：{$reason}。系统已触发熔断保护，请管理员尽快在后台完成重新授权。"
        );
    }

    /**
     * 供 PC 管理后台展示当前环境 Token 健康状态（绝不输出任何明文 Secret 或 Token）
     */
    public function getTokenStatusSummary(string $env): array
    {
        $integration = $this->integrationRepo->getIntegration($env);
        $creds = $this->integrationRepo->getDecryptedCredentials((int) $integration['id']);
        $expiresTs = ($creds && !empty($creds['token_expires_at'])) ? (int) strtotime((string) $creds['token_expires_at']) : 0;
        $remaining = $expiresTs > 0 ? max(0, $expiresTs - time()) : 0;

        return [
            'env'                => $integration['env'],
            'auth_mode'          => $creds['auth_mode'] ?? 'SELF_MALL',
            'app_key_configured' => !empty($creds['app_key']),
            'has_access_token'   => !empty($creds['access_token']),
            'has_refresh_token'  => !empty($creds['refresh_token']),
            'token_ttl_seconds'  => (int) ($creds['token_ttl_seconds'] ?? 0),
            'token_expires_at'   => $creds['token_expires_at'] ?? null,
            'remaining_seconds'  => $remaining,
            'last_refreshed_at'  => $creds['last_refreshed_at'] ?? null,
            'refresh_fail_count' => (int) ($creds['refresh_fail_count'] ?? 0),
            'circuit_open_until' => $creds['circuit_open_until'] ?? null,
            'reauth_required'    => (bool) ($creds['reauth_required'] ?? false),
            'last_error_msg'     => (string) ($creds['last_error_msg'] ?? ''),
        ];
    }

    private function refreshWithDistributedLock(array $integration, array $creds, string $cacheKey): string
    {
        $integrationId = (int) $integration['id'];
        $envNorm = (string) $integration['env'];

        // 熔断检查：熔断期内拒绝重复冲击官方刷新接口
        if (!empty($creds['circuit_open_until']) && strtotime((string) $creds['circuit_open_until']) > time()) {
            throw new JushuitanTokenException(
                "环境 [{$envNorm}] Token 刷新处于熔断保护期（至 {$creds['circuit_open_until']}），请检查授权状态",
                'CIRCUIT_OPEN',
                (bool) ($creds['reauth_required'] ?? false)
            );
        }

        // V14.7-R3 安全锁 + 有上限等待重试 + 严格有效期校验 + 数据库 Fencing Token 防旧 Worker 覆盖
        $lockKey = sprintf('jst:openapi:%s:%d:token_refresh_lock', $envNorm, $integrationId);
        $lockToken = $this->lock->acquire($lockKey, $this->refreshLockTtlSeconds);

        if ($lockToken === null) {
            // 未获得刷新锁的 Worker 有上限轮询等待，必须重新校验新 Token 有效期（严禁返回已过期或仍在刷新窗口的旧 Token）
            $maxWaitRounds = 5;
            for ($round = 0; $round < $maxWaitRounds; $round++) {
                usleep(200000); // 200ms * 5 = 最多等待 1 秒
                $reloaded = $this->integrationRepo->getDecryptedCredentials($integrationId);
                if ($reloaded && !empty($reloaded['access_token']) && !empty($reloaded['token_expires_at'])) {
                    $reloadedExp = (int) strtotime((string) $reloaded['token_expires_at']);
                    $reloadedTtl = (int) ($reloaded['token_ttl_seconds'] ?? 0);
                    if ($reloadedExp > time() && !$this->needsRefresh($reloadedExp, $reloadedTtl)) {
                        $this->writeTokenCache($cacheKey, (string) $reloaded['access_token'], $reloadedExp, $reloadedTtl);
                        return (string) $reloaded['access_token'];
                    }
                }
                // 若前一个持有者已释放或崩溃过期，尝试接管刷新锁
                $lockToken = $this->lock->acquire($lockKey, $this->refreshLockTtlSeconds);
                if ($lockToken !== null) {
                    break;
                }
            }
            if ($lockToken === null) {
                throw new JushuitanTokenException("环境 [{$envNorm}] 正在执行 Token 刷新且尚未产生有效新 Token，拒绝返回旧 Token", 'LOCK_CONTENTION', false);
            }
        }

        try {
            // 抢锁后双检（Double-Check），防止上一刻已被其他 Worker 刷新完毕
            $latest = $this->integrationRepo->getDecryptedCredentials($integrationId);
            if ($latest && !empty($latest['access_token']) && !empty($latest['token_expires_at'])) {
                $latestExp = (int) strtotime((string) $latest['token_expires_at']);
                $latestTtl = (int) ($latest['token_ttl_seconds'] ?? 0);
                if ($latestExp > time() && !$this->needsRefresh($latestExp, $latestTtl)) {
                    $this->writeTokenCache($cacheKey, (string) $latest['access_token'], $latestExp, $latestTtl);
                    return (string) $latest['access_token'];
                }
            }

            // 发起上游刷新请求前续租并登记数据库 Fencing Token + 递增版本号
            if (!$this->lock->renew($lockKey, $lockToken, $this->refreshLockTtlSeconds)) {
                throw new JushuitanTokenException("环境 [{$envNorm}] Token 刷新锁已失效，中止本次刷新以防并发覆盖", 'LOCK_LOST', false);
            }
            $fencingVersion = $this->integrationRepo->claimRefreshFencingToken($integrationId, $lockToken);

            $auth = $this->authService ?? new JushuitanAuthService($this->integrationRepo, $this->taskRepo);
            $result = $auth->executeRefresh(
                $integration,
                $latest ?: $creds,
                $lockToken,
                $fencingVersion,
                fn (): bool => $this->lock->isHeldBy($lockKey, $lockToken)
            );

            // 若在网络耗时期间失锁或被新 Worker 抢占 Fencing Token，严禁写缓存覆盖新结果
            if (empty($result['saved'])) {
                $afterLose = $this->integrationRepo->getDecryptedCredentials($integrationId);
                if ($afterLose && !empty($afterLose['access_token']) && !empty($afterLose['token_expires_at'])) {
                    $afterExp = (int) strtotime((string) $afterLose['token_expires_at']);
                    $afterTtl = (int) ($afterLose['token_ttl_seconds'] ?? 0);
                    if ($afterExp > time() && !$this->needsRefresh($afterExp, $afterTtl)) {
                        return (string) $afterLose['access_token'];
                    }
                }
                throw new JushuitanTokenException("环境 [{$envNorm}] 刷新完成时已失去锁或 Fencing 权属，已拦截旧结果写入", 'LOCK_LOST', false);
            }

            $newExpTs = (int) strtotime((string) $result['token_expires_at']);
            if ($this->lock->isHeldBy($lockKey, $lockToken)) {
                $this->writeTokenCache($cacheKey, (string) $result['access_token'], $newExpTs, (int) $result['token_ttl_seconds']);
            }

            // 刷新后短暂平滑等待，确保集群缓存与上游生效稳定
            usleep(self::POST_REFRESH_SETTLE_US);

            return (string) $result['access_token'];
        } catch (Throwable $e) {
            $requireReauth = $e instanceof JushuitanTokenException && $e->reauthRequired;
            $failCount = $this->integrationRepo->recordRefreshFailure($integrationId, $e->getMessage(), $requireReauth, 10);
            if ($requireReauth || $failCount >= 3) {
                $this->taskRepo->raiseReauthAlert(
                    $envNorm,
                    "聚水潭 [{$envNorm}] Token 自动刷新失败触发熔断",
                    "连续失败 {$failCount} 次，错误：{$e->getMessage()}。请管理员检查授权并在后台处理。"
                );
            }
            throw $e;
        } finally {
            try {
                // Lua 原子比对 lock_token 后删除，锁超时后旧 Worker 绝不能误删新 Worker 的锁
                $this->lock->release($lockKey, $lockToken);
            } catch (Throwable) {
            }
        }
    }

    private function writeTokenCache(string $cacheKey, string $token, int $expiresTs, int $ttlSeconds): void
    {
        $cacheTtl = min(300, max(30, $expiresTs - time() - 60));
        Cache::store('redis')->set($cacheKey, [
            'access_token' => $token,
            'expires_ts'   => $expiresTs,
            'ttl'          => $ttlSeconds,
        ], $cacheTtl);
    }

    private function tokenCacheKey(string $env, int $integrationId): string
    {
        return sprintf('jst:openapi:%s:%d:access_token', strtolower($env), $integrationId);
    }
}
