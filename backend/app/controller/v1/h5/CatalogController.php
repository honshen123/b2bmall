<?php

declare(strict_types=1);

namespace app\controller\v1\h5;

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
        // Context::storeId() 已由 StoreIsolationMiddleware('H5') 校验并注入目标门店
        $res = (new CatalogQueryService())->listForStore(Context::requireStoreId(), $request->get(), $page, $pageSize, true);

        return ApiResponse::success([
            'list'               => $res['list'],
            'total'              => $res['total'],
            'page'               => $page,
            'page_size'          => $pageSize,
            'has_more'           => ($page * $pageSize) < $res['total'],
            'store_id'           => Context::requireStoreId(),
            'warehouse_id'       => $res['warehouse_id'] ?? 1,
        ]);
    }
}
