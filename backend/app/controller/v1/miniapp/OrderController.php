<?php

declare(strict_types=1);

namespace app\controller\v1\miniapp;

use app\common\ApiResponse;
use app\common\Context;
use app\service\order\OrderService;
use app\validate\OrderPayValidate;
use think\Request;
use think\Response;

class OrderController
{
    private function normalizeOrderPayload(array $raw): array
    {
        if (empty($raw['order_source']) && !empty($raw['source_type'])) {
            $raw['order_source'] = $raw['source_type'] === 'CART' ? 'STORE_CART' : $raw['source_type'];
        }
        if (($raw['order_source'] ?? '') === 'CART') {
            $raw['order_source'] = 'STORE_CART';
        }
        if (!isset($raw['picking_version']) && isset($raw['picking_list_version'])) {
            $raw['picking_version'] = $raw['picking_list_version'];
        }
        if (!isset($raw['store_remark']) && isset($raw['buyer_remark'])) {
            $raw['store_remark'] = $raw['buyer_remark'];
        }
        return $raw;
    }

    public function preview(Request $request): Response
    {
        $data = (new OrderPayValidate())->checkOrFail($this->normalizeOrderPayload($request->post()), 'order_preview');
        return ApiResponse::success((new OrderService())->preview(Context::requireStoreId(), $data));
    }

    public function create(Request $request): Response
    {
        $data = (new OrderPayValidate())->checkOrFail($this->normalizeOrderPayload($request->post()), 'order_create');
        $res = (new OrderService())->createOrder(Context::requireStoreId(), Context::actorId(), $data);
        return ApiResponse::success($res, '订单创建成功，请在15分钟内完成支付');
    }

    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(50, max(1, (int) $request->get('page_size', 20)));
        $res = (new OrderService())->listForStore(Context::requireStoreId(), $request->get(), $page, $pageSize);
        return ApiResponse::paginated($res['list'], $res['total'], $page, $pageSize);
    }

    public function detail(int $id): Response
    {
        return ApiResponse::success((new OrderService())->detailForStore(Context::requireStoreId(), $id));
    }

    public function cancel(Request $request, int $id): Response
    {
        $data = (new OrderPayValidate())->checkOrFail($request->post(), 'order_cancel');
        $res = (new OrderService())->cancelOrder(
            Context::requireStoreId(),
            $id,
            Context::actorId(),
            (string) ($data['cancel_reason'] ?? '')
        );
        return ApiResponse::success($res, '订单已取消，预占库存已释放');
    }
}
