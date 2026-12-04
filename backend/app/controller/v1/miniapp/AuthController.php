<?php

declare(strict_types=1);

namespace app\controller\v1\miniapp;

use app\common\ApiResponse;
use app\common\service\JwtService;
use app\service\auth\MiniappAuthService;
use app\validate\AuthValidate;
use think\Request;
use think\Response;

class AuthController
{
    public function sendSms(Request $request): Response
    {
        $data = (new AuthValidate())->checkOrFail($request->post(), 'send_sms');
        $res = (new MiniappAuthService())->sendSmsCode((string) $data['mobile']);
        return ApiResponse::success($res, '验证码已发送');
    }

    public function mobileLogin(Request $request): Response
    {
        $data = (new AuthValidate())->checkOrFail($request->post(), 'mobile_login');
        $res = (new MiniappAuthService())->mobileLogin(
            (string) $data['mobile'],
            (string) $data['sms_code'],
            $request->ip(),
            (string) $request->header('User-Agent', '')
        );
        return ApiResponse::success($res, '登录成功');
    }

    public function wxLogin(Request $request): Response
    {
        $data = (new AuthValidate())->checkOrFail($request->post(), 'wx_login');
        $res = (new MiniappAuthService())->wxLogin(
            (string) $data['wx_code'],
            $request->ip(),
            (string) $request->header('User-Agent', '')
        );
        return ApiResponse::success($res);
    }

    public function wxBindMobile(Request $request): Response
    {
        $data = (new AuthValidate())->checkOrFail($request->post(), 'wx_bind');
        $res = (new MiniappAuthService())->wxBindMobile(
            (string) $data['bind_ticket'],
            $request->post('phone_code'),
            $request->post('mobile'),
            $request->post('sms_code'),
            $request->ip(),
            (string) $request->header('User-Agent', '')
        );
        return ApiResponse::success($res, '手机号绑定成功');
    }

    public function logout(Request $request): Response
    {
        $auth = (string) $request->header('Authorization', '');
        if (str_starts_with($auth, 'Bearer ')) {
            (new JwtService())->revoke(trim(substr($auth, 7)));
        }
        return ApiResponse::success(null, '已安全退出');
    }
}
