<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Client;

use app\integration\Jushuitan\Exception\JushuitanApiException;
use think\facade\Cache;

/**
 * 聚水潭新版 OpenAPI 统一限流器（基于 Redis，按环境与商家实际 API 权限包限额动态生效）
 * 支持：单秒限流 + 单分钟限流双维度保护，超限时平滑退让等待或抛出可重试限流异常
 */
final class JushuitanRateLimiter
{
    public function acquire(
        string $env,
        int $integrationId,
        int $maxPerSecond,
        int $maxPerMinute,
        int $maxWaitMs = 1500
    ): void {
        $maxPerSecond = max(1, $maxPerSecond);
        $maxPerMinute = max(1, $maxPerMinute);
        $redis = Cache::store('redis')->handler();
        if (!$redis || !method_exists($redis, 'incr')) {
            return;
        }

        $deadline = microtime(true) + ($maxWaitMs / 1000);
        while (true) {
            $nowSec = time();
            $secKey = sprintf('jst:openapi:%s:%d:rl:s:%d', $env, $integrationId, $nowSec);
            $minKey = sprintf('jst:openapi:%s:%d:rl:m:%s', $env, $integrationId, date('YmdHi', $nowSec));

            $secCount = (int) $redis->incr($secKey);
            if ($secCount === 1) {
                $redis->expire($secKey, 2);
            }

            $minCount = (int) $redis->incr($minKey);
            if ($minCount === 1) {
                $redis->expire($minKey, 65);
            }

            if ($secCount <= $maxPerSecond && $minCount <= $maxPerMinute) {
                return;
            }

            // 未超最大等待时间则短暂退让重试，避免并发队列瞬间打爆官方限额
            if (microtime(true) < $deadline) {
                usleep(200000); // 200ms
                continue;
            }

            throw new JushuitanApiException(
                sprintf(
                    '触发聚水潭 OpenAPI 统一限流保护(env=%s, sec=%d/%d, min=%d/%d)，请稍后重试',
                    $env,
                    $secCount,
                    $maxPerSecond,
                    $minCount,
                    $maxPerMinute
                ),
                apiPath: 'rate_limiter',
                httpStatus: 429,
                bizCode: 'RATE_LIMITED',
                isTimeout: false
            );
        }
    }
}
