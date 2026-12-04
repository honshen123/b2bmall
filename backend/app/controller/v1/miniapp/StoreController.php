<?php

declare(strict_types=1);

namespace app\controller\v1\miniapp;

use app\common\ApiResponse;
use app\common\Context;
use app\service\store\StoreApplyService;
use app\validate\StoreValidate;
use think\Request;
use think\Response;

class StoreController
{
    public function apply(Request $request): Response
    {
        $data = (new StoreValidate())->checkOrFail($request->post(), 'apply');
        $res = (new StoreApplyService())->apply(Context::actorId(), $data);
        return ApiResponse::success($res, '入驻申请已提交，请等待总部审核');
    }

    public function profile(): Response
    {
        $res = (new StoreApplyService())->profile(Context::actorId(), Context::storeId());
        return ApiResponse::success($res);
    }
}
