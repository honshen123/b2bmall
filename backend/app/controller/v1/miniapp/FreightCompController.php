<?php

declare(strict_types=1);

namespace app\controller\v1\miniapp;

use app\common\ApiResponse;
use app\common\Context;
use app\service\aftersale\FreightCompensationService;
use app\validate\FulfillmentAfterSaleValidate;
use think\Request;
use think\Response;

class FreightCompController
{
    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(50, max(1, (int) $request->get('page_size', 20)));
        $res = (new FreightCompensationService())->list(Context::requireStoreId(), $request->get(), $page, $pageSize);
        return ApiResponse::paginated($res['list'], $res['total'], $page, $pageSize);
    }

    public function apply(Request $request): Response
    {
        $data = (new FulfillmentAfterSaleValidate())->checkOrFail($request->post(), 'fc_apply');
        return ApiResponse::success((new FreightCompensationService())->apply(Context::requireStoreId(), $data), '运费补偿登记已提交');
    }
}
