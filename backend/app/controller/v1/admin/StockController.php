<?php

declare(strict_types=1);

namespace app\controller\v1\admin;

use app\common\ApiResponse;
use app\common\Context;
use app\service\stock\StockService;
use app\validate\ProductValidate;
use think\facade\Db;
use think\Request;
use think\Response;

class StockController
{
    public function warehouses(): Response
    {
        return ApiResponse::success(Db::name('warehouses')->order('id', 'asc')->select()->toArray());
    }

    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $res = (new StockService())->listStocks($request->get(), $page, $pageSize);
        return ApiResponse::paginated($res['list'], $res['total'], $page, $pageSize);
    }

    public function adjust(Request $request): Response
    {
        $data = (new ProductValidate())->checkOrFail($request->post(), 'stock_adjust');
        $res = (new StockService())->manualAdjust(
            (int) $data['warehouse_id'],
            (int) $data['sku_id'],
            (int) $data['delta_qty'],
            Context::actorId(),
            (string) ($data['remark'] ?? '')
        );
        return ApiResponse::success($res, '库存调整成功');
    }

    public function logs(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $res = (new StockService())->listLogs($request->get(), $page, $pageSize);
        return ApiResponse::paginated($res['list'], $res['total'], $page, $pageSize);
    }

    public function reconciliations(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $query = Db::name('stock_reconciliation_logs');
        if (!empty($request->get('handle_status'))) {
            $query->where('handle_status', (string) $request->get('handle_status'));
        }
        $total = (int) (clone $query)->count();
        $list = $query->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        return ApiResponse::paginated($list, $total, $page, $pageSize);
    }

    public function updateSafetyStock(Request $request): Response
    {
        $warehouseId = (int) $request->post('warehouse_id', 0);
        $skuId = (int) $request->post('sku_id', 0);
        $safetyStock = (int) $request->post('safety_stock', 20);
        $res = (new StockService())->updateSafetyStock($warehouseId, $skuId, $safetyStock, Context::actorId());
        return ApiResponse::success($res, '安全库存预警阈值已更新');
    }
}
