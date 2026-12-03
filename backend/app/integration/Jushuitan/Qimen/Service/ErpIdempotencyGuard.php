<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Qimen\Service;

use think\facade\Cache;
use think\facade\Db;
use Throwable;

/**
 * ERP 出站推单与入站回调双重幂等防重守卫
 * 第一层：Redis 分布式短期互斥锁（防止并发重复进入）
 * 第二层：MySQL erp_idempotency_events 唯一索引持久化（防止历史重放或重复回调）
 */
final class ErpIdempotencyGuard
{
    /**
     * 尝试获取幂等执行权
     *
     * @return bool true=获得首次执行权；false=已成功处理或正在并发处理中（调用方应直接幂等返回）
     */
    public function acquire(string $idempotencyKey, string $eventType, string $bizNo, string $rawPayload = ''): bool
    {
        $lockKey = 'erp:idem:lock:' . sha1($idempotencyKey);
        $redis = Cache::store('redis')->handler();
        if ($redis && method_exists($redis, 'set')) {
            $locked = $redis->set($lockKey, '1', ['nx', 'ex' => 60]);
            if (!$locked) {
                return false;
            }
        }

        $existing = Db::name('erp_idempotency_events')->where('idempotency_key', $idempotencyKey)->find();
        if ($existing) {
            if ((string) $existing['process_status'] === 'SUCCESS') {
                $this->releaseLock($idempotencyKey);
                return false;
            }
            // 上次失败允许重试：重置为 PROCESSING
            Db::name('erp_idempotency_events')->where('id', $existing['id'])->update([
                'process_status' => 'PROCESSING',
                'updated_at'     => date('Y-m-d H:i:s'),
            ]);
            return true;
        }

        try {
            Db::name('erp_idempotency_events')->insert([
                'idempotency_key' => $idempotencyKey,
                'event_type'      => strtoupper($eventType),
                'biz_no'          => $bizNo,
                'payload_hash'    => hash('sha256', $rawPayload),
                'process_status'  => 'PROCESSING',
                'created_at'      => date('Y-m-d H:i:s'),
                'updated_at'      => date('Y-m-d H:i:s'),
            ]);
            return true;
        } catch (Throwable) {
            $this->releaseLock($idempotencyKey);
            return false;
        }
    }

    public function markSuccess(string $idempotencyKey): void
    {
        Db::name('erp_idempotency_events')->where('idempotency_key', $idempotencyKey)->update([
            'process_status' => 'SUCCESS',
            'error_msg'      => '',
            'processed_at'   => date('Y-m-d H:i:s'),
            'updated_at'     => date('Y-m-d H:i:s'),
        ]);
        $this->releaseLock($idempotencyKey);
    }

    public function markFailed(string $idempotencyKey, string $errorMsg): void
    {
        Db::name('erp_idempotency_events')->where('idempotency_key', $idempotencyKey)->update([
            'process_status' => 'FAILED',
            'error_msg'      => mb_substr($errorMsg, 0, 500),
            'updated_at'     => date('Y-m-d H:i:s'),
        ]);
        $this->releaseLock($idempotencyKey);
    }

    private function releaseLock(string $idempotencyKey): void
    {
        Cache::store('redis')->delete('erp:idem:lock:' . sha1($idempotencyKey));
    }
}
