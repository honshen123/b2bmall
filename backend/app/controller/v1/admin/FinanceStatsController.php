<?php

declare(strict_types=1);

namespace app\controller\v1\admin;

use app\common\ApiResponse;
use app\common\Context;
use app\service\finance\FinanceStatsService;
use app\service\system\SystemConfigService;
use think\facade\Db;
use think\Request;
use think\Response;

class FinanceStatsController
{
    public function overview(): Response
    {
        return ApiResponse::success((new FinanceStatsService())->overview());
    }

    public function report(Request $request): Response
    {
        $granularity = (string) $request->get('granularity', 'daily');
        return ApiResponse::success((new FinanceStatsService())->financialReport(
            $granularity,
            $request->get('start_date'),
            $request->get('end_date')
        ));
    }

    public function paymentLogs(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $q = Db::name('payment_orders');
        if (!empty($request->get('pay_mode'))) {
            $q->where('pay_mode', (string) $request->get('pay_mode'));
        }
        if (!empty($request->get('store_id'))) {
            $q->where('store_id', (int) $request->get('store_id'));
        }
        $total = (int) (clone $q)->count();
        $list = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        return ApiResponse::paginated($list, $total, $page, $pageSize);
    }

    public function refundLogs(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $q = Db::name('refund_orders');
        $total = (int) (clone $q)->count();
        $list = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        return ApiResponse::paginated($list, $total, $page, $pageSize);
    }

    public function listConfigs(): Response
    {
        $rows = Db::name('system_configs')->order('config_group', 'asc')->order('id', 'asc')->select()->toArray();
        foreach ($rows as &$r) {
            if ((int) $r['is_encrypted'] === 1) {
                $r['config_value'] = '***ENCRYPTED***';
            }
        }
        unset($r);
        return ApiResponse::success($rows);
    }

    public function updateConfig(Request $request): Response
    {
        $key = trim((string) $request->post('config_key', ''));
        $value = (string) $request->post('config_value', '');
        $encrypt = (bool) $request->post('is_encrypted', false);
        (new SystemConfigService())->set($key, $value, $encrypt, Context::actorId());
        return ApiResponse::success(null, '系统配置更新成功');
    }

    public function operationLogs(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $q = Db::name('operation_logs');
        $total = (int) (clone $q)->count();
        $list = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        return ApiResponse::paginated($list, $total, $page, $pageSize);
    }
}
