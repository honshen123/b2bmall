<?php

declare(strict_types=1);

namespace app\service\system;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use think\facade\Cache;
use think\facade\Db;

/**
 * 系统管理员、角色、权限与门店数据范围管理服务
 */
final class RbacService
{
    public function listAdmins(string $keyword, int $page, int $pageSize): array
    {
        $query = Db::name('admins')->whereNull('deleted_at');
        if ($keyword !== '') {
            $kw = '%' . trim($keyword) . '%';
            $query->where(static function ($q) use ($kw): void {
                $q->whereLike('username', $kw)
                    ->whereOrLike('real_name', $kw)
                    ->whereOrLike('mobile', $kw);
            });
        }

        $total = (int) (clone $query)->count();
        $admins = $query
            ->field('id,username,real_name,mobile,department,is_super,data_scope,status,last_login_at,created_at')
            ->order('id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        $adminIds = array_column($admins, 'id');
        $roleMap = [];
        $scopeMap = [];
        if (!empty($adminIds)) {
            $roles = Db::name('admin_roles')
                ->alias('ar')
                ->join('roles r', 'r.id = ar.role_id')
                ->whereIn('ar.admin_id', $adminIds)
                ->field('ar.admin_id, r.id AS role_id, r.code, r.name')
                ->select()
                ->toArray();
            foreach ($roles as $r) {
                $roleMap[(int) $r['admin_id']][] = $r;
            }

            $scopes = Db::name('admin_store_scopes')
                ->whereIn('admin_id', $adminIds)
                ->select()
                ->toArray();
            foreach ($scopes as $sc) {
                $scopeMap[(int) $sc['admin_id']][] = (int) $sc['store_id'];
            }
        }

        foreach ($admins as &$a) {
            $aid = (int) $a['id'];
            $a['roles'] = $roleMap[$aid] ?? [];
            $a['store_ids'] = $scopeMap[$aid] ?? [];
        }
        unset($a);

        return ['list' => $admins, 'total' => $total];
    }

    public function createAdmin(array $input, int $operatorId): array
    {
        if (Db::name('admins')->where('username', $input['username'])->find()) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '登录账号已存在');
        }
        if (Db::name('admins')->where('mobile', $input['mobile'])->find()) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '手机号已被其他管理员使用');
        }

        $now = date('Y-m-d H:i:s');
        $adminId = Db::transaction(function () use ($input, $operatorId, $now): int {
            $id = (int) Db::name('admins')->insertGetId([
                'username'      => (string) $input['username'],
                'password_hash' => password_hash((string) $input['password'], PASSWORD_BCRYPT),
                'real_name'     => (string) $input['real_name'],
                'mobile'        => (string) $input['mobile'],
                'department'    => (string) ($input['department'] ?? ''),
                'is_super'      => 0,
                'data_scope'    => (int) $input['data_scope'],
                'status'        => (int) ($input['status'] ?? 1),
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);

            $this->syncAdminRoles($id, (array) ($input['role_ids'] ?? []));
            $this->syncAdminStoreScopes($id, (array) ($input['store_ids'] ?? []), $operatorId);
            return $id;
        });

        return (array) Db::name('admins')
            ->field('id,username,real_name,mobile,department,data_scope,status,created_at')
            ->where('id', $adminId)
            ->find();
    }

    public function updateAdmin(int $adminId, array $input, int $operatorId): void
    {
        $admin = Db::name('admins')->where('id', $adminId)->whereNull('deleted_at')->find();
        if (!$admin) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '管理员不存在');
        }
        if ((int) ($admin['is_super'] ?? 0) === 1 && isset($input['status']) && (int) $input['status'] === 0) {
            throw new BusinessException(ErrorCode::FORBIDDEN, '禁止停用超级管理员账号', null, 403);
        }
        if ($adminId === $operatorId && isset($input['status']) && (int) $input['status'] === 0) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '不能停用当前登录账号');
        }

        Db::transaction(function () use ($adminId, $input, $operatorId): void {
            Db::name('admins')->where('id', $adminId)->update([
                'real_name'  => (string) $input['real_name'],
                'mobile'     => (string) $input['mobile'],
                'department' => (string) ($input['department'] ?? ''),
                'data_scope' => (int) $input['data_scope'],
                'status'     => (int) ($input['status'] ?? 1),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            if (isset($input['role_ids'])) {
                $this->syncAdminRoles($adminId, (array) $input['role_ids']);
            }
            if (isset($input['store_ids'])) {
                $this->syncAdminStoreScopes($adminId, (array) $input['store_ids'], $operatorId);
            }
        });

        Cache::store('redis')->delete("rbac:admin_perms:{$adminId}");
    }

    public function resetPassword(int $adminId, string $newPassword): void
    {
        $exists = Db::name('admins')->where('id', $adminId)->whereNull('deleted_at')->find();
        if (!$exists) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '管理员不存在');
        }
        Db::name('admins')->where('id', $adminId)->update([
            'password_hash' => password_hash($newPassword, PASSWORD_BCRYPT),
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);
    }

    public function listRoles(): array
    {
        $roles = Db::name('roles')->order('id', 'asc')->select()->toArray();
        foreach ($roles as &$role) {
            $role['permission_ids'] = Db::name('role_permissions')
                ->where('role_id', (int) $role['id'])
                ->column('permission_id');
        }
        unset($role);
        return $roles;
    }

    public function assignRolePermissions(int $roleId, array $permissionIds): void
    {
        if (!Db::name('roles')->where('id', $roleId)->find()) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '角色不存在');
        }

        Db::transaction(static function () use ($roleId, $permissionIds): void {
            Db::name('role_permissions')->where('role_id', $roleId)->delete();
            $rows = [];
            $now = date('Y-m-d H:i:s');
            foreach (array_unique(array_map('intval', $permissionIds)) as $pid) {
                if ($pid > 0) {
                    $rows[] = ['role_id' => $roleId, 'permission_id' => $pid, 'created_at' => $now];
                }
            }
            if (!empty($rows)) {
                Db::name('role_permissions')->insertAll($rows);
            }
        });

        // 失效该角色下所有管理员的权限缓存
        $affectedAdminIds = Db::name('admin_roles')->where('role_id', $roleId)->column('admin_id');
        foreach ($affectedAdminIds as $aid) {
            Cache::store('redis')->delete("rbac:admin_perms:{$aid}");
        }
    }


    public function updateRole(int $roleId, array $input): void
    {
        $role = Db::name('roles')->where('id', $roleId)->find();
        if (!$role) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '角色不存在');
        }
        $update = [
            'name'        => trim((string) ($input['name'] ?? $role['name'])),
            'description' => trim((string) ($input['description'] ?? $role['description'])),
            'updated_at'  => date('Y-m-d H:i:s'),
        ];
        if (isset($input['status'])) {
            if (strtoupper((string) $role['code']) === 'SUPER_ADMIN' && (int) $input['status'] === 0) {
                throw new BusinessException(ErrorCode::FORBIDDEN, '禁止停用超级管理员内置角色', null, 403);
            }
            $update['status'] = (int) $input['status'];
        }
        Db::name('roles')->where('id', $roleId)->update($update);
        $this->invalidateRoleAdminsCache($roleId);
    }

    public function copyRole(int $roleId): array
    {
        $src = Db::name('roles')->where('id', $roleId)->find();
        if (!$src) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '源角色不存在');
        }
        $now = date('Y-m-d H:i:s');
        $newCode = strtoupper((string) $src['code']) . '_COPY_' . substr((string) time(), -4);
        $newName = (string) $src['name'] . '（副本）';
        $permIds = Db::name('role_permissions')->where('role_id', $roleId)->column('permission_id');

        $newId = Db::transaction(static function () use ($newCode, $newName, $src, $permIds, $now): int {
            $id = (int) Db::name('roles')->insertGetId([
                'code'        => $newCode,
                'name'        => $newName,
                'description' => (string) ($src['description'] ?? ''),
                'status'      => 1,
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);
            $rows = [];
            foreach ($permIds as $pid) {
                $rows[] = ['role_id' => $id, 'permission_id' => (int) $pid, 'created_at' => $now];
            }
            if (!empty($rows)) {
                Db::name('role_permissions')->insertAll($rows);
            }
            return $id;
        });

        return ['id' => $newId, 'code' => $newCode, 'name' => $newName, 'permission_ids' => $permIds];
    }

    public function deleteRole(int $roleId): void
    {
        $role = Db::name('roles')->where('id', $roleId)->find();
        if (!$role) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '角色不存在');
        }
        if (in_array(strtoupper((string) $role['code']), ['SUPER_ADMIN', 'HQ_PICKER', 'HQ_PICKING_SUPERVISOR', 'HQ_ADMIN'], true)) {
            throw new BusinessException(ErrorCode::FORBIDDEN, '内置系统角色禁止删除，可停用或复制自定义', null, 403);
        }
        $boundCount = (int) Db::name('admin_roles')->where('role_id', $roleId)->count();
        if ($boundCount > 0) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, "该角色已绑定 {$boundCount} 名管理员，请先解绑后再删除");
        }
        Db::transaction(static function () use ($roleId): void {
            Db::name('role_permissions')->where('role_id', $roleId)->delete();
            Db::name('roles')->where('id', $roleId)->delete();
        });
    }

    private function invalidateRoleAdminsCache(int $roleId): void
    {
        $affectedAdminIds = Db::name('admin_roles')->where('role_id', $roleId)->column('admin_id');
        foreach ($affectedAdminIds as $aid) {
            Cache::store('redis')->delete("rbac:admin_perms:{$aid}");
        }
    }

    public function listAllPermissions(): array
    {
        return Db::name('permissions')->order('sort', 'asc')->order('id', 'asc')->select()->toArray();
    }

    private function syncAdminRoles(int $adminId, array $roleIds): void
    {
        Db::name('admin_roles')->where('admin_id', $adminId)->delete();
        $rows = [];
        $now = date('Y-m-d H:i:s');
        foreach (array_unique(array_map('intval', $roleIds)) as $rid) {
            if ($rid > 0) {
                $rows[] = ['admin_id' => $adminId, 'role_id' => $rid, 'created_at' => $now];
            }
        }
        if (!empty($rows)) {
            Db::name('admin_roles')->insertAll($rows);
        }
    }

    private function syncAdminStoreScopes(int $adminId, array $storeIds, int $operatorId): void
    {
        Db::name('admin_store_scopes')->where('admin_id', $adminId)->delete();
        $rows = [];
        $now = date('Y-m-d H:i:s');
        foreach (array_unique(array_map('intval', $storeIds)) as $sid) {
            if ($sid > 0) {
                $rows[] = [
                    'admin_id'    => $adminId,
                    'store_id'    => $sid,
                    'can_picking' => 1,
                    'created_by'  => $operatorId,
                    'created_at'  => $now,
                ];
            }
        }
        if (!empty($rows)) {
            Db::name('admin_store_scopes')->insertAll($rows);
        }
    }
}
