<?php

declare(strict_types=1);

namespace app\controller\v1\admin;

use app\common\ApiResponse;
use app\validate\OrderPayValidate;
use think\facade\Db;
use think\Request;
use think\Response;

/**
 * 截单时间与分仓配送日历管理控制器（规则5配置化）
 */
class DispatchRuleController
{
    public function listRules(): Response
    {
        return ApiResponse::success(Db::name('dispatch_rules')->order('warehouse_id', 'asc')->select()->toArray());
    }

    public function saveRule(Request $request): Response
    {
        $data = (new OrderPayValidate())->checkOrFail($request->post(), 'dispatch_rule');
        $whId = (int) $data['warehouse_id'];
        $now = date('Y-m-d H:i:s');
        $payload = [
            'warehouse_id'            => $whId,
            'rule_name'               => (string) ($data['rule_name'] ?? "仓库#{$whId}截单规则"),
            'cutoff_time'             => (string) $data['cutoff_time'],
            'allow_order_after_cutoff'=> (int) ($data['allow_order_after_cutoff'] ?? 1),
            'dispatch_weekdays'       => (string) ($data['dispatch_weekdays'] ?? '1,2,3,4,5,6,7'),
            'lead_days_before_cutoff' => (int) ($data['lead_days_before_cutoff'] ?? 0),
            'lead_days_after_cutoff'  => (int) ($data['lead_days_after_cutoff'] ?? 1),
            'status'                  => (int) ($data['status'] ?? 1),
            'updated_at'              => $now,
        ];

        $existing = Db::name('dispatch_rules')->where('warehouse_id', $whId)->find();
        if ($existing) {
            Db::name('dispatch_rules')->where('id', (int) $existing['id'])->update($payload);
        } else {
            $payload['created_at'] = $now;
            Db::name('dispatch_rules')->insert($payload);
        }
        return ApiResponse::success(null, '截单规则保存成功');
    }

    public function listCalendar(Request $request): Response
    {
        $q = Db::name('dispatch_calendar');
        if ($request->get('warehouse_id') !== null && $request->get('warehouse_id') !== '') {
            $q->where('warehouse_id', (int) $request->get('warehouse_id'));
        }
        return ApiResponse::success($q->order('calendar_date', 'asc')->select()->toArray());
    }

    public function saveCalendar(Request $request): Response
    {
        $data = (new OrderPayValidate())->checkOrFail($request->post(), 'calendar_save');
        $whId = (int) $data['warehouse_id'];
        $date = (string) $data['calendar_date'];
        $now = date('Y-m-d H:i:s');
        $payload = [
            'warehouse_id'         => $whId,
            'calendar_date'        => $date,
            'day_type'             => (string) $data['day_type'],
            'is_dispatch_day'      => (int) $data['is_dispatch_day'],
            'override_cutoff_time' => !empty($data['override_cutoff_time']) ? (string) $data['override_cutoff_time'] : null,
            'remark'               => (string) ($data['remark'] ?? ''),
            'updated_at'           => $now,
        ];

        $existing = Db::name('dispatch_calendar')->where('warehouse_id', $whId)->where('calendar_date', $date)->find();
        if ($existing) {
            Db::name('dispatch_calendar')->where('id', (int) $existing['id'])->update($payload);
        } else {
            $payload['created_at'] = $now;
            Db::name('dispatch_calendar')->insert($payload);
        }
        return ApiResponse::success(null, '配送日历保存成功');
    }
}
