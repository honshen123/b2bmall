<?php

declare(strict_types=1);

namespace app\middleware;

use app\common\Context;
use app\common\exception\BusinessException;
use app\common\service\JwtService;
use app\enum\ErrorCode;
use Closure;
use think\Request;
use think\Response;

/**
 * JWT 认证中间件（支持按路由指定允许的终端类型: MINIAPP / H5 / ADMIN）
 */
class JwtAuthMiddleware
{
    public function handle(Request $request, Closure $next, string $expectedTerminal = ''): Response
    {
        $authHeader = (string) $request->header('Authorization', '');
        if (!str_starts_with($authHeader, 'Bearer ')) {
            throw new BusinessException(ErrorCode::UNAUTHORIZED, null, null, 401);
        }

        $token = trim(substr($authHeader, 7));
        if ($token === '') {
            throw new BusinessException(ErrorCode::UNAUTHORIZED, null, null, 401);
        }

        $jwtService = new JwtService();
        $claims = $jwtService->parse($token, $expectedTerminal !== '' ? $expectedTerminal : null);

        Context::setIdentity(
            terminal: (string) $claims['terminal'],
            actorType: (string) $claims['actor_type'],
            actorId: (int) $claims['actor_id'],
            actorName: (string) ($claims['actor_name'] ?? ''),
            storeId: (int) ($claims['store_id'] ?? 0),
            isSuperAdmin: ((int) ($claims['is_super'] ?? 0)) === 1,
            dataScope: (int) ($claims['data_scope'] ?? 2)
        );

        return $next($request);
    }
}
