<?php

declare(strict_types=1);

namespace app\controller\v1\admin;

use app\common\Context;
use app\common\exception\BusinessException;
use app\common\ApiResponse;
use app\enum\ErrorCode;
use app\integration\Jushuitan\Auth\JushuitanAuthService;
use app\integration\Jushuitan\Auth\JushuitanTokenManager;
use app\integration\Jushuitan\Client\JushuitanOpenApiClient;
use app\integration\Jushuitan\Repository\JushuitanIntegrationRepository;
use app\integration\Jushuitan\Service\JushuitanAfterSaleService;
use app\integration\Jushuitan\Service\JushuitanInventoryService;
use app\integration\Jushuitan\Service\JushuitanOrderService;
use app\integration\Jushuitan\Service\JushuitanOutboundService;
use app\integration\Jushuitan\Webhook\JushuitanMessagePushHandler;
use think\facade\Db;
use think\Request;
use think\Response;
use Throwable;

/**
 * 聚水潭新版 OpenAPI 后台管理、映射配置、日志监控与异常补偿控制器
 * 严格遵循：
 * 1. 固定 jst_driver=openapi，不暴露第一期停用的 jst_qimen 配置；
 * 2. app_secret / webhook_secret / access_token / refresh_token 全程 AES-256-GCM 加密存储，后台永不明文回显；
 * 3. 覆盖环境切换、授权配置、Token状态、店铺与分仓配置、SKU/物流映射、连通性测试、四类日志、手动重试与异常告警。
 */
final class ErpOpenApiAdminController
{
    /** GET /api/v1/admin/erp/openapi/overview 总览看板（环境、Token状态、任务与告警汇总） */
    public function overview(Request $request): Response
    {
        $env = strtolower(trim((string) $request->get('env', '')));
        $repo = new JushuitanIntegrationRepository();
        $integration = $repo->getIntegration($env !== '' ? $env : null);
        $envNorm = (string) $integration['env'];

        $tokenStatus = (new JushuitanTokenManager($repo))->getTokenStatusSummary($envNorm);

        $since24h = date('Y-m-d H:i:s', time() - 86400);
        $total24h = (int) Db::name('erp_sync_logs')->where('env', $envNorm)->where('created_at', '>=', $since24h)->count();
        $failed24h = (int) Db::name('erp_sync_logs')->where('env', $envNorm)->where('created_at', '>=', $since24h)->where('is_success', 0)->count();

        $retryWaitTasks = (int) Db::name('erp_sync_tasks')->where('env', $envNorm)->where('task_status', 'RETRY_WAIT')->count();
        $runningTasks = (int) Db::name('erp_sync_tasks')->where('env', $envNorm)->where('task_status', 'RUNNING')->count();
        $timeoutVerifyTasks = (int) Db::name('erp_sync_tasks')->where('env', $envNorm)->where('task_status', 'TIMEOUT_VERIFY')->count();
        $failedTasks = (int) Db::name('erp_sync_tasks')->where('env', $envNorm)->where('task_status', 'FAILED')->count();
        $manualVerifyTasks = (int) Db::name('erp_sync_tasks')->where('env', $envNorm)->whereIn('task_status', ['MANUAL_VERIFY', 'MANUAL_INTERVENE'])->count();
        $pendingTasks = (int) Db::name('erp_sync_tasks')->where('env', $envNorm)->whereIn('task_status', ['PENDING', 'RETRY_WAIT', 'RUNNING', 'FAILED', 'TIMEOUT_VERIFY'])->count();

        return ApiResponse::success([
            'driver'               => 'openapi',
            'active_integration'   => $integration,
            'token_status'         => $tokenStatus,
            'last_24h_calls'       => $total24h,
            'last_24h_failures'    => $failed24h,
            'pending_tasks'        => $pendingTasks,
            'retry_wait_tasks'     => $retryWaitTasks,
            'running_tasks'        => $runningTasks,
            'timeout_verify_tasks' => $timeoutVerifyTasks,
            'failed_tasks'         => $failedTasks,
            'manual_verify_tasks'  => $manualVerifyTasks,
            'manual_intervene'     => $manualVerifyTasks,
            'failed_webhooks'      => (int) Db::name('erp_webhook_inbox')->where('env', $envNorm)->where('process_status', 'FAILED')->count(),
            'open_alerts'          => (int) Db::name('erp_alert_records')->where('status', 'OPEN')->whereIn('env', [$envNorm, ''])->count(),
        ]);
    }

    /** GET /api/v1/admin/erp/openapi/integrations 获取沙箱与正式两套环境实例配置 */
    public function listIntegrations(): Response
    {
        $rows = Db::name('erp_integrations')
            ->where('provider', 'JUSHUITAN')
            ->where('driver', 'openapi')
            ->order('id', 'asc')
            ->select()
            ->toArray();

        foreach ($rows as &$r) {
            $r['inventory_rule'] = !empty($r['inventory_rule_json']) ? (json_decode((string) $r['inventory_rule_json'], true) ?: []) : [];
        }
        unset($r);

        return ApiResponse::success(['driver' => 'openapi', 'integrations' => $rows]);
    }

    /** PUT /api/v1/admin/erp/openapi/integrations 更新环境配置、店铺编号 shop_id、限流与库存口径或切换活跃环境 */
    public function saveIntegration(Request $request): Response
    {
        $env = strtolower(trim((string) $request->post('env', 'sandbox')));
        if (!in_array($env, ['sandbox', 'prod'], true)) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, 'env 仅支持 sandbox 或 prod');
        }

        $now = date('Y-m-d H:i:s');
        $isActive = (int) ((bool) $request->post('is_active', false));
        $inventoryRule = $request->post('inventory_rule');

        Db::transaction(function () use ($request, $env, $isActive, $inventoryRule, $now) {
            if ($isActive === 1) {
                Db::name('erp_integrations')
                    ->where('provider', 'JUSHUITAN')
                    ->where('driver', 'openapi')
                    ->update(['is_active' => 0, 'updated_at' => $now]);
            }

            $update = [
                'driver'             => 'openapi',
                'shop_id'            => trim((string) $request->post('shop_id', '')),
                'base_url'           => trim((string) $request->post('base_url', $env === 'sandbox' ? 'https://dev-api.jushuitan.com' : 'https://openapi.jushuitan.com')),
                'api_version'        => trim((string) $request->post('api_version', '2')) ?: '2',
                'rate_limit_per_sec' => max(1, (int) $request->post('rate_limit_per_sec', 5)),
                'rate_limit_per_min' => max(1, (int) $request->post('rate_limit_per_min', 100)),
                'is_active'          => $isActive,
                'updated_by'         => Context::actorId(),
                'updated_at'         => $now,
            ];
            if (is_array($inventoryRule)) {
                $update['inventory_rule_json'] = json_encode($inventoryRule, JSON_UNESCAPED_UNICODE);
            }

            Db::name('erp_integrations')
                ->where('provider', 'JUSHUITAN')
                ->where('env', $env)
                ->update($update);
        });

        return ApiResponse::success(null, "聚水潭 [{$env}] 环境配置已更新");
    }

    /** PUT /api/v1/admin/erp/openapi/credentials 保存授权凭据（Secret 强制 AES-256-GCM 加密，永不明文回显） */
    public function saveCredentials(Request $request): Response
    {
        $env = strtolower(trim((string) $request->post('env', 'sandbox')));
        $appKey = trim((string) $request->post('app_key', ''));
        $appSecret = trim((string) $request->post('app_secret', ''));
        $authMode = strtoupper(trim((string) $request->post('auth_mode', 'SELF_MALL')));
        $webhookSecret = $request->post('webhook_secret', null);

        if ($appKey === '') {
            throw new BusinessException(ErrorCode::BAD_REQUEST, 'app_key 不能为空');
        }

        $repo = new JushuitanIntegrationRepository();
        $integration = $repo->getIntegration($env);
        $repo->saveAppCredentials(
            (int) $integration['id'],
            $env,
            $appKey,
            $appSecret,
            $authMode,
            is_string($webhookSecret) ? trim($webhookSecret) : null,
            Context::actorId()
        );

        return ApiResponse::success([
            'env'           => $env,
            'app_key'       => $appKey,
            'secret_masked' => '***ENCRYPTED***',
        ], '聚水潭 API 授权凭据已加密保存');
    }

    /** GET /api/v1/admin/erp/openapi/token-status 查看当前环境 Token 状态（脱敏） */
    public function tokenStatus(Request $request): Response
    {
        $env = strtolower(trim((string) $request->get('env', 'prod')));
        return ApiResponse::success((new JushuitanTokenManager())->getTokenStatusSummary($env));
    }

    /** POST /api/v1/admin/erp/openapi/init-token 商家自有商城初始化换取 Token */
    public function initToken(Request $request): Response
    {
        $env = strtolower(trim((string) $request->post('env', 'sandbox')));
        $code = trim((string) $request->post('code', ''));
        $res = (new JushuitanAuthService())->initToken($env, $code);
        return ApiResponse::success($res, 'Token 初始化获取成功');
    }

    /** POST /api/v1/admin/erp/openapi/test-connection 一键连通性测试（调用 /open/shops/query） */
    public function testConnection(Request $request): Response
    {
        $env = strtolower(trim((string) $request->post('env', 'sandbox')));
        $client = new JushuitanOpenApiClient();
        try {
            $resp = $client->post('/open/shops/query', ['page_index' => 1, 'page_size' => 10], 'AUTH', 'CONN_TEST', $env);
            return ApiResponse::success([
                'env'         => $env,
                'connected'   => $resp->isSuccess(),
                'http_status' => $resp->httpStatus,
                'biz_code'    => $resp->bizCode,
                'biz_message' => $resp->bizMessage,
                'cost_ms'     => $resp->costMs,
                'shop_count'  => is_array($resp->data['datas'] ?? null) ? count($resp->data['datas']) : 0,
            ]);
        } catch (Throwable $e) {
            return ApiResponse::success([
                'env'       => $env,
                'connected' => false,
                'error'     => $e->getMessage(),
            ]);
        }
    }

    /** GET/POST 分仓映射管理 */
    public function listWarehouseMappings(): Response
    {
        $rows = Db::name('erp_warehouse_mappings')->order('id', 'asc')->select()->toArray();
        return ApiResponse::success($rows);
    }

    public function saveWarehouseMapping(Request $request): Response
    {
        $env = strtolower(trim((string) $request->post('env', 'prod')));
        $integration = (new JushuitanIntegrationRepository())->getIntegration($env);
        $warehouseId = (int) $request->post('warehouse_id', 0);
        $wmsCoId = (int) $request->post('erp_wms_co_id', 0);
        if ($warehouseId <= 0 || $wmsCoId <= 0) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, 'warehouse_id 与 erp_wms_co_id 均须大于 0');
        }

        $now = date('Y-m-d H:i:s');
        $exists = Db::name('erp_warehouse_mappings')
            ->where('integration_id', (int) $integration['id'])
            ->where('warehouse_id', $warehouseId)
            ->find();

        $data = [
            'erp_wms_co_id'          => $wmsCoId,
            'erp_warehouse_code'     => trim((string) $request->post('erp_warehouse_code', '')),
            'erp_warehouse_name'     => trim((string) $request->post('erp_warehouse_name', '')),
            'is_default'             => (int) ((bool) $request->post('is_default', false)),
            'sync_inventory_enabled' => (int) ((bool) $request->post('sync_inventory_enabled', true)),
            'status'                 => (int) ((bool) $request->post('status', true)),
            'updated_at'             => $now,
        ];

        if ($exists) {
            Db::name('erp_warehouse_mappings')->where('id', $exists['id'])->update($data);
        } else {
            $data['integration_id'] = (int) $integration['id'];
            $data['warehouse_id'] = $warehouseId;
            $data['created_at'] = $now;
            Db::name('erp_warehouse_mappings')->insert($data);
        }
        return ApiResponse::success(null, '分仓映射保存成功');
    }

    /** GET/POST/PUT/DELETE SKU 映射管理（支持重复校验、编辑、启停与安全解绑） */
    public function listSkuMappings(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $q = Db::name('erp_sku_mappings')
            ->alias('m')
            ->leftJoin('product_skus sku', 'sku.id = m.sku_id')
            ->leftJoin('products p', 'p.id = sku.product_id')
            ->where('m.erp_platform', 'JUSHUITAN');
        $keyword = trim((string) $request->get('keyword', ''));
        if ($keyword !== '') {
            $kw = "%{$keyword}%";
            $q->where(static function ($sub) use ($kw): void {
                $sub->whereLike('m.erp_sku_id', $kw)
                    ->whereOrLike('m.erp_item_id', $kw)
                    ->whereOrLike('sku.sku_code', $kw)
                    ->whereOrLike('p.name', $kw);
            });
        }
        if ($request->get('sync_status', '') !== '') {
            $q->where('m.sync_status', (string) $request->get('sync_status'));
        }
        $total = (int) (clone $q)->count();
        $list = $q
            ->field('m.*, sku.sku_code, sku.spec_name, p.name AS product_name')
            ->order('m.id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();
        return ApiResponse::paginated($list, $total, $page, $pageSize);
    }

    public function saveSkuMapping(Request $request): Response
    {
        $skuId = (int) $request->post('sku_id', 0);
        $erpSkuId = trim((string) $request->post('erp_sku_id', ''));
        if ($skuId <= 0 || $erpSkuId === '') {
            throw new BusinessException(ErrorCode::BAD_REQUEST, 'sku_id 与 erp_sku_id 不能为空');
        }
        if (!Db::name('product_skus')->where('id', $skuId)->find()) {
            throw new BusinessException(ErrorCode::NOT_FOUND, "本地 SKU#{$skuId} 不存在");
        }
        $conflict = Db::name('erp_sku_mappings')
            ->where('erp_platform', 'JUSHUITAN')
            ->where('erp_sku_id', $erpSkuId)
            ->where('sku_id', '<>', $skuId)
            ->find();
        if ($conflict) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, "聚水潭 SKU 编码 {$erpSkuId} 已绑定至本地 SKU#{$conflict['sku_id']}，禁止重复映射");
        }

        $now = date('Y-m-d H:i:s');
        $exists = Db::name('erp_sku_mappings')->where('erp_platform', 'JUSHUITAN')->where('sku_id', $skuId)->find();
        $data = [
            'erp_sku_id'     => $erpSkuId,
            'erp_item_id'    => trim((string) $request->post('erp_item_id', '')),
            'is_combine'     => (int) ((bool) $request->post('is_combine', false)),
            'sync_status'    => (string) $request->post('sync_status', '1') === '0' ? '0' : '1',
            'last_synced_at' => $now,
            'updated_at'     => $now,
        ];
        if ($exists) {
            Db::name('erp_sku_mappings')->where('id', $exists['id'])->update($data);
            $id = (int) $exists['id'];
        } else {
            $data['sku_id'] = $skuId;
            $data['erp_platform'] = 'JUSHUITAN';
            $data['created_at'] = $now;
            $id = (int) Db::name('erp_sku_mappings')->insertGetId($data);
        }
        return ApiResponse::success(Db::name('erp_sku_mappings')->where('id', $id)->find(), 'SKU映射保存成功');
    }

    public function updateSkuMapping(Request $request, int $id): Response
    {
        $row = Db::name('erp_sku_mappings')->where('id', $id)->where('erp_platform', 'JUSHUITAN')->find();
        if (!$row) {
            throw new BusinessException(ErrorCode::NOT_FOUND, 'ERP SKU 映射记录不存在');
        }
        $erpSkuId = trim((string) $request->put('erp_sku_id', $row['erp_sku_id']));
        if ($erpSkuId === '') {
            throw new BusinessException(ErrorCode::BAD_REQUEST, 'erp_sku_id 不能为空');
        }
        $conflict = Db::name('erp_sku_mappings')
            ->where('erp_platform', 'JUSHUITAN')
            ->where('erp_sku_id', $erpSkuId)
            ->where('id', '<>', $id)
            ->find();
        if ($conflict) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, "聚水潭 SKU 编码 {$erpSkuId} 已被其他记录绑定，禁止重复映射");
        }
        $now = date('Y-m-d H:i:s');
        Db::name('erp_sku_mappings')->where('id', $id)->update([
            'erp_sku_id'     => $erpSkuId,
            'erp_item_id'    => trim((string) $request->put('erp_item_id', (string) ($row['erp_item_id'] ?? ''))),
            'is_combine'     => (int) ((bool) $request->put('is_combine', (bool) ($row['is_combine'] ?? false))),
            'last_synced_at' => $now,
            'updated_at'     => $now,
        ]);
        return ApiResponse::success(Db::name('erp_sku_mappings')->where('id', $id)->find(), 'ERP SKU 映射已更新');
    }

    public function toggleSkuMappingStatus(Request $request, int $id): Response
    {
        $row = Db::name('erp_sku_mappings')->where('id', $id)->where('erp_platform', 'JUSHUITAN')->find();
        if (!$row) {
            throw new BusinessException(ErrorCode::NOT_FOUND, 'ERP SKU 映射记录不存在');
        }
        $target = ((string) $request->post('sync_status', '0')) === '1' ? '1' : '0';
        Db::name('erp_sku_mappings')->where('id', $id)->update([
            'sync_status' => $target,
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);
        return ApiResponse::success(['id' => $id, 'sync_status' => $target], $target === '1' ? 'ERP SKU 映射已启用' : 'ERP SKU 映射已停用');
    }

    public function deleteSkuMapping(int $id): Response
    {
        $row = Db::name('erp_sku_mappings')->where('id', $id)->where('erp_platform', 'JUSHUITAN')->find();
        if (!$row) {
            throw new BusinessException(ErrorCode::NOT_FOUND, 'ERP SKU 映射记录不存在');
        }
        Db::name('erp_sku_mappings')->where('id', $id)->delete();
        return ApiResponse::success(['id' => $id, 'unbound' => true], 'ERP SKU 映射已安全解绑');
    }

    /** GET /api/v1/admin/erp/openapi/tasks 统一同步任务中心列表（与数据库 erp_sync_tasks 实时一致） */
    public function listTasks(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $q = Db::name('erp_sync_tasks');
        if ($env = strtolower(trim((string) $request->get('env', '')))) {
            $q->where('env', $env);
        }
        if ($status = strtoupper(trim((string) $request->get('task_status', '')))) {
            if ($status === 'MANUAL_VERIFY') {
                $q->whereIn('task_status', ['MANUAL_VERIFY', 'MANUAL_INTERVENE']);
            } else {
                $q->where('task_status', $status);
            }
        }
        if ($taskType = strtoupper(trim((string) $request->get('task_type', '')))) {
            $q->where('task_type', $taskType);
        }
        if ($bizNo = trim((string) $request->get('biz_no', ''))) {
            $q->where('biz_no', $bizNo);
        }
        $total = (int) (clone $q)->count();
        $list = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        return ApiResponse::paginated($list, $total, $page, $pageSize);
    }

    /** GET/POST 物流编码映射管理 */
    public function listLogisticsMappings(): Response
    {
        $rows = Db::name('erp_logistics_mappings')->where('erp_platform', 'JUSHUITAN')->order('id', 'asc')->select()->toArray();
        return ApiResponse::success($rows);
    }

    public function saveLogisticsMapping(Request $request): Response
    {
        $erpLcId = trim((string) $request->post('erp_lc_id', ''));
        $logisticsCode = trim((string) $request->post('logistics_code', ''));
        $logisticsCompany = trim((string) $request->post('logistics_company', ''));
        if ($erpLcId === '' || $logisticsCode === '' || $logisticsCompany === '') {
            throw new BusinessException(ErrorCode::BAD_REQUEST, 'erp_lc_id、logistics_code、logistics_company 均不能为空');
        }
        $now = date('Y-m-d H:i:s');
        $exists = Db::name('erp_logistics_mappings')->where('erp_platform', 'JUSHUITAN')->where('erp_lc_id', $erpLcId)->find();
        $data = [
            'erp_logistics_company' => trim((string) $request->post('erp_logistics_company', $logisticsCompany)),
            'logistics_code'        => strtoupper($logisticsCode),
            'logistics_company'     => $logisticsCompany,
            'status'                => 1,
            'updated_at'            => $now,
        ];
        if ($exists) {
            Db::name('erp_logistics_mappings')->where('id', $exists['id'])->update($data);
        } else {
            $data['erp_platform'] = 'JUSHUITAN';
            $data['erp_lc_id'] = $erpLcId;
            $data['created_at'] = $now;
            Db::name('erp_logistics_mappings')->insert($data);
        }
        return ApiResponse::success(null, '物流编码映射保存成功');
    }

    /** GET /api/v1/admin/erp/openapi/logs 四类同步日志查询（ORDER / INVENTORY / OUTBOUND / AFTERSALE / AUTH） */
    public function listSyncLogs(Request $request): Response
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

    /** GET /api/v1/admin/erp/openapi/webhook-inbox 物流回调收件箱日志 */
    public function listWebhookInbox(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $q = Db::name('erp_webhook_inbox');
        if ($status = strtoupper(trim((string) $request->get('process_status', '')))) {
            $q->where('process_status', $status);
        }
        if ($bizNo = trim((string) $request->get('biz_no', ''))) {
            $q->where('biz_no', $bizNo);
        }
        $total = (int) (clone $q)->count();
        $list = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        return ApiResponse::paginated($list, $total, $page, $pageSize);
    }

    /** GET /api/v1/admin/erp/openapi/inventory-snapshots 库存快照与差异日志 */
    public function listInventorySnapshots(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $q = Db::name('erp_inventory_snapshots');
        if ((int) $request->get('only_diff', 0) === 1) {
            $q->where('diff_qty', '<>', 0);
        }
        $total = (int) (clone $q)->count();
        $list = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        return ApiResponse::paginated($list, $total, $page, $pageSize);
    }

    /** POST /api/v1/admin/erp/openapi/tasks/:id/retry 手动重试同步任务（支持订单与售后补推） */
    public function retryTask(int $id): Response
    {
        $task = Db::name('erp_sync_tasks')->where('id', $id)->find();
        if (!$task) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '同步任务不存在');
        }
        $env = (string) $task['env'];
        $bizId = (int) $task['biz_id'];

        $result = match ((string) $task['task_type']) {
            'ORDER_PUSH'     => (new JushuitanOrderService())->uploadOrderBatch([$bizId], $env, true),
            'AFTERSALE_PUSH' => (new JushuitanAfterSaleService())->pushAfterSale($bizId, $env),
            default          => throw new BusinessException(ErrorCode::BAD_REQUEST, '暂不支持手动重试该任务类型: ' . $task['task_type']),
        };

        return ApiResponse::success($result, '手动重试已执行');
    }

    /** POST /api/v1/admin/erp/openapi/webhook-inbox/:id/replay 手动重放失败的物流回调消息 */
    public function replayWebhook(int $id): Response
    {
        $res = (new JushuitanMessagePushHandler())->processInboxMessage($id);
        return ApiResponse::success($res, '物流回调消息已重放处理');
    }

    /** POST /api/v1/admin/erp/openapi/inventory/sync 手动触发分仓全量库存对账 */
    public function triggerInventoryReconcile(Request $request): Response
    {
        $warehouseId = (int) $request->post('warehouse_id', 1);
        $env = $request->post('env', null);
        $res = (new JushuitanInventoryService())->reconcileFullByWarehouse($warehouseId, is_string($env) ? $env : null);
        return ApiResponse::success($res, '分仓全量库存对账已完成');
    }

    /** POST /api/v1/admin/erp/openapi/outbound/reconcile 手动触发出库单拉取对账补偿 */
    public function triggerOutboundReconcile(Request $request): Response
    {
        $begin = trim((string) $request->post('modified_begin', date('Y-m-d H:i:s', time() - 7200)));
        $end = trim((string) $request->post('modified_end', date('Y-m-d H:i:s')));
        $env = $request->post('env', null);
        $res = (new JushuitanOutboundService())->reconcileOutboundByTimeWindow($begin, $end, is_string($env) ? $env : null);
        return ApiResponse::success($res, '销售出库单对账补偿已完成');
    }

    /** GET /api/v1/admin/erp/openapi/alerts & POST .../resolve 异常告警管理 */
    public function listAlerts(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $q = Db::name('erp_alert_records');
        if ($status = strtoupper(trim((string) $request->get('status', '')))) {
            $q->where('status', $status);
        }
        if ($env = strtolower(trim((string) $request->get('env', '')))) {
            $q->whereIn('env', [$env, '']);
        }
        $total = (int) (clone $q)->count();
        $list = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        return ApiResponse::paginated($list, $total, $page, $pageSize);
    }

    /** GET /api/v1/admin/erp/openapi/tasks/:id 任务详情与关联调用重试日志追溯 */
    public function taskDetail(int $id): Response
    {
        $task = Db::name('erp_sync_tasks')->where('id', $id)->find();
        if (!$task) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '同步任务不存在');
        }
        $logs = Db::name('erp_sync_logs')
            ->where(static function ($q) use ($id, $task): void {
                $q->where('task_id', $id);
                if (!empty($task['biz_no'])) {
                    $q->whereOr('biz_no', (string) $task['biz_no']);
                }
            })
            ->order('id', 'desc')
            ->limit(30)
            ->select()
            ->toArray();

        return ApiResponse::success([
            'task'       => $task,
            'retry_logs' => $logs,
        ]);
    }

    public function resolveAlert(int $id): Response
    {
        Db::name('erp_alert_records')->where('id', $id)->update([
            'status'      => 'RESOLVED',
            'resolved_by' => Context::actorId(),
            'resolved_at' => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);
        return ApiResponse::success(null, '异常告警已标记解决');
    }
}
