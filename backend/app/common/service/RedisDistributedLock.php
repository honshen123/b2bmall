<?php

declare(strict_types=1);

namespace app\common\service;

use RuntimeException;
use think\facade\Cache;
use Throwable;

/**
 * 生产级 Redis 分布式锁（V14.7 随机 Token + Lua 原子释放/续租/持锁校验 + Redis 故障 fail-closed）
 *
 * 严格规范：
 * 1. 每次加锁生成独立 32 字节十六进制随机 Token，获取锁严格使用 NX + EX；
 * 2. 释放与续租均通过 Lua 脚本原子比对 Token 后再 DEL/EXPIRE，杜绝过期 Worker 误删或误续新 Worker 的锁；
 * 3. 提供 isHeldBy() 原子核验当前 Worker 是否仍合法持有锁，锁失效时业务层必须中止不安全写操作；
 * 4. Redis 不可用时抛出 RuntimeException（fail-closed），严禁静默绕过并发锁。
 */
final class RedisDistributedLock
{
    public const LUA_RELEASE = <<<'LUA'
if redis.call("get", KEYS[1]) == ARGV[1] then
    return redis.call("del", KEYS[1])
else
    return 0
end
LUA;

    public const LUA_RENEW = <<<'LUA'
if redis.call("get", KEYS[1]) == ARGV[1] then
    return redis.call("expire", KEYS[1], tonumber(ARGV[2]))
else
    return 0
end
LUA;

    public const LUA_IS_HELD_BY = <<<'LUA'
if redis.call("get", KEYS[1]) == ARGV[1] then
    return 1
else
    return 0
end
LUA;

    /** @var object|null 允许单测或调用方注入原生 Redis 实例 */
    private ?object $redisHandler;

    public function __construct(?object $redisHandler = null)
    {
        $this->redisHandler = $redisHandler;
    }

    /**
     * 获取分布式锁：成功返回唯一随机 Token，锁已被占用返回 null，Redis 故障抛异常（fail-closed）
     */
    public function acquire(string $lockKey, int $ttlSeconds = 60): ?string
    {
        if ($ttlSeconds <= 0) {
            throw new RuntimeException('锁过期时间必须大于 0 秒');
        }
        $redis = $this->resolveRedis();
        $token = bin2hex(random_bytes(16));

        try {
            $ok = $redis->set($lockKey, $token, ['nx', 'ex' => $ttlSeconds]);
            return $ok ? $token : null;
        } catch (Throwable $e) {
            throw new RuntimeException("Redis 分布式锁获取失败({$lockKey}): {$e->getMessage()}", 0, $e);
        }
    }

    /**
     * 安全续租：仅当锁仍由当前 Token 持有时原子延长 TTL
     */
    public function renew(string $lockKey, string $token, int $ttlSeconds = 60): bool
    {
        if ($token === '' || $ttlSeconds <= 0) {
            return false;
        }
        $redis = $this->resolveRedis();
        try {
            $res = $redis->eval(self::LUA_RENEW, [$lockKey, $token, (string) $ttlSeconds], 1);
            return (int) $res === 1;
        } catch (Throwable $e) {
            throw new RuntimeException("Redis 分布式锁续租失败({$lockKey}): {$e->getMessage()}", 0, $e);
        }
    }

    /**
     * 原子核验当前锁是否仍由指定 Token 持有（Redis 异常时 fail-closed 抛错）
     */
    public function isHeldBy(string $lockKey, string $token): bool
    {
        if ($token === '') {
            return false;
        }
        $redis = $this->resolveRedis();
        try {
            $res = $redis->eval(self::LUA_IS_HELD_BY, [$lockKey, $token], 1);
            return (int) $res === 1;
        } catch (Throwable $e) {
            throw new RuntimeException("Redis 分布式锁状态核验失败({$lockKey}): {$e->getMessage()}", 0, $e);
        }
    }

    /**
     * 安全释放：仅当锁仍由当前 Token 持有时原子删除（绝不误删其他 Worker 持有的锁）
     */
    public function release(string $lockKey, string $token): bool
    {
        if ($token === '') {
            return false;
        }
        $redis = $this->resolveRedis();
        try {
            $res = $redis->eval(self::LUA_RELEASE, [$lockKey, $token], 1);
            return (int) $res === 1;
        } catch (Throwable $e) {
            throw new RuntimeException("Redis 分布式锁释放失败({$lockKey}): {$e->getMessage()}", 0, $e);
        }
    }

    private function resolveRedis(): object
    {
        if ($this->redisHandler !== null) {
            return $this->redisHandler;
        }
        try {
            $handler = Cache::store('redis')->handler();
            if (!is_object($handler) || !method_exists($handler, 'set') || !method_exists($handler, 'eval')) {
                throw new RuntimeException('Redis 连接实例不可用或缺少 set/eval 方法');
            }
            return $handler;
        } catch (Throwable $e) {
            throw new RuntimeException("Redis 分布式锁初始化失败（拒绝静默绕过）: {$e->getMessage()}", 0, $e);
        }
    }
}
