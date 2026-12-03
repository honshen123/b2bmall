<?php

declare(strict_types=1);

namespace app\controller\v1\miniapp;

use app\common\ApiResponse;
use app\common\Context;
use app\service\cart\PickingListService;
use app\validate\CartPickingValidate;
use think\Request;
use think\Response;

class PickingListController
{
    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(50, max(1, (int) $request->get('page_size', 20)));
        $res = (new PickingListService())->listByStore(Context::requireStoreId(), $request->get(), $page, $pageSize);
        return ApiResponse::paginated($res['list'], $res['total'], $page, $pageSize);
    }

    public function detail(int $id): Response
    {
        return ApiResponse::success((new PickingListService())->detail(Context::requireStoreId(), $id));
    }

    public function adjustItem(Request $request, int $id, int $itemId): Response
    {
        $data = (new CartPickingValidate())->checkOrFail($request->put(), 'store_adjust');
        $res = (new PickingListService())->storeAdjustItemQty(
            Context::requireStoreId(),
            $id,
            $itemId,
            (int) $data['qty'],
            (int) $data['version']
        );
        return ApiResponse::success($res, '配货数量已调整并同步总部');
    }

    public function removeItem(Request $request, int $id, int $itemId): Response
    {
        $data = (new CartPickingValidate())->checkOrFail($request->param(), 'store_remove');
        $res = (new PickingListService())->storeRemoveItem(
            Context::requireStoreId(),
            $id,
            $itemId,
            (int) $data['version']
        );
        return ApiResponse::success($res, '已从配货清单移除商品');
    }

    public function confirmReplacement(Request $request, int $id): Response
    {
        $data = (new CartPickingValidate())->checkOrFail($request->post(), 'store_reconfirm');
        $res = (new PickingListService())->storeConfirmReplacement(
            Context::requireStoreId(),
            $id,
            (int) $data['version']
        );
        return ApiResponse::success($res, '已确认替换商品，可进入订单结算');
    }
}
