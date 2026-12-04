<?php

declare(strict_types=1);

namespace app\middleware;

use app\common\Context;
use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use Closure;
use think\facade\Cache;
use think\facade\Db;
use think\Request;
use think\Response;

/**
 * 统一 RBAC 接口级权限校验中间件（严禁仅依赖前端隐藏按钮）
 */
class RbacPermissionMiddleware
{
    private const PERMISSION_ALIASES = [
        'store:update' => ['store:edit'],
        'store:edit' => ['store:update'],
        'store:toggle' => ['store:edit', 'store:update'],
        'store:view' => ['store:list'],
        'product:create' => ['product:write'],
        'product:update' => ['product:write'],
        'product:publish' => ['product:write'],
        'product:write' => ['product:create', 'product:update', 'product:publish'],
        'inventory:list' => ['stock:list'],
        'inventory:adjust' => ['stock:reconcile'],
        'inventory:logs' => ['stock:logs'],
        'aftersale:receive' => ['aftersale:warehouse_receive'],
        'aftersale:reject' => ['aftersale:audit'],
        'aftersale:view' => ['aftersale:list'],
        'product:view' => ['product:list'],
        'order:view' => ['order:list'],
        'order:erp_retry' => ['erp:orders'],
        'erp:orders' => ['order:erp_retry'],
        // 单向历史兼容：允许历史 system:configs 兼容访问 erp:config，严禁反向扩大 erp:config 至全局 system:configs
        'erp:config' => ['system:configs'],
        // 单向历史兼容：允许历史 stock:reconcile 兼容访问 inventory:sync，严禁 inventory:adjust / inventory:sync 互相越权
        'inventory:sync' => ['stock:reconcile'],
    ];

    public function handle(Request $request, Closure $next, string $permissionCode = ''): Response
    {
        if (Context::actorType() !== 'ADMIN') {
            throw new BusinessException(ErrorCode::FORBIDDEN, '非总部管理账号无权访问', null, 403);
        }

        if (Context::isSuperAdmin() || $permissionCode === '') {
            return $next($request);
        }

        $adminId = Context::actorId();
        $codes = $this->getAdminPermissionCodes($adminId);

        if (!$this->matchesPermission($permissionCode, $codes)) {
            throw new BusinessException(ErrorCode::FORBIDDEN, "缺少接口权限: {$permissionCode}", null, 403);
        }

        return $next($request);
    }

    private function matchesPermission(string $required, array $owned): bool
    {
        if (in_array($required, $owned, true)) {
            return true;
        }
        foreach (self::PERMISSION_ALIASES[$required] ?? [] as $alias) {
            if (in_array($alias, $owned, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 缓存管理员有效权限标识 5 分钟
     * @return string[]
     */
    private function getAdminPermissionCodes(int $adminId): array
    {
        $cacheKey = "rbac:admin_perms:{$adminId}";
        $cached = Cache::store('redis')->get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $codes = Db::name('admin_roles')
            ->alias('ar')
            ->join('roles r', 'r.id = ar.role_id AND r.status = 1')
            ->join('role_permissions rp', 'rp.role_id = r.id')
            ->join('permissions p', 'p.id = rp.permission_id AND p.status = 1')
            ->where('ar.admin_id', $adminId)
            ->distinct(true)
            ->column('p.code');

        Cache::store('redis')->set($cacheKey, $codes, 300);
        return $codes;
    }
}
