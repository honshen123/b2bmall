<?php

declare(strict_types=1);

namespace app\controller\v1\h5;

use app\common\ApiResponse;
use app\common\Context;
use app\service\aftersale\AfterSaleService;
use app\service\finance\FinanceStatsService;
use app\service\order\OrderService;
use think\Request;
use think\Response;

/**
 * H5 配货端门店业务看板（历史订单、售后记录、采购统计）
 */
class StoreBoardController
{
    public function orders(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(50, max(1, (int) $request->get('page_size', 20)));
        $res = (new OrderService())->listForStore(Context::requireStoreId(), $request->get(), $page, $pageSize);
        return ApiResponse::paginated($res['list'], $res['total'], $page, $pageSize);
    }

    public function afterSales(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(50, max(1, (int) $request->get('page_size', 20)));
        $res = (new AfterSaleService())->list($request->get(), Context::requireStoreId(), $page, $pageSize);
        return ApiResponse::paginated($res['list'], $res['total'], $page, $pageSize);
    }

    public function stats(): Response
    {
        return ApiResponse::success((new FinanceStatsService())->storePurchaseStats(Context::requireStoreId()));
    }
}
