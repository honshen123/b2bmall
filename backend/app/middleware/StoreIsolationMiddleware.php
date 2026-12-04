<?php

declare(strict_types=1);

namespace app\middleware;

use app\common\Context;
use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use Closure;
use think\facade\Db;
use think\Request;
use think\Response;

/**
 * 门店数据强隔离中间件
 * - 小程序端 (MINIAPP): 强制锁定 JWT 绑定的 store_id，忽略并拦截客户端伪造的其他 store_id 参数
 * - H5配货端 (H5): 从路由参数 storeId 读取目标门店，强制校验 admin_store_scopes 授权权限
 */
class StoreIsolationMiddleware
{
    public function handle(Request $request, Closure $next, string $mode = 'MINIAPP'): Response
    {
        if ($mode === 'MINIAPP') {
            $storeId = Context::storeId();
            if ($storeId <= 0) {
                throw new BusinessException(ErrorCode::STORE_ISOLATION_DENIED, '当前账号尚未绑定门店', null, 403);
            }

            $paramStoreId = (int) $request->param('store_id', 0);
            $routeStoreId = (int) $request->param('storeId', 0);
            $headerStoreId = (int) $request->header('X-Store-Id', 0);
            if (
                ($paramStoreId > 0 && $paramStoreId !== $storeId)
                || ($routeStoreId > 0 && $routeStoreId !== $storeId)
                || ($headerStoreId > 0 && $headerStoreId !== $storeId)
            ) {
                throw new BusinessException(ErrorCode::STORE_ISOLATION_DENIED, '禁止跨门店访问数据', null, 403);
            }

            return $next($request);
        }

        if ($mode === 'H5') {
            $routeStoreId = (int) $request->param('storeId', 0);
            $paramStoreId = (int) $request->param('store_id', 0);
            $headerStoreId = (int) $request->header('X-Store-Id', 0);
            $targetStoreId = $routeStoreId > 0 ? $routeStoreId : $paramStoreId;
            if ($targetStoreId <= 0) {
                throw new BusinessException(ErrorCode::BAD_REQUEST, 'H5配货操作必须明确指定目标门店ID');
            }
            // 严禁通过混传不同 store_id 参数或 X-Store-Id 头绕过路由门店隔离
            if (
                ($paramStoreId > 0 && $paramStoreId !== $targetStoreId)
                || ($headerStoreId > 0 && $headerStoreId !== $targetStoreId)
            ) {
                throw new BusinessException(ErrorCode::STORE_ISOLATION_DENIED, '禁止篡改门店参数跨门店访问数据', null, 403);
            }

            // 校验门店存在且未被冻结
            $storeExists = Db::name('stores')
                ->where('id', $targetStoreId)
                ->whereNull('deleted_at')
                ->where('status', 1)
                ->find();

            if (!$storeExists) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '目标门店不存在或已禁用');
            }

            // 非超管且非全部门店权限时，强制校验 admin_store_scopes 授权
            if (!Context::isSuperAdmin() && Context::dataScope() !== 1) {
                $hasScope = Db::name('admin_store_scopes')
                    ->where('admin_id', Context::actorId())
                    ->where('store_id', $targetStoreId)
                    ->where('can_picking', 1)
                    ->find();

                if (!$hasScope) {
                    throw new BusinessException(ErrorCode::STORE_ISOLATION_DENIED, '您无权操作该门店的配货与业务数据', null, 403);
                }
            }

            Context::setStoreId($targetStoreId);
            return $next($request);
        }

        return $next($request);
    }
}
