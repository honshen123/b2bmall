<?php

declare(strict_types=1);

namespace app\job;

use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * Redis 异步队列任务基类（支持指数退避重试与最大重试告警）
 */
abstract class BaseQueueJob
{
    protected int $maxAttempts = 5;

    abstract protected function execute(array $data): void;

    public function fire(Job $job, array $data): void
    {
        try {
            $this->execute($data);
            $job->delete();
        } catch (Throwable $e) {
            $attempts = $job->attempts();
            Log::error('QueueJobFailed', [
                'job'      => static::class,
                'attempts' => $attempts,
                'data'     => $data,
                'error'    => $e->getMessage(),
            ]);

            if ($attempts >= $this->maxAttempts) {
                $this->onExhausted($data, $e);
                $job->delete();
                return;
            }

            // 指数退避: 60s, 120s, 300s, 600s
            $delay = min(1800, (int) (60 * (2 ** max(0, $attempts - 1))));
            $job->release($delay);
        }
    }

    protected function onExhausted(array $data, Throwable $e): void
    {
        Log::error('QueueJobExhausted', [
            'job'   => static::class,
            'data'  => $data,
            'error' => $e->getMessage(),
        ]);
    }
}
