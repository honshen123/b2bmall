<?php

declare(strict_types=1);

namespace app\controller\v1\miniapp;

use app\common\ApiResponse;
use app\common\Context;
use app\service\aftersale\AfterSaleService;
use app\validate\FulfillmentAfterSaleValidate;
use think\Request;
use think\Response;

class AfterSaleController
{
    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(50, max(1, (int) $request->get('page_size', 20)));
        $res = (new AfterSaleService())->list($request->get(), Context::requireStoreId(), $page, $pageSize);
        return ApiResponse::paginated($res['list'], $res['total'], $page, $pageSize);
    }

    public function detail(int $id): Response
    {
        return ApiResponse::success((new AfterSaleService())->detail($id, Context::requireStoreId()));
    }

    public function apply(Request $request): Response
    {
        $data = (new FulfillmentAfterSaleValidate())->checkOrFail($request->post(), 'as_apply');
        return ApiResponse::success((new AfterSaleService())->apply(Context::requireStoreId(), Context::actorId(), $data), '售后申请已提交');
    }

    public function submitReturnExpress(Request $request, int $id): Response
    {
        $data = (new FulfillmentAfterSaleValidate())->checkOrFail($request->post(), 'as_return');
        return ApiResponse::success((new AfterSaleService())->submitReturnExpress(Context::requireStoreId(), $id, Context::actorId(), $data), '退货单号已提交');
    }
}
