<?php

declare(strict_types=1);

namespace app\controller\v1\miniapp;

use app\common\ApiResponse;
use app\common\Context;
use app\service\product\CatalogQueryService;
use app\service\product\CategoryService;
use think\Request;
use think\Response;

class CatalogController
{
    public function categories(): Response
    {
        return ApiResponse::success((new CategoryService())->tree(true));
    }

    public function products(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(50, max(1, (int) $request->get('page_size', 20)));
        $res = (new CatalogQueryService())->listForStore(Context::storeId(), $request->get(), $page, $pageSize, false);

        return ApiResponse::success([
            'list'               => $res['list'],
            'total'              => $res['total'],
            'page'               => $page,
            'page_size'          => $pageSize,
            'has_more'           => ($page * $pageSize) < $res['total'],
            'price_visible_mode' => $res['price_visible_mode'],
            'warehouse_id'       => $res['warehouse_id'] ?? 1,
        ]);
    }

    public function detail(int $id): Response
    {
        return ApiResponse::success((new CatalogQueryService())->detailForStore(Context::storeId(), $id, false));
    }
}
