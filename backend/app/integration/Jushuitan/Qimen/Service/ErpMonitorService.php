<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Qimen\Service;

use app\integration\Jushuitan\Qimen\Config\QimenConfigProvider;
use think\facade\Db;
use think\facade\Log;

/**
 * 聚水潭 ERP 异常监控与告警中心服务
 * 监控维度：推单死信、未映射 SKU、回调验签失败、出库同步异常、近1小时接口错误率与平均耗时
 */
final class ErpMonitorService
{
    public function raiseAlert(
        string $level,
        string $alertType,
        string $bizNo,
        string $title,
        string $detail
    ): int {
        // 同业务单号+同告警类型存在未关闭告警时去重更新，避免告警风暴
        $existing = Db::name('erp_alert_records')
            ->where('alert_type', $alertType)
            ->where('biz_no', $bizNo)
            ->where('status', 'OPEN')
            ->find();

        $now = date('Y-m-d H:i:s');
        if ($existing) {
            Db::name('erp_alert_records')->where('id', $existing['id'])->update([
                'alert_level' => strtoupper($level),
                'title'       => mb_substr($title, 0, 128),
                'detail'      => $detail,
                'updated_at'  => $now,
            ]);
            return (int) $existing['id'];
        }

        $id = (int) Db::name('erp_alert_records')->insertGetId([
            'alert_level' => strtoupper($level),
            'alert_type'  => strtoupper($alertType),
            'biz_no'      => mb_substr($bizNo, 0, 64),
            'title'       => mb_substr($title, 0, 128),
            'detail'      => $detail,
            'status'      => 'OPEN',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);

        Log::channel('erp')->error('ErpAnomalyAlertRaised', [
            'alert_id'   => $id,
            'level'      => $level,
            'alert_type' => $alertType,
            'biz_no'     => $bizNo,
            'title'      => $title,
        ]);

        return $id;
    }

    public function resolveAlert(int $alertId, int $adminId): void
    {
        Db::name('erp_alert_records')->where('id', $alertId)->update([
            'status'      => 'RESOLVED',
            'resolved_by' => $adminId,
            'resolved_at' => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 生成后台 ERP 异常监控健康看板数据
     */
    public function getHealthSnapshot(): array
    {
        $since = date('Y-m-d H:i:s', time() - 3600);
        $totalCalls1h = (int) Db::name('erp_api_logs')->where('created_at', '>=', $since)->count();
        $failedCalls1h = (int) Db::name('erp_api_logs')->where('created_at', '>=', $since)->where('is_success', 0)->count();
        $avgCostMs = (int) round((float) Db::name('erp_api_logs')->where('created_at', '>=', $since)->avg('cost_ms'));
        $errorRate = $totalCalls1h > 0 ? round(($failedCalls1h / $totalCalls1h) * 100, 2) : 0.0;

        $pendingPush = (int) Db::name('erp_order_syncs')->whereIn('sync_status', ['PENDING', 'FAILED'])->count();
        $deadLetters = (int) Db::name('erp_order_syncs')->where('sync_status', 'MANUAL_INTERVENE')->count();
        $openAlerts = (int) Db::name('erp_alert_records')->where('status', 'OPEN')->count();
        $unmappedSkuCount = (int) Db::name('product_skus')
            ->alias('s')
            ->leftJoin('erp_sku_mappings m', 'm.sku_id = s.id AND m.erp_platform = "JUSHUITAN" AND m.sync_status = 1')
            ->where('s.status', 1)
            ->whereNull('m.id')
            ->count();

        $cfg = (new QimenConfigProvider())->getConfig();
        if ($totalCalls1h >= 10 && $errorRate >= (float) $cfg['alert_error_rate']) {
            $this->raiseAlert(
                'CRITICAL',
                'HIGH_ERROR_RATE',
                date('YmdH'),
                "聚水潭ERP近1小时接口错误率飙升至 {$errorRate}%",
                "近1小时总调用 {$totalCalls1h} 次，失败 {$failedCalls1h} 次，超过阈值 {$cfg['alert_error_rate']}%。"
            );
        }

        return [
            'readiness'            => (new QimenConfigProvider())->inspectReadiness(),
            'last_1h_total_calls'  => $totalCalls1h,
            'last_1h_failed_calls' => $failedCalls1h,
            'last_1h_error_rate'   => $errorRate,
            'last_1h_avg_cost_ms'  => $avgCostMs,
            'pending_push_orders'  => $pendingPush,
            'dead_letter_orders'   => $deadLetters,
            'unmapped_active_skus' => $unmappedSkuCount,
            'open_alerts'          => $openAlerts,
        ];
    }
}
