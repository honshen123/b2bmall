<?php

declare(strict_types=1);

namespace app\service\order;

use DateTimeImmutable;
use think\facade\Db;

/**
 * 每日截单与分仓配送日历批次计算引擎（规则5）
 * - 默认每日 16:00:00 截单，截单后继续允许下单采购
 * - 以支付成功时间 paid_at 判断归属当日配货批次还是下一有效配送批次
 */
final class DispatchBatchService
{
    /**
     * @return array{cutoff_time:string, is_after_cutoff:int, dispatch_batch_date:string}
     */
    public function resolveBatch(int $warehouseId, ?string $paidAt = null): array
    {
        $paidDt = new DateTimeImmutable($paidAt ?: date('Y-m-d H:i:s'));
        $rule = $this->loadRule($warehouseId);

        $defaultCutoff = (string) ($rule['cutoff_time'] ?? '16:00:00');
        $weekdays = array_map('intval', explode(',', (string) ($rule['dispatch_weekdays'] ?? '1,2,3,4,5,6,7')));
        $leadBefore = (int) ($rule['lead_days_before_cutoff'] ?? 0);
        $leadAfter = (int) ($rule['lead_days_after_cutoff'] ?? 1);

        $todayStr = $paidDt->format('Y-m-d');
        $todayCal = $this->loadCalendarDay($warehouseId, $todayStr);
        $effectiveCutoff = !empty($todayCal['override_cutoff_time'])
            ? (string) $todayCal['override_cutoff_time']
            : $defaultCutoff;

        return $this->computeBatchFromRule(
            $paidDt,
            $effectiveCutoff,
            $weekdays,
            $leadBefore,
            $leadAfter,
            fn (string $dateStr): ?array => $this->loadCalendarDay($warehouseId, $dateStr)
        );
    }

    /**
     * 纯函数计算入口（方便单元测试直接验证截单与节假日顺延）
     * @param callable(string): ?array $calendarLookup
     */
    public function computeBatchFromRule(
        DateTimeImmutable $paidDt,
        string $effectiveCutoff,
        array $dispatchWeekdays,
        int $leadBefore,
        int $leadAfter,
        callable $calendarLookup
    ): array {
        $paidTime = $paidDt->format('H:i:s');
        $isAfterCutoff = $paidTime > $effectiveCutoff ? 1 : 0;
        $baseOffsetDays = $isAfterCutoff === 1 ? $leadAfter : $leadBefore;

        $candidate = $paidDt->modify("+{$baseOffsetDays} days");

        // 最多向后查找 30 天，自动跳过节假日停发日与非配送星期
        for ($i = 0; $i < 30; $i++) {
            $dateStr = $candidate->format('Y-m-d');
            $dayOfWeek = (int) $candidate->format('N'); // 1(周一)..7(周日)
            $cal = $calendarLookup($dateStr);

            if ($cal !== null) {
                if ((int) $cal['is_dispatch_day'] === 1) {
                    return [
                        'cutoff_time'         => $effectiveCutoff,
                        'is_after_cutoff'     => $isAfterCutoff,
                        'dispatch_batch_date' => $dateStr,
                    ];
                }
            } elseif (in_array($dayOfWeek, $dispatchWeekdays, true)) {
                return [
                    'cutoff_time'         => $effectiveCutoff,
                    'is_after_cutoff'     => $isAfterCutoff,
                    'dispatch_batch_date' => $dateStr,
                ];
            }

            $candidate = $candidate->modify('+1 day');
        }

        return [
            'cutoff_time'         => $effectiveCutoff,
            'is_after_cutoff'     => $isAfterCutoff,
            'dispatch_batch_date' => $paidDt->modify('+1 day')->format('Y-m-d'),
        ];
    }

    private function loadRule(int $warehouseId): array
    {
        $rule = Db::name('dispatch_rules')
            ->where('warehouse_id', $warehouseId)
            ->where('status', 1)
            ->find();

        if (!$rule) {
            $rule = Db::name('dispatch_rules')
                ->where('warehouse_id', 0)
                ->where('status', 1)
                ->find();
        }

        return $rule ? (array) $rule : [];
    }

    private function loadCalendarDay(int $warehouseId, string $dateStr): ?array
    {
        $row = Db::name('dispatch_calendar')
            ->where('warehouse_id', $warehouseId)
            ->where('calendar_date', $dateStr)
            ->find();

        if (!$row && $warehouseId !== 0) {
            $row = Db::name('dispatch_calendar')
                ->where('warehouse_id', 0)
                ->where('calendar_date', $dateStr)
                ->find();
        }

        return $row ? (array) $row : null;
    }
}
