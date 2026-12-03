<?php

declare(strict_types=1);

namespace app\middleware;

use app\common\Context;
use Closure;
use think\Request;
use think\Response;

/**
 * 全链路请求ID追踪中间件
 */
class RequestIdMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        Context::reset();
        $requestId = trim((string) $request->header('X-Request-Id', ''));
        if ($requestId === '' || strlen($requestId) > 64) {
            $requestId = 'req_' . bin2hex(random_bytes(12));
        }

        Context::setRequestId($requestId);

        /** @var Response $response */
        $response = $next($request);
        $response->header(['X-Request-Id' => $requestId]);
        return $response;
    }
}
