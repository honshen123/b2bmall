<?php

declare(strict_types=1);

namespace app\controller\v1\admin;

use app\common\ApiResponse;
use app\common\Context;
use app\service\product\StoreAgreementPriceService;
use app\validate\ProductValidate;
use think\Request;
use think\Response;

class StorePriceController
{
    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $res = (new StoreAgreementPriceService())->list($request->get(), $page, $pageSize);
        return ApiResponse::paginated($res['list'], $res['total'], $page, $pageSize);
    }

    public function upsert(Request $request): Response
    {
        $data = (new ProductValidate())->checkOrFail($request->post(), 'agreement_price');
        return ApiResponse::success((new StoreAgreementPriceService())->upsert($data, Context::actorId()), '门店独立协议价保存成功');
    }

    public function delete(int $id): Response
    {
        (new StoreAgreementPriceService())->delete($id);
        return ApiResponse::success(null, '协议价已删除');
    }
}
