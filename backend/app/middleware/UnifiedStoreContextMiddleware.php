<?php

declare(strict_types=1);

namespace app\middleware;

use app\common\Context;
use app\common\exception\BusinessException;
use app\common\service\JwtService;
use app\enum\ErrorCode;
use Closure;
use think\facade\Db;
use think\Request;
use think\Response;

/**
 * 统一共享购物车/配货 API 门店强隔离中间件（同时服务 MINIAPP 与 H5）
 * - 小程序端(MINIAPP): 严禁跨店，强制锁定 JWT 中的 store_id；若 X-Store-Id 与之冲突直接 403
 * - 总部H5端(H5): 必须显式在 Header(X-Store-Id) 或参数中传入目标门店，并校验 admin_store_scopes 授权，杜绝切店串店
 */
class UnifiedStoreContextMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $authHeader = (string) $request->header('Authorization', '');
        if (!str_starts_with($authHeader, 'Bearer ')) {
            throw new BusinessException(ErrorCode::UNAUTHORIZED, null, null, 401);
        }

        $claims = (new JwtService())->parse(trim(substr($authHeader, 7)));
        $terminal = (string) ($claims['terminal'] ?? '');
        if (!in_array($terminal, ['MINIAPP', 'H5'], true)) {
            throw new BusinessException(ErrorCode::FORBIDDEN, '该共享接口仅限小程序与H5配货端调用', null, 403);
        }

        $rawHeaderStoreId = (int) $request->header('X-Store-Id', 0);
        $rawParamStoreId = (int) $request->param('store_id', 0);
        if ($rawHeaderStoreId > 0 && $rawParamStoreId > 0 && $rawHeaderStoreId !== $rawParamStoreId) {
            throw new BusinessException(ErrorCode::STORE_ISOLATION_DENIED, '请求头与参数中的门店ID冲突，拒绝跨门店访问', null, 403);
        }
        $headerStoreId = $rawHeaderStoreId > 0 ? $rawHeaderStoreId : $rawParamStoreId;
        $jwtStoreId = (int) ($claims['store_id'] ?? 0);
        $actorId = (int) $claims['actor_id'];
        $isSuper = ((int) ($claims['is_super'] ?? 0)) === 1;
        $dataScope = (int) ($claims['data_scope'] ?? 2);

        if ($terminal === 'MINIAPP') {
            if ($jwtStoreId <= 0) {
                throw new BusinessException(ErrorCode::STORE_ISOLATION_DENIED, '当前门店账号尚未完成入驻绑定', null, 403);
            }
            if ($headerStoreId > 0 && $headerStoreId !== $jwtStoreId) {
                throw new BusinessException(ErrorCode::STORE_ISOLATION_DENIED, '禁止跨门店操作购物车', null, 403);
            }
            $resolvedStoreId = $jwtStoreId;
        } else {
            // H5 总部配货端：强制显式传入 X-Store-Id，防止切换门店串店
            if ($headerStoreId <= 0) {
                throw new BusinessException(ErrorCode::BAD_REQUEST, 'H5端操作必须通过请求头 X-Store-Id 明确指定目标门店');
            }
            $store = Db::name('stores')->where('id', $headerStoreId)->whereNull('deleted_at')->where('status', 1)->find();
            if (!$store) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '目标门店不存在或已停用');
            }
            if (!$isSuper && $dataScope !== 1) {
                $allowed = Db::name('admin_store_scopes')
                    ->where('admin_id', $actorId)
                    ->where('store_id', $headerStoreId)
                    ->where('can_picking', 1)
                    ->find();
                if (!$allowed) {
                    throw new BusinessException(ErrorCode::STORE_ISOLATION_DENIED, '您未获得该门店的配货授权', null, 403);
                }
            }
            $resolvedStoreId = $headerStoreId;
        }

        Context::setIdentity(
            terminal: $terminal,
            actorType: (string) $claims['actor_type'],
            actorId: $actorId,
            actorName: (string) ($claims['actor_name'] ?? ''),
            storeId: $resolvedStoreId,
            isSuperAdmin: $isSuper,
            dataScope: $dataScope
        );

        return $next($request);
    }
}
