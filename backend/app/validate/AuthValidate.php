<?php

declare(strict_types=1);

namespace app\validate;

/**
 * 三端认证与登录参数验证器
 */
class AuthValidate extends BaseValidate
{
    protected $rule = [
        'mobile'      => 'require|mobile',
        'sms_code'    => 'require|length:6|number',
        'wx_code'     => 'require|max:128',
        'bind_ticket' => 'require|length:32,64',
        'phone_code'  => 'max:128',
        'username'    => 'require|length:3,64',
        'password'    => 'require|length:6,64',
    ];

    protected $message = [
        'mobile.require'   => '请输入手机号',
        'mobile.mobile'    => '手机号格式不正确',
        'sms_code.require' => '请输入6位短信验证码',
        'sms_code.length'  => '短信验证码必须为6位数字',
        'wx_code.require'  => '缺少微信授权code',
        'username.require' => '请输入登录账号',
        'password.require' => '请输入登录密码',
    ];

    protected $scene = [
        'send_sms'     => ['mobile'],
        'mobile_login' => ['mobile', 'sms_code'],
        'wx_login'     => ['wx_code'],
        'wx_bind'      => ['bind_ticket'],
        'admin_login'  => ['username', 'password'],
    ];
}
