<?php

declare(strict_types=1);

namespace app\controller\v1\h5;

use app\common\ApiResponse;
use app\common\Context;
use app\service\cart\CartService;
use app\validate\CartPickingValidate;
use think\Request;
use think\Response;

class CartController
{
    public function index(): Response
    {
        return ApiResponse::success((new CartService())->getStoreCart(Context::requireStoreId()));
    }

    public function addItem(Request $request): Response
    {
        $data = (new CartPickingValidate())->checkOrFail($request->post(), 'cart_add');
        $res = (new CartService())->addItem(
            Context::requireStoreId(),
            (int) $data['sku_id'],
            (int) $data['qty'],
            'HQ_H5'
        );
        return ApiResponse::success($res, '已为门店加入配货购物车');
    }

    public function updateItem(Request $request, int $id): Response
    {
        $data = (new CartPickingValidate())->checkOrFail($request->put(), 'cart_update');
        $isChecked = isset($data['is_checked']) ? (int) $data['is_checked'] : null;
        $res = (new CartService())->updateItem(Context::requireStoreId(), $id, (int) $data['qty'], $isChecked);
        return ApiResponse::success($res, '已更新门店配货数量');
    }

    public function removeItem(int $id): Response
    {
        return ApiResponse::success((new CartService())->removeItem(Context::requireStoreId(), $id), '已移除商品');
    }
}
