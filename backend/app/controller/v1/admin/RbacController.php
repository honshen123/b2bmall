<?php

declare(strict_types=1);

namespace app\controller\v1\admin;

use app\common\ApiResponse;
use app\common\Context;
use app\service\system\RbacService;
use app\validate\RbacValidate;
use think\Request;
use think\Response;

class RbacController
{
    public function listAdmins(Request $request): Response
    {
        $keyword = (string) $request->get('keyword', '');
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $res = (new RbacService())->listAdmins($keyword, $page, $pageSize);
        return ApiResponse::paginated($res['list'], $res['total'], $page, $pageSize);
    }

    public function createAdmin(Request $request): Response
    {
        $data = (new RbacValidate())->checkOrFail($request->post(), 'admin_create');
        $res = (new RbacService())->createAdmin($data, Context::actorId());
        return ApiResponse::success($res, '创建管理员成功');
    }

    public function updateAdmin(Request $request, int $id): Response
    {
        $data = (new RbacValidate())->checkOrFail($request->put(), 'admin_update');
        (new RbacService())->updateAdmin($id, $data, Context::actorId());
        return ApiResponse::success(null, '更新管理员成功');
    }

    public function resetPassword(Request $request, int $id): Response
    {
        $data = (new RbacValidate())->checkOrFail($request->post(), 'reset_password');
        (new RbacService())->resetPassword($id, (string) $data['password']);
        return ApiResponse::success(null, '密码重置成功');
    }

    public function listRoles(): Response
    {
        return ApiResponse::success((new RbacService())->listRoles());
    }

    public function createRole(Request $request): Response
    {
        $code = strtoupper(trim((string) $request->post('code', '')));
        $name = trim((string) $request->post('name', ''));
        $desc = trim((string) $request->post('description', ''));
        if ($code === '' || $name === '') {
            return ApiResponse::error(40001, '角色编码与名称不能为空', 400);
        }
        $now = date('Y-m-d H:i:s');
        $id = (int) \think\facade\Db::name('roles')->insertGetId([
            'code'        => $code,
            'name'        => $name,
            'description' => $desc,
            'status'      => 1,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        return ApiResponse::success(['id' => $id, 'code' => $code, 'name' => $name], '创建角色成功');
    }


    public function updateRole(Request $request, int $id): Response
    {
        (new RbacService())->updateRole($id, $request->put());
        return ApiResponse::success(null, '角色更新成功');
    }

    public function copyRole(int $id): Response
    {
        $res = (new RbacService())->copyRole($id);
        return ApiResponse::success($res, '角色复制成功');
    }

    public function deleteRole(int $id): Response
    {
        (new RbacService())->deleteRole($id);
        return ApiResponse::success(null, '角色已删除');
    }

    public function assignRolePermissions(Request $request, int $id): Response
    {
        $data = (new RbacValidate())->checkOrFail($request->put(), 'role_perms');
        (new RbacService())->assignRolePermissions($id, (array) $data['permission_ids']);
        return ApiResponse::success(null, '角色权限更新成功');
    }

    public function listPermissions(): Response
    {
        return ApiResponse::success((new RbacService())->listAllPermissions());
    }
}
