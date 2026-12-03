<?php

declare(strict_types=1);

namespace app\controller\v1\admin;

use app\common\Context;
use app\common\ApiResponse;
use app\integration\Jushuitan\Legacy\JushuitanService;
use app\integration\Jushuitan\Qimen\Service\ErpMonitorService;
use think\facade\Db;
use think\Request;
use think\Response;

/**
 * 后台聚水潭奇门 ERP 运维与异常监控控制器
 */
final class ErpQimenMonitorController
{
    /** GET /api/v1/admin/erp/qimen/health 异常监控健康看板 */
    public function health(): Response
    {
        return ApiResponse::success((new ErpMonitorService())->getHealthSnapshot());
    }

    /** GET /api/v1/admin/erp/qimen/alerts 告警工单列表 */
    public function alerts(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $status = trim((string) $request->get('status', ''));

        $q = Db::name('erp_alert_records');
        if ($status !== '') {
            $q->where('status', strtoupper($status));
        }

        $total = (int) (clone $q)->count();
        $list = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        return ApiResponse::paginated($list, $total, $page, $pageSize);
    }

    /** POST /api/v1/admin/erp/qimen/alerts/:id/resolve 标记告警已解决 */
    public function resolveAlert(int $id): Response
    {
        (new ErpMonitorService())->resolveAlert($id, Context::actorId());
        return ApiResponse::success(null, 'ERP告警已标记为已解决');
    }

    /** POST /api/v1/admin/erp/qimen/sku-mappings 绑定/更新 SKU 映射 */
    public function saveSkuMapping(Request $request): Response
    {
        (new JushuitanService())->bindSkuMapping(
            (int) $request->post('sku_id', 0),
            (string) $request->post('erp_sku_id', ''),
            (string) $request->post('erp_item_id', ''),
            (bool) $request->post('is_combine', false)
        );
        return ApiResponse::success(null, 'ERP商品SKU映射保存成功');
    }

    /** POST /api/v1/admin/erp/qimen/orders/:orderId/retry 人工手动补推订单 */
    public function manualRetryOrder(int $orderId): Response
    {
        $resp = (new JushuitanService())->pushOrder($orderId, true);
        return ApiResponse::success([
            'success'      => $resp->success,
            'erp_order_no' => $resp->erpOrderNo,
            'error_code'   => $resp->errorCode,
            'error_msg'    => $resp->errorMessage,
        ], $resp->success ? '手动补推成功' : '补推未成功，请查看日志');
    }
}
