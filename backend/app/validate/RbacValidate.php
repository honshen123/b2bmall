<?php

declare(strict_types=1);

namespace app\validate;

/**
 * 管理员、角色与权限配置验证器
 */
class RbacValidate extends BaseValidate
{
    protected $rule = [
        'username'       => 'require|alphaDash|length:3,64',
        'password'       => 'require|length:6,64',
        'real_name'      => 'require|length:2,64',
        'mobile'         => 'require|mobile',
        'department'     => 'max:64',
        'data_scope'     => 'require|in:1,2',
        'status'         => 'in:0,1',
        'role_ids'       => 'array',
        'store_ids'      => 'array',
        'code'           => 'require|alphaDash|length:2,64',
        'name'           => 'require|length:2,64',
        'description'    => 'max:255',
        'permission_ids' => 'require|array',
    ];

    protected $scene = [
        'admin_create'    => ['username', 'password', 'real_name', 'mobile', 'department', 'data_scope', 'role_ids', 'store_ids'],
        'admin_update'    => ['real_name', 'mobile', 'department', 'data_scope', 'status', 'role_ids', 'store_ids'],
        'reset_password'  => ['password'],
        'role_save'       => ['code', 'name', 'description', 'status'],
        'role_perms'      => ['permission_ids'],
        'store_scopes'    => ['store_ids'],
    ];
}
