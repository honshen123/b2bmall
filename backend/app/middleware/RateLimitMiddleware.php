<?php

declare(strict_types=1);

namespace app\middleware;

use app\common\Context;
use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use Closure;
use think\facade\Cache;
use think\Request;
use think\Response;

/**
 * 基于 Redis 的接口限流中间件（防刷单、防暴力扫码与短信轰炸）
 */
class RateLimitMiddleware
{
    public function handle(Request $request, Closure $next, int $maxAttempts = 60, int $decaySeconds = 60): Response
    {
        $identity = Context::actorId() > 0
            ? Context::actorType() . ':' . Context::actorId()
            : 'ip:' . $request->ip();

        $routeKey = md5($request->method() . ':' . $request->baseUrl());
        $cacheKey = "ratelimit:{$routeKey}:{$identity}";

        /** @var \Redis $redis */
        $redis = Cache::store('redis')->handler();
        $count = (int) $redis->incr($cacheKey);
        if ($count === 1) {
            $redis->expire($cacheKey, $decaySeconds);
        }

        if ($count > $maxAttempts) {
            throw new BusinessException(ErrorCode::TOO_MANY_REQUESTS, null, null, 429);
        }

        return $next($request);
    }
}
