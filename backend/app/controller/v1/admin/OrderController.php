<?php

declare(strict_types=1);

namespace app\controller\v1\admin;

use app\common\ApiResponse;
use app\service\order\OrderService;
use think\facade\Db;
use think\Request;
use think\Response;

class OrderController
{
    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $res = (new OrderService())->listForAdmin($request->get(), $page, $pageSize);
        return ApiResponse::paginated($res['list'], $res['total'], $page, $pageSize);
    }

    public function detail(int $id): Response
    {
        return ApiResponse::success((new OrderService())->detailForAdmin($id));
    }

    public function updateRemark(Request $request, int $id): Response
    {
        $remark = trim((string) ($request->post('admin_remark') ?? $request->post('remark', '')));
        Db::name('orders')->where('id', $id)->update([
            'admin_remark' => mb_substr($remark, 0, 255),
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);
        return ApiResponse::success(null, '订单内部备注已更新');
    }

    public function cancel(Request $request, int $id): Response
    {
        $reason = trim((string) $request->post('reason', '总部人工取消未支付订单'));
        $res = (new OrderService())->adminCancelUnpaidOrder($id, \app\common\Context::actorId(), $reason);
        return ApiResponse::success($res, '待付款订单已取消并释放预占库存');
    }
}
