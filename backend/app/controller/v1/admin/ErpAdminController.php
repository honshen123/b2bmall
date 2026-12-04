<?php

declare(strict_types=1);

namespace app\controller\v1\admin;

use app\common\ApiResponse;
use app\common\Context;
use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use app\integration\Jushuitan\Auth\JushuitanAuthService;
use app\integration\Jushuitan\Auth\JushuitanTokenManager;
use app\integration\Jushuitan\Client\JushuitanOpenApiClient;
use app\integration\Jushuitan\Repository\JushuitanIntegrationRepository;
use app\integration\Jushuitan\Service\JushuitanAfterSaleService;
use app\integration\Jushuitan\Service\JushuitanInventoryService;
use app\integration\Jushuitan\Service\JushuitanOrderService;
use app\integration\Jushuitan\Service\JushuitanOutboundService;
use think\facade\Db;
use think\Request;
use think\Response;

/**
 * PC 管理后台聚水潭 ERP 兼容路由控制器（V14.7 已 100% 统一委托新版 OpenAPI 主通道）
 * - 禁止调用任何 旧版 Legacy 或奇门旧服务；
 * - 统一任务表 erp_sync_tasks、统一审计日志 erp_sync_logs、统一告警表 erp_alert_records。
 */
class ErpAdminController
{
    public function saveAuth(Request $request): Response
    {
        $env = strtolower(trim((string) $request->post('env', 'sandbox')));
        $appKey = trim((string) $request->post('app_key', ''));
        $appSecret = trim((string) $request->post('app_secret', ''));
        $shopId = trim((string) $request->post('erp_shop_id', $request->post('shop_id', '')));
        if ($appKey === '') {
            throw new BusinessException(ErrorCode::BAD_REQUEST, 'app_key 不能为空');
        }

        $repo = new JushuitanIntegrationRepository();
        $integration = $repo->getIntegration($env);
        $repo->saveAppCredentials(
            (int) $integration['id'],
            (string) $integration['env'],
            $appKey,
            $appSecret,
            'SELF_MALL',
            null,
            Context::actorId()
        );
        if ($shopId !== '') {
            Db::name('erp_integrations')->where('id', (int) $integration['id'])->update([
                'shop_id'    => $shopId,
                'updated_by' => Context::actorId(),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        }

        return ApiResponse::success([
            'env'           => (string) $integration['env'],
            'app_key'       => $appKey,
            'secret_masked' => '***ENCRYPTED***',
        ], '聚水潭新版 OpenAPI 授权密钥已加密保存');
    }

    public function initToken(Request $request): Response
    {
        $env = strtolower(trim((string) $request->post('env', 'sandbox')));
        $code = trim((string) $request->post('code', ''));
        $res = (new JushuitanAuthService())->initToken($env, $code);
        return ApiResponse::success($res, '新版 OpenAPI 初始 Token 获取成功');
    }

    public function refreshToken(Request $request): Response
    {
        $env = strtolower(trim((string) $request->post('env', 'sandbox')));
        $token = (new JushuitanTokenManager())->getValidAccessToken($env);
        return ApiResponse::success([
            'env'         => $env,
            'has_token'   => $token !== '',
            'token_state' => (new JushuitanTokenManager())->getTokenStatusSummary($env),
        ], '新版 OpenAPI Token 刷新校验完成');
    }

    public function queryShops(Request $request): Response
    {
        $env = trim((string) $request->get('env', '')) ?: null;
        $resp = (new JushuitanOpenApiClient())->post('/open/shops/query', [
            'page_index' => 1,
            'page_size'  => 50,
        ], 'AUTH', 'QUERY_SHOPS', $env);
        return ApiResponse::success([
            'success' => $resp->isSuccess(),
            'code'    => $resp->bizCode,
            'msg'     => $resp->bizMessage,
            'datas'   => is_array($resp->data['datas'] ?? null) ? $resp->data['datas'] : [],
        ]);
    }

    public function listOrderSyncs(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $q = Db::name('erp_sync_tasks')->where('task_type', 'ORDER_PUSH');
        if ($status = strtoupper(trim((string) $request->get('sync_status', $request->get('task_status', ''))))) {
            $q->where('task_status', $status);
        }
        if ($env = strtolower(trim((string) $request->get('env', '')))) {
            $q->where('env', $env);
        }
        $total = (int) (clone $q)->count();
        $list = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        return ApiResponse::paginated($list, $total, $page, $pageSize);
    }

    public function manualPushOrder(Request $request, int $orderId): Response
    {
        $env = trim((string) $request->post('env', '')) ?: null;
        $res = (new JushuitanOrderService())->uploadOrderBatch([$orderId], $env, true);
        return ApiResponse::success($res, '订单已通过新版 OpenAPI 执行手动补推');
    }

    public function manualPushAfterSale(Request $request, int $afterSaleId): Response
    {
        $env = trim((string) $request->post('env', '')) ?: null;
        $res = (new JushuitanAfterSaleService())->pushAfterSale($afterSaleId, $env);
        return ApiResponse::success($res, '售后单已通过新版 OpenAPI 执行手动补推');
    }

    public function syncInventory(Request $request): Response
    {
        $warehouseId = max(1, (int) $request->post('warehouse_id', 1));
        $begin = (string) $request->post('modified_begin', date('Y-m-d H:i:s', time() - 7200));
        $end = (string) $request->post('modified_end', date('Y-m-d H:i:s'));
        $env = trim((string) $request->post('env', '')) ?: null;
        $res = (new JushuitanInventoryService())->syncIncrementalByWarehouse($warehouseId, $begin, $end, $env);
        return ApiResponse::success($res, '新版 OpenAPI 分仓增量库存同步与对账完成');
    }

    public function pullOutbound(Request $request): Response
    {
        $begin = trim((string) $request->post('modified_begin', date('Y-m-d H:i:s', time() - 7200)));
        $end = trim((string) $request->post('modified_end', date('Y-m-d H:i:s')));
        $env = trim((string) $request->post('env', '')) ?: null;
        $res = (new JushuitanOutboundService())->reconcileOutboundByTimeWindow($begin, $end, $env);
        return ApiResponse::success($res, '新版 OpenAPI 出库单兜底补偿拉取完成');
    }

    public function listApiLogs(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $q = Db::name('erp_sync_logs');
        if ($bizType = strtoupper(trim((string) $request->get('biz_type', '')))) {
            $q->where('biz_type', $bizType);
        }
        if ($bizNo = trim((string) $request->get('biz_no', ''))) {
            $q->where('biz_no', $bizNo);
        }
        if ($env = strtolower(trim((string) $request->get('env', '')))) {
            $q->where('env', $env);
        }
        $total = (int) (clone $q)->count();
        $list = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        return ApiResponse::paginated($list, $total, $page, $pageSize);
    }
}
