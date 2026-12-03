<?php

declare(strict_types=1);

namespace app\service\auth;

use app\common\exception\BusinessException;
use app\common\service\JwtService;
use app\enum\ErrorCode;
use think\facade\Db;

/**
 * 总部管理后台 (ADMIN) 与 H5 配货端 (H5) 认证与权限树服务
 */
final class AdminAuthService
{
    public function login(string $terminal, string $username, string $password, string $ip, string $ua): array
    {
        $admin = Db::name('admins')
            ->where('username', $username)
            ->whereNull('deleted_at')
            ->find();

        if (!$admin || !password_verify($password, (string) $admin['password_hash'])) {
            LoginLogService::record($terminal, 'ADMIN', (int) ($admin['id'] ?? 0), $username, false, '账号或密码错误', $ip, $ua);
            throw new BusinessException(ErrorCode::UNAUTHORIZED, '账号或密码错误', null, 401);
        }

        if ((int) $admin['status'] !== 1) {
            LoginLogService::record($terminal, 'ADMIN', (int) $admin['id'], $username, false, '账号已禁用', $ip, $ua);
            throw new BusinessException(ErrorCode::FORBIDDEN, '该管理员账号已被禁用', null, 403);
        }

        $isSuper = ((int) $admin['is_super']) === 1;
        $permissions = $this->getPermissions((int) $admin['id'], $isSuper);
        $permCodes = array_column($permissions, 'code');

        if ($terminal === 'H5' && !$isSuper && !in_array('picking:h5', $permCodes, true)) {
            LoginLogService::record($terminal, 'ADMIN', (int) $admin['id'], $username, false, '无H5配货权限', $ip, $ua);
            throw new BusinessException(ErrorCode::FORBIDDEN, '当前账号未授权访问总部H5配货端', null, 403);
        }

        Db::name('admins')->where('id', (int) $admin['id'])->update([
            'last_login_at' => date('Y-m-d H:i:s'),
            'last_login_ip' => $ip,
        ]);

        LoginLogService::record($terminal, 'ADMIN', (int) $admin['id'], $username, true, '', $ip, $ua);

        $token = (new JwtService())->issue(
            terminal: $terminal,
            actorType: 'ADMIN',
            actorId: (int) $admin['id'],
            storeId: 0,
            actorName: (string) $admin['real_name'],
            isSuperAdmin: $isSuper,
            dataScope: (int) $admin['data_scope']
        );

        $adminProfile = [
            'id'          => (int) $admin['id'],
            'username'    => (string) $admin['username'],
            'real_name'   => (string) $admin['real_name'],
            'mobile'      => (string) $admin['mobile'],
            'department'  => (string) $admin['department'],
            'is_super'    => $isSuper ? 1 : 0,
            'data_scope'  => (int) $admin['data_scope'],
            'permissions' => $permCodes,
        ];
        $accessToken = is_array($token) ? (string) ($token['access_token'] ?? '') : (string) $token;

        return [
            'token'        => $accessToken,
            'access_token' => $accessToken,
            'expires_in'   => is_array($token) ? (int) ($token['expires_in'] ?? 7200) : 7200,
            'token_type'   => 'Bearer',
            'admin'        => $adminProfile,
            'user'         => $adminProfile,
            'permissions'  => $permCodes,
            'menus'        => $terminal === 'ADMIN' ? $this->buildMenuTree($permissions) : [],
        ];
    }

    public function profile(int $adminId): array
    {
        $admin = Db::name('admins')
            ->field('id,username,real_name,mobile,avatar,department,is_super,data_scope,status,last_login_at')
            ->where('id', $adminId)
            ->whereNull('deleted_at')
            ->find();

        if (!$admin) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '管理员不存在');
        }

        $isSuper = ((int) $admin['is_super']) === 1;
        $permissions = $this->getPermissions($adminId, $isSuper);

        return [
            'admin'       => $admin,
            'permissions' => array_column($permissions, 'code'),
            'menus'       => $this->buildMenuTree($permissions),
        ];
    }

    private function getPermissions(int $adminId, bool $isSuper): array
    {
        if ($isSuper) {
            return Db::name('permissions')
                ->where('status', 1)
                ->order('sort', 'asc')
                ->order('id', 'asc')
                ->select()
                ->toArray();
        }

        return Db::name('admin_roles')
            ->alias('ar')
            ->join('roles r', 'r.id = ar.role_id AND r.status = 1')
            ->join('role_permissions rp', 'rp.role_id = r.id')
            ->join('permissions p', 'p.id = rp.permission_id AND p.status = 1')
            ->where('ar.admin_id', $adminId)
            ->field('DISTINCT p.*')
            ->order('p.sort', 'asc')
            ->order('p.id', 'asc')
            ->select()
            ->toArray();
    }

    private function buildMenuTree(array $permissions, int $parentId = 0): array
    {
        $tree = [];
        foreach ($permissions as $item) {
            if ((int) $item['type'] === 3) {
                continue; // 按钮权限不放入侧边栏菜单树
            }
            if ((int) $item['parent_id'] === $parentId) {
                $children = $this->buildMenuTree($permissions, (int) $item['id']);
                $node = [
                    'id'         => (int) $item['id'],
                    'code'       => (string) $item['code'],
                    'name'       => (string) $item['name'],
                    'type'       => (int) $item['type'],
                    'route_path' => (string) $item['route_path'],
                ];
                if (!empty($children)) {
                    $node['children'] = $children;
                }
                $tree[] = $node;
            }
        }
        return $tree;
    }
}
