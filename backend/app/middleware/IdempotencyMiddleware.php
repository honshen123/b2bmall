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
 * 写接口防重复提交中间件（订单结算、发起支付、退货退款等关键写操作）
 */
class IdempotencyMiddleware
{
    public function handle(Request $request, Closure $next, int $ttlSeconds = 10): Response
    {
        $idemKey = trim((string) $request->header('X-Idempotency-Key', ''));
        if ($idemKey === '') {
            return $next($request);
        }

        $lockKey = sprintf(
            'idem:%s:%d:%s',
            Context::terminal() ?: 'ANON',
            Context::actorId(),
            hash('sha256', $request->baseUrl() . ':' . $idemKey)
        );

        /** @var \Redis $redis */
        $redis = Cache::store('redis')->handler();
        $acquired = $redis->set($lockKey, '1', ['nx', 'ex' => $ttlSeconds]);
        if (!$acquired) {
            throw new BusinessException(ErrorCode::DUPLICATE_REQUEST, '请求正在处理中，请勿重复提交', null, 409);
        }

        return $next($request);
    }
}
