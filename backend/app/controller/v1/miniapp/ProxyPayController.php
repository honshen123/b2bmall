<?php

declare(strict_types=1);

namespace app\controller\v1\miniapp;

use app\common\ApiResponse;
use app\common\Context;
use app\service\payment\ProxyPayService;
use app\validate\OrderPayValidate;
use think\Request;
use think\Response;

class ProxyPayController
{
    public function create(Request $request): Response
    {
        $data = (new OrderPayValidate())->checkOrFail($request->post(), 'proxy_create');
        $res = (new ProxyPayService())->createToken(
            Context::requireStoreId(),
            Context::actorId(),
            (int) $data['order_id'],
            (string) ($data['share_message'] ?? '')
        );
        return ApiResponse::success($res, '代付分享链接生成成功');
    }

    public function inspect(string $token): Response
    {
        return ApiResponse::success((new ProxyPayService())->inspectToken($token));
    }

    public function pay(Request $request, string $token): Response
    {
        $data = (new OrderPayValidate())->checkOrFail($request->post(), 'proxy_pay');
        $res = (new ProxyPayService())->payByToken(
            $token,
            (string) $data['wx_code'],
            (string) ($data['payer_nickname'] ?? '')
        );
        return ApiResponse::success($res, '代付预下单成功');
    }
}
