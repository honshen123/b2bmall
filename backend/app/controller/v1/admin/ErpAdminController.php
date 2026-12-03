<?php

declare(strict_types=1);

namespace app\controller\v1\admin;

use app\common\ApiResponse;
use app\common\Context;
use app\integration\Jushuitan\Legacy\JushuitanAfterSaleService;
use app\integration\Jushuitan\Legacy\JushuitanAuthService;
use app\integration\Jushuitan\Legacy\JushuitanInventoryService;
use app\integration\Jushuitan\Legacy\JushuitanLogisticsService;
use app\integration\Jushuitan\Legacy\JushuitanOrderService;
use app\integration\Jushuitan\Legacy\JushuitanProductService;
use think\facade\Db;
use think\Request;
use think\Response;

/**
 * PC 管理后台聚水潭 ERP 授权、推单监控、手动补推与对账补偿控制器
 */
class ErpAdminController
{
    public function saveAuth(Request $request): Response
    {
        $res = (new JushuitanAuthService())->saveAppCredentials(
            trim((string) $request->post('app_key', '')),
            trim((string) $request->post('app_secret', '')),
            trim((string) $request->post('erp_shop_id', '')),
            Context::actorId(),
            trim((string) $request->post('app_name', '自有商城应用'))
        );
        return ApiResponse::success($res, '聚水潭授权密钥已加密保存');
    }

    public function initToken(Request $request): Response
    {
        $res = (new JushuitanAuthService())->getInitToken(
            trim((string) $request->post('app_key', '')),
            trim((string) $request->post('code', ''))
        );
        return ApiResponse::success($res, '初始Token获取成功');
    }

    public function refreshToken(Request $request): Response
    {
        $res = (new JushuitanAuthService())->refreshToken(
            trim((string) $request->post('app_key', '')),
            (bool) $request->post('force', false)
        );
        return ApiResponse::success($res, 'Token刷新成功');
    }

    public function queryShops(): Response
    {
        return ApiResponse::success((new JushuitanProductService())->queryShops());
    }

    public function listOrderSyncs(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $q = Db::name('erp_order_syncs');
        if (!empty($request->get('sync_status'))) {
            $q->where('sync_status', (string) $request->get('sync_status'));
        }
        $total = (int) (clone $q)->count();
        $list = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        return ApiResponse::paginated($list, $total, $page, $pageSize);
    }

    public function manualPushOrder(int $orderId): Response
    {
        return ApiResponse::success((new JushuitanOrderService())->pushOrder($orderId), '订单手动补推ERP成功');
    }

    public function manualPushAfterSale(int $afterSaleId): Response
    {
        return ApiResponse::success(
            (new JushuitanAfterSaleService())->pushAfterSale($afterSaleId, 'MANUAL', Context::actorId()),
            '售后单手动补推ERP成功'
        );
    }

    public function syncInventory(Request $request): Response
    {
        $warehouseId = max(1, (int) $request->post('warehouse_id', 1));
        $begin = (string) $request->post('modified_begin', date('Y-m-d H:i:s', time() - 7200));
        $end = (string) $request->post('modified_end', date('Y-m-d H:i:s'));
        return ApiResponse::success((new JushuitanInventoryService())->syncInventoryByWindow($warehouseId, $begin, $end), '库存同步与对账完成');
    }

    public function pullOutbound(Request $request): Response
    {
        $startTs = max(1, (int) $request->post('start_ts', 1));
        return ApiResponse::success((new JushuitanLogisticsService())->pullOutboundByStartTs($startTs), '出库单兜底补偿拉取完成');
    }

    public function listApiLogs(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $q = Db::name('erp_api_logs');
        if (!empty($request->get('biz_type'))) {
            $q->where('biz_type', (string) $request->get('biz_type'));
        }
        if (!empty($request->get('biz_no'))) {
            $q->where('biz_no', trim((string) $request->get('biz_no')));
        }
        $total = (int) (clone $q)->count();
        $list = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        return ApiResponse::paginated($list, $total, $page, $pageSize);
    }
}
