<?php

declare(strict_types=1);

namespace app\validate;

/**
 * 门店入驻、审核、管理与收货地址参数验证器
 */
class StoreValidate extends BaseValidate
{
    protected $rule = [
        'name'                 => 'require|length:2,128',
        'contact_name'         => 'require|length:2,64',
        'contact_mobile'       => 'require|mobile',
        'province'             => 'require|max:64',
        'city'                 => 'require|max:64',
        'district'             => 'require|max:64',
        'address'              => 'require|max:255',
        'business_license_url' => 'max:512',
        'store_front_url'      => 'max:512',
        'audit_status'         => 'require|in:1,2',
        'audit_remark'         => 'max:255',
        'level_id'             => 'integer|egt:0',
        'default_warehouse_id' => 'integer|gt:0',
        'can_view_wholesale'   => 'in:0,1',
        'status'               => 'in:0,1',
        'receiver_name'        => 'require|length:2,64',
        'receiver_mobile'      => 'require|mobile',
        'detail_address'       => 'require|max:255',
        'is_default'           => 'in:0,1',
    ];

    protected $message = [
        'name.require'            => '请输入门店名称',
        'contact_name.require'    => '请输入联系人姓名',
        'contact_mobile.mobile'   => '联系人手机号格式不正确',
        'audit_status.in'         => '审核状态仅支持 1(通过) 或 2(拒绝)',
        'receiver_name.require'   => '请输入收货人姓名',
        'receiver_mobile.mobile'  => '收货人手机号格式不正确',
        'detail_address.require'  => '请输入详细收货地址',
    ];

    protected $scene = [
        'apply'   => ['name', 'contact_name', 'contact_mobile', 'province', 'city', 'district', 'address', 'business_license_url', 'store_front_url'],
        'audit'   => ['audit_status', 'audit_remark', 'level_id', 'default_warehouse_id'],
        'update'  => ['name', 'contact_name', 'contact_mobile', 'level_id', 'default_warehouse_id', 'can_view_wholesale', 'status'],
        'address' => ['receiver_name', 'receiver_mobile', 'province', 'city', 'district', 'detail_address', 'is_default'],
    ];
}
