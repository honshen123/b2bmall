<?php

declare(strict_types=1);

namespace app\controller\v1\h5;

use app\common\ApiResponse;
use app\service\store\H5StoreService;
use think\Request;
use think\Response;

class StoreController
{
    public function index(Request $request): Response
    {
        $keyword = (string) $request->get('keyword', '');
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(50, max(1, (int) $request->get('page_size', 20)));

        $res = (new H5StoreService())->listAuthorizedStores($keyword, $page, $pageSize);
        return ApiResponse::paginated($res['list'], $res['total'], $page, $pageSize);
    }
}
