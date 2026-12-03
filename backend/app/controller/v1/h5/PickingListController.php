<?php

declare(strict_types=1);

namespace app\controller\v1\h5;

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

    public function submit(Request $request): Response
    {
        $data = (new CartPickingValidate())->checkOrFail($request->post(), 'picking_submit');
        $res = (new PickingListService())->submitFromCart(Context::requireStoreId(), $data);
        return ApiResponse::success($res, '当日配货清单已提交并实时同步门店');
    }

    public function replaceItem(Request $request, int $id, int $itemId): Response
    {
        $data = (new CartPickingValidate())->checkOrFail($request->post(), 'hq_replace');
        $res = (new PickingListService())->hqReplaceOutOfStockItem(
            Context::requireStoreId(),
            $id,
            $itemId,
            (int) $data['new_sku_id'],
            (int) $data['new_qty'],
            (string) $data['replace_reason'],
            (int) $data['version']
        );
        return ApiResponse::success($res, '已替换缺货商品，等待门店重新确认');
    }

    public function withdraw(Request $request, int $id): Response
    {
        $version = max(1, (int) $request->post('version', 1));
        $reason = trim((string) $request->post('reason', '总部撤回重新配货'));
        $res = (new PickingListService())->hqWithdrawPickingList(Context::requireStoreId(), $id, $version, $reason);
        return ApiResponse::success($res, '配货单已撤回');
    }

    public function logs(int $id): Response
    {
        return ApiResponse::success((new PickingListService())->listLogs(Context::requireStoreId(), $id));
    }
}
