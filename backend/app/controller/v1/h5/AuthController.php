<?php

declare(strict_types=1);

namespace app\controller\v1\h5;

use app\common\ApiResponse;
use app\common\service\JwtService;
use app\service\auth\AdminAuthService;
use app\validate\AuthValidate;
use think\Request;
use think\Response;

class AuthController
{
    public function login(Request $request): Response
    {
        $data = (new AuthValidate())->checkOrFail($request->post(), 'admin_login');
        $res = (new AdminAuthService())->login(
            'H5',
            (string) $data['username'],
            (string) $data['password'],
            $request->ip(),
            (string) $request->header('User-Agent', '')
        );
        return ApiResponse::success($res, '登录成功');
    }

    public function logout(Request $request): Response
    {
        $auth = (string) $request->header('Authorization', '');
        if (str_starts_with($auth, 'Bearer ')) {
            (new JwtService())->revoke(trim(substr($auth, 7)));
        }
        return ApiResponse::success(null, '已退出');
    }
}
