<?php

declare(strict_types=1);

namespace tests\Unit;

use app\service\order\DispatchBatchService;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class Phase8OrderCutoffTest extends TestCase
{
    public function testBeforeCutoffAssignsSameDayBatch(): void
    {
        $svc = new DispatchBatchService();
        $res = $svc->computeBatchFromRule(
            new DateTimeImmutable('2026-11-26 15:59:59'),
            '16:00:00',
            [1, 2, 3, 4, 5, 6, 7],
            0,
            1,
            static fn (string $d): ?array => null
        );

        $this->assertSame(0, $res['is_after_cutoff']);
        $this->assertSame('2026-11-26', $res['dispatch_batch_date']);
    }

    public function testAfterCutoffSkipsHolidayToNextValidDispatchDay(): void
    {
        $svc = new DispatchBatchService();
        $res = $svc->computeBatchFromRule(
            new DateTimeImmutable('2026-12-31 16:05:00'),
            '16:00:00',
            [1, 2, 3, 4, 5, 6, 7],
            0,
            1,
            static fn (string $d): ?array => $d === '2027-01-01' ? ['is_dispatch_day' => 0] : null
        );

        $this->assertSame(1, $res['is_after_cutoff']);
        $this->assertSame('2027-01-02', $res['dispatch_batch_date']);
    }
}
