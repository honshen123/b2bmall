<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Service;

use app\common\service\RedisDistributedLock;
use app\integration\Jushuitan\Client\JushuitanOpenApiClient;
use app\integration\Jushuitan\Exception\JushuitanApiException;
use app\integration\Jushuitan\Mapper\JushuitanOrderMapper;
use app\integration\Jushuitan\Queue\JushuitanOrderPushJob;
use app\integration\Jushuitan\Repository\JushuitanIntegrationRepository;
use app\integration\Jushuitan\Repository\JushuitanSyncTaskRepository;
use think\facade\Db;
use think\facade\Queue;
use Throwable;

/**
 * 聚水潭新版 OpenAPI 订单上传服务 (/open/jushuitan/orders/upload) — V14.7 原子租约状态机与防重推版
 *
 * V14.7 核心保障：
 * 1. 明确状态机：PENDING / RUNNING / SUCCESS / FAILED / TIMEOUT_VERIFY / MANUAL_VERIFY（兼容 RETRY_WAIT）；
 * 2. 任务进入 RUNNING 必须走数据库原子条件更新（claimTaskForRunning），绝不先读后盲目更新；
 * 3. RUNNING 并发恢复规则：
 *    - 未超过租约期限：禁止其他 Worker 再次上传；
 *    - 超过租约期限：绝不直接重推，先原子转入 TIMEOUT_VERIFY，调用 /open/orders/single/query 核实：
 *      FOUND -> 回写 o_id 标记 SUCCESS；
 *      NOT_FOUND_CONFIRMED -> 允许使用原始固定商城订单号 so_id 原子抢占 RUNNING 重推；
 *      UNKNOWN -> 进入 MANUAL_VERIFY，禁止自动重推并告警；
 * 4. Redis 分布式锁（随机 Token + NX/EX + Lua 原子续租/释放 + fail-closed）与上传前后定期续租；
 *    锁或数据库租约失效时，当前 Worker 立即中止不安全写操作；
 * 5. 数据库双唯一约束（uk_idempotency_key + uk_env_type_biz）兜底，且绝不为防重而生成新 so_id。
 */
final class JushuitanOrderService
{
    public const PATH_ORDERS_UPLOAD       = '/open/jushuitan/orders/upload';
    public const PATH_ORDERS_SINGLE_QUERY = '/open/orders/single/query';
    public const MAX_BATCH_SIZE           = 50;

    public const STATUS_PENDING        = JushuitanSyncTaskRepository::STATUS_PENDING;
    public const STATUS_RUNNING        = JushuitanSyncTaskRepository::STATUS_RUNNING;
    public const STATUS_SUCCESS        = JushuitanSyncTaskRepository::STATUS_SUCCESS;
    public const STATUS_FAILED         = JushuitanSyncTaskRepository::STATUS_FAILED;
    public const STATUS_RETRY_WAIT     = JushuitanSyncTaskRepository::STATUS_RETRY_WAIT;
    public const STATUS_TIMEOUT_VERIFY = JushuitanSyncTaskRepository::STATUS_TIMEOUT_VERIFY;
    public const STATUS_MANUAL_VERIFY  = JushuitanSyncTaskRepository::STATUS_MANUAL_VERIFY;

    public const VERIFY_FOUND               = 'FOUND';
    public const VERIFY_NOT_FOUND_CONFIRMED = 'NOT_FOUND_CONFIRMED';
    public const VERIFY_UNKNOWN             = 'UNKNOWN';

    public const DEFAULT_LOCK_TTL_SECONDS = 60;
    public const RENEW_INTERVAL_SECONDS   = 20;

    /** 指数退避重试延时（秒）：1m -> 5m -> 15m -> 30m -> 60m */
    private const RETRY_DELAYS = [60, 300, 900, 1800, 3600];

    private RedisDistributedLock $lock;
    private int $lockTtlSeconds;
    private string $workerId;

    public function __construct(
        private readonly JushuitanOpenApiClient $client = new JushuitanOpenApiClient(),
        private readonly JushuitanOrderMapper $mapper = new JushuitanOrderMapper(),
        private readonly JushuitanIntegrationRepository $integrationRepo = new JushuitanIntegrationRepository(),
        private readonly JushuitanSyncTaskRepository $taskRepo = new JushuitanSyncTaskRepository(),
        ?RedisDistributedLock $lock = null,
        int $lockTtlSeconds = self::DEFAULT_LOCK_TTL_SECONDS,
        ?string $workerId = null
    ) {
        $this->lock = $lock ?? new RedisDistributedLock();
        $this->lockTtlSeconds = max(5, $lockTtlSeconds);
        $this->workerId = $workerId ?: sprintf('%s:%d', (string) gethostname(), (int) getmypid());
    }

    /**
     * 微信支付服务端验签回调成功并提交事务后调用：幂等落任务并投递异步推单队列
     */
    public function enqueuePaidOrder(int $orderId, ?string $env = null): array
    {
        $order = Db::name('orders')->where('id', $orderId)->find();
        if (!$order || !in_array((string) ($order['pay_status'] ?? ''), ['PAID', '1'], true)) {
            return ['queued' => false, 'reason' => 'ORDER_NOT_PAID'];
        }
        if (!empty($order['erp_order_id'])) {
            return ['queued' => false, 'reason' => 'ALREADY_UPLOADED', 'o_id' => $order['erp_order_id']];
        }

        $integration = $this->integrationRepo->getIntegration($env);
        $envNorm = (string) $integration['env'];
        $idemKey = sprintf('%s:ORDER_PUSH:%d', $envNorm, $orderId);

        $task = $this->taskRepo->upsertTask(
            (int) $integration['id'],
            $envNorm,
            'ORDER_PUSH',
            $orderId,
            (string) $order['order_no'],
            $idemKey,
            ['order_id' => $orderId, 'order_no' => $order['order_no']]
        );

        if ((string) ($task['task_status'] ?? '') === self::STATUS_SUCCESS) {
            return ['queued' => false, 'reason' => 'TASK_ALREADY_SUCCESS', 'o_id' => (string) ($task['external_id'] ?? '')];
        }
        if ($this->taskRepo->isTaskLeaseActive($task)) {
            return ['queued' => false, 'reason' => 'TASK_RUNNING_LEASE_ACTIVE', 'task_id' => (int) $task['id']];
        }

        Queue::push(JushuitanOrderPushJob::class, [
            'order_ids' => [$orderId],
            'env'       => $envNorm,
        ], 'jst_openapi_order_push');

        return [
            'queued'   => true,
            'task_id'  => (int) $task['id'],
            'order_id' => $orderId,
            'order_no' => (string) $order['order_no'],
        ];
    }

    /**
     * 批量上传订单（自动按官方上限 50 单切片，每批 biz 最外层为 JSON 数组）
     *
     * @param int[] $orderIds
     */
    public function uploadOrderBatch(array $orderIds, ?string $env = null, bool $manualTrigger = false): array
    {
        $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds), static fn (int $id): bool => $id > 0)));
        if (empty($orderIds)) {
            return ['total' => 0, 'success' => 0, 'failed' => 0, 'results' => []];
        }

        $integration = $this->integrationRepo->getIntegration($env);
        $envNorm = (string) $integration['env'];
        $shopId = (int) ($integration['shop_id'] ?? 0);

        $summary = ['total' => count($orderIds), 'success' => 0, 'failed' => 0, 'results' => []];

        foreach (array_chunk($orderIds, self::MAX_BATCH_SIZE) as $chunk) {
            $chunkRes = $this->processSingleChunk($chunk, $integration, $envNorm, $shopId, $manualTrigger);
            $summary['success'] += $chunkRes['success'];
            $summary['failed'] += $chunkRes['failed'];
            foreach ($chunkRes['results'] as $oid => $itemRes) {
                $summary['results'][$oid] = $itemRes;
            }
        }

        return $summary;
    }

    /**
     * 三态超时防重核实：严格区分 FOUND / NOT_FOUND_CONFIRMED / UNKNOWN
     *
     * @return array{state:string, o_id:?string, evidence?:array, error?:string}
     */
    public function verifyOrderExistsInErp(string $soId, int $shopId, string $env): array
    {
        try {
            $resp = $this->client->post(
                self::PATH_ORDERS_SINGLE_QUERY,
                [
                    'shop_id' => $shopId,
                    'so_ids'  => [$soId],
                ],
                'ORDER',
                $soId,
                $env
            );

            if (!$resp->isSuccess()) {
                return [
                    'state' => self::VERIFY_UNKNOWN,
                    'o_id'  => null,
                    'error' => sprintf('查单接口返回失败(code=%s, msg=%s)', (string) $resp->bizCode, (string) $resp->bizMessage),
                ];
            }

            if (!is_array($resp->data)) {
                return [
                    'state' => self::VERIFY_UNKNOWN,
                    'o_id'  => null,
                    'error' => '查单响应 data 非合法数组结构，无法确认订单是否存在',
                ];
            }

            $hasOrdersKey = array_key_exists('orders', $resp->data) && is_array($resp->data['orders']);
            $hasDatasKey = array_key_exists('datas', $resp->data) && is_array($resp->data['datas']);
            if (!$hasOrdersKey && !$hasDatasKey) {
                return [
                    'state' => self::VERIFY_UNKNOWN,
                    'o_id'  => null,
                    'error' => '查单响应缺少 orders/datas 数组结构，禁止判定不存在',
                ];
            }

            $orders = $hasOrdersKey ? $resp->data['orders'] : $resp->data['datas'];
            foreach ($orders as $row) {
                if (is_array($row) && (string) ($row['so_id'] ?? '') === $soId && !empty($row['o_id'])) {
                    return [
                        'state'    => self::VERIFY_FOUND,
                        'o_id'     => (string) $row['o_id'],
                        'evidence' => ['so_id' => $soId, 'o_id' => (string) $row['o_id']],
                    ];
                }
            }

            return [
                'state'    => self::VERIFY_NOT_FOUND_CONFIRMED,
                'o_id'     => null,
                'evidence' => ['so_id' => $soId, 'returned_count' => count($orders), 'checked_at' => date('Y-m-d H:i:s')],
            ];
        } catch (Throwable $e) {
            return [
                'state' => self::VERIFY_UNKNOWN,
                'o_id'  => null,
                'error' => '查单请求异常: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * 定期续租 Redis 分布式锁与数据库 RUNNING 租约（任一失效即返回 false，中止后续不安全操作）
     */
    public function renewLockAndLease(string $lockKey, string $lockToken, int $taskId): bool
    {
        $redisRenewed = $this->lock->renew($lockKey, $lockToken, $this->lockTtlSeconds);
        if (!$redisRenewed) {
            return false;
        }
        return $this->taskRepo->renewTaskLease($taskId, $lockToken, $this->lockTtlSeconds);
    }

    private function processSingleChunk(
        array $orderIds,
        array $integration,
        string $env,
        int $shopId,
        bool $manualTrigger
    ): array {
        $bizList = [];
        $activeMeta = []; // so_id => ['order_id'=>int, 'task_id'=>int, 'lock_key'=>string, 'lock_token'=>string, 'last_renew_at'=>int]
        $res = ['success' => 0, 'failed' => 0, 'results' => []];

        foreach ($orderIds as $orderId) {
            $order = Db::name('orders')->where('id', $orderId)->find();
            if (!$order || !in_array((string) ($order['pay_status'] ?? ''), ['PAID', '1'], true)) {
                $res['results'][$orderId] = ['status' => 'SKIPPED_NOT_PAID'];
                continue;
            }
            // 始终使用原始固定商城订单号作为 ERP 外部订单号 so_id，绝不生成新单号
            $soId = (string) $order['order_no'];

            if (!empty($order['erp_order_id'])) {
                $res['success']++;
                $res['results'][$orderId] = ['status' => 'ALREADY_UPLOADED', 'o_id' => (string) $order['erp_order_id']];
                continue;
            }

            $idemKey = sprintf('%s:ORDER_PUSH:%d', $env, $orderId);
            $task = $this->taskRepo->upsertTask((int) $integration['id'], $env, 'ORDER_PUSH', $orderId, $soId, $idemKey);
            $taskId = (int) $task['id'];

            // 1. 随机 Token + NX/EX 获取 Redis 分布式锁（Redis 不可用时 fail-closed 抛异常，绝不无锁执行）
            $lockKey = 'jst:openapi:' . $env . ':order_push_lock:' . $orderId;
            $lockToken = $this->lock->acquire($lockKey, $this->lockTtlSeconds);
            if ($lockToken === null) {
                $res['results'][$orderId] = ['status' => 'SKIPPED_CONCURRENT_LOCK'];
                continue;
            }

            $freshTask = Db::name('erp_sync_tasks')->where('id', $taskId)->find() ?: $task;
            $taskStatus = (string) ($freshTask['task_status'] ?? self::STATUS_PENDING);

            if ($taskStatus === self::STATUS_SUCCESS) {
                $this->safeReleaseLock($lockKey, $lockToken);
                $res['success']++;
                $res['results'][$orderId] = ['status' => 'ALREADY_SUCCESS', 'o_id' => (string) ($freshTask['external_id'] ?? '')];
                continue;
            }

            // 2. MANUAL_VERIFY 在非人工触发下严禁自动重推
            if ($taskStatus === self::STATUS_MANUAL_VERIFY && !$manualTrigger) {
                $this->safeReleaseLock($lockKey, $lockToken);
                $res['failed']++;
                $res['results'][$orderId] = ['status' => 'MANUAL_VERIFY_BLOCKED'];
                continue;
            }

            // 3. RUNNING 状态并发与租约过期恢复规则
            if ($taskStatus === self::STATUS_RUNNING) {
                if ($this->taskRepo->isTaskLeaseActive($freshTask)) {
                    $this->safeReleaseLock($lockKey, $lockToken);
                    $res['results'][$orderId] = ['status' => 'SKIPPED_RUNNING_LEASE_ACTIVE'];
                    continue;
                }

                // 租约已过期：绝不直接重新上传，必须先原子转入 TIMEOUT_VERIFY
                $transitioned = $this->taskRepo->transitionExpiredRunningToTimeoutVerify($taskId);
                if (!$transitioned) {
                    $this->safeReleaseLock($lockKey, $lockToken);
                    $res['results'][$orderId] = ['status' => 'SKIPPED_RUNNING_TRANSITION_RACE'];
                    continue;
                }
                $taskStatus = self::STATUS_TIMEOUT_VERIFY;
            }

            // 4. TIMEOUT_VERIFY（或人工触发的 MANUAL_VERIFY）：先查聚水潭单号接口，三态判定
            $allowedFromStatuses = [self::STATUS_PENDING, self::STATUS_RETRY_WAIT];
            if ($manualTrigger) {
                $allowedFromStatuses[] = self::STATUS_FAILED;
            }

            if (in_array($taskStatus, [self::STATUS_TIMEOUT_VERIFY, self::STATUS_MANUAL_VERIFY], true)) {
                $verify = $this->verifyOrderExistsInErp($soId, $shopId, $env);

                if ($verify['state'] === self::VERIFY_FOUND && !empty($verify['o_id'])) {
                    $this->markOrderUploadSuccess($orderId, $taskId, (string) $verify['o_id']);
                    $this->safeReleaseLock($lockKey, $lockToken);
                    $res['success']++;
                    $res['results'][$orderId] = ['status' => 'RECOVERED_FROM_TIMEOUT_VERIFY', 'o_id' => (string) $verify['o_id']];
                    continue;
                }

                if ($verify['state'] === self::VERIFY_UNKNOWN) {
                    $errMsg = (string) ($verify['error'] ?? '超时查单无法确认ERP是否已收单，禁止自动重推');
                    $this->markManualVerify($orderId, $soId, $taskId, $errMsg);
                    $this->safeReleaseLock($lockKey, $lockToken);
                    $res['failed']++;
                    $res['results'][$orderId] = ['status' => 'MANUAL_VERIFY_REQUIRED', 'error' => $errMsg];
                    continue;
                }

                // 仅当 NOT_FOUND_CONFIRMED 时记录查单证据，并允许使用原始固定 so_id 原子抢占 RUNNING 重推
                Db::name('erp_sync_tasks')->where('id', $taskId)->update([
                    'last_error_code' => self::VERIFY_NOT_FOUND_CONFIRMED,
                    'last_error_msg'  => json_encode($verify['evidence'] ?? [], JSON_UNESCAPED_UNICODE),
                    'updated_at'      => date('Y-m-d H:i:s'),
                ]);
                $allowedFromStatuses[] = $taskStatus;
            }

            // 5. 构建请求报文并执行数据库原子条件更新进入 RUNNING
            try {
                $payload = $this->buildOrderPayload($shopId, $order);

                $claimed = $this->taskRepo->claimTaskForRunning(
                    $taskId,
                    $this->workerId,
                    $lockToken,
                    $this->lockTtlSeconds,
                    $allowedFromStatuses
                );
                if (!$claimed) {
                    $this->safeReleaseLock($lockKey, $lockToken);
                    $res['results'][$orderId] = ['status' => 'SKIPPED_CONCURRENT_CLAIM'];
                    continue;
                }

                $bizList[] = $payload;
                $activeMeta[$soId] = [
                    'order_id'      => $orderId,
                    'task_id'       => $taskId,
                    'lock_key'      => $lockKey,
                    'lock_token'    => $lockToken,
                    'last_renew_at' => time(),
                ];

                // 批量组装期间定期续租已抢占任务的 Redis 锁与数据库租约
                $this->renewActiveLocksIfNeeded($activeMeta);
            } catch (Throwable $e) {
                $this->markOrderUploadFailure($orderId, $soId, $taskId, $env, 'PRECHECK_FAILED', $e->getMessage(), false);
                $this->safeReleaseLock($lockKey, $lockToken);
                $res['failed']++;
                $res['results'][$orderId] = ['status' => 'FAILED_PRECHECK', 'error' => $e->getMessage()];
            }
        }

        if (empty($bizList)) {
            return $res;
        }

        // 6. 上传前强制续租并校验锁/租约有效性，锁已失效的订单严禁发往 ERP
        $this->filterActiveBatchByHealthyLock($bizList, $activeMeta, $res);
        if (empty($bizList)) {
            return $res;
        }

        $batchBizNo = count($activeMeta) === 1 ? (string) array_key_first($activeMeta) : ('BATCH_' . count($activeMeta));
        $firstTaskId = (int) (reset($activeMeta)['task_id'] ?? 0);

        try {
            $apiResp = $this->client->post(self::PATH_ORDERS_UPLOAD, $bizList, 'ORDER', $batchBizNo, $env, $firstTaskId);

            if (!$apiResp->isSuccess()) {
                foreach ($activeMeta as $soId => $m) {
                    if (!$this->isLockAndLeaseStillValid($m)) {
                        $res['failed']++;
                        $res['results'][$m['order_id']] = ['status' => 'ABORTED_LOCK_LOST_AFTER_CALL'];
                        continue;
                    }
                    $this->markOrderUploadFailure(
                        $m['order_id'],
                        $soId,
                        $m['task_id'],
                        $env,
                        (string) $apiResp->bizCode,
                        $apiResp->bizMessage,
                        true,
                        $m['lock_token']
                    );
                    $res['failed']++;
                    $res['results'][$m['order_id']] = ['status' => 'FAILED_BIZ_CODE', 'code' => $apiResp->bizCode, 'msg' => $apiResp->bizMessage];
                }
            } else {
                $parsed = $this->mapper->parseUploadResponseDatas($apiResp->data);
                foreach ($activeMeta as $soId => $m) {
                    $itemResult = $parsed[$soId] ?? null;
                    if ($itemResult !== null && $itemResult['issuccess']) {
                        // ERP 已确认收单并返回 o_id：单调幂等回写 SUCCESS（避免因锁临界过期丢弃已成功回执）
                        $this->markOrderUploadSuccess($m['order_id'], $m['task_id'], $itemResult['o_id']);
                        $res['success']++;
                        $res['results'][$m['order_id']] = ['status' => 'SUCCESS', 'o_id' => $itemResult['o_id']];
                    } else {
                        if (!$this->isLockAndLeaseStillValid($m)) {
                            $res['failed']++;
                            $res['results'][$m['order_id']] = ['status' => 'ABORTED_LOCK_LOST_AFTER_CALL'];
                            continue;
                        }
                        $errMsg = $itemResult !== null ? ($itemResult['msg'] ?: 'issuccess=false') : '响应datas中缺少该so_id回执';
                        $retryable = !str_contains($errMsg, '商品') && !str_contains($errMsg, '店铺');
                        $this->markOrderUploadFailure(
                            $m['order_id'],
                            $soId,
                            $m['task_id'],
                            $env,
                            'ITEM_UPLOAD_FAILED',
                            $errMsg,
                            $retryable,
                            $m['lock_token']
                        );
                        $res['failed']++;
                        $res['results'][$m['order_id']] = ['status' => 'FAILED_ITEM', 'msg' => $errMsg];
                    }
                }
            }
        } catch (JushuitanApiException $e) {
            foreach ($activeMeta as $soId => $m) {
                if (!$this->isLockAndLeaseStillValid($m)) {
                    $res['failed']++;
                    $res['results'][$m['order_id']] = ['status' => 'ABORTED_LOCK_LOST_AFTER_CALL'];
                    continue;
                }
                if ($e->isTimeout) {
                    $this->markTimeoutVerify($m['order_id'], $m['task_id'], $env, $e->getMessage(), $m['lock_token']);
                    $res['failed']++;
                    $res['results'][$m['order_id']] = ['status' => 'TIMEOUT_VERIFY_SCHEDULED'];
                } else {
                    $this->markOrderUploadFailure(
                        $m['order_id'],
                        $soId,
                        $m['task_id'],
                        $env,
                        $e->bizCode ?: 'API_ERROR',
                        $e->getMessage(),
                        !$e->isTokenError,
                        $m['lock_token']
                    );
                    $res['failed']++;
                    $res['results'][$m['order_id']] = ['status' => 'FAILED_EXCEPTION', 'msg' => $e->getMessage()];
                }
            }
        } catch (Throwable $e) {
            // 未知网络/客户端异常无法确认 ERP 是否已收单：严禁直接标记 FAILED 或盲目重推，转入 TIMEOUT_VERIFY
            foreach ($activeMeta as $soId => $m) {
                if (!$this->isLockAndLeaseStillValid($m)) {
                    $res['failed']++;
                    $res['results'][$m['order_id']] = ['status' => 'ABORTED_LOCK_LOST_AFTER_CALL'];
                    continue;
                }
                $this->markTimeoutVerify($m['order_id'], $m['task_id'], $env, '未知上传异常: ' . $e->getMessage(), $m['lock_token']);
                $res['failed']++;
                $res['results'][$m['order_id']] = ['status' => 'TIMEOUT_VERIFY_SCHEDULED', 'msg' => $e->getMessage()];
            }
        } finally {
            foreach ($activeMeta as $m) {
                $this->safeReleaseLock($m['lock_key'], $m['lock_token']);
            }
        }

        return $res;
    }

    /**
     * 批量准备期间按 RENEW_INTERVAL_SECONDS 定期续租
     */
    private function renewActiveLocksIfNeeded(array &$activeMeta): void
    {
        $now = time();
        foreach ($activeMeta as $soId => &$m) {
            if (($now - (int) ($m['last_renew_at'] ?? 0)) >= self::RENEW_INTERVAL_SECONDS) {
                if ($this->renewLockAndLease($m['lock_key'], $m['lock_token'], $m['task_id'])) {
                    $m['last_renew_at'] = $now;
                }
            }
        }
        unset($m);
    }

    /**
     * 发起 ERP 上传 HTTP 请求前强校验并续租 Redis 锁和数据库租约；已失锁的订单立即剔除
     */
    private function filterActiveBatchByHealthyLock(array &$bizList, array &$activeMeta, array &$res): void
    {
        $healthyBiz = [];
        $healthyMeta = [];

        foreach ($bizList as $payload) {
            $soId = (string) ($payload['so_id'] ?? '');
            $m = $activeMeta[$soId] ?? null;
            if ($m === null) {
                continue;
            }
            $renewed = false;
            try {
                $renewed = $this->renewLockAndLease($m['lock_key'], $m['lock_token'], $m['task_id']);
            } catch (Throwable) {
                $renewed = false;
            }
            if (!$renewed) {
                $res['failed']++;
                $res['results'][$m['order_id']] = ['status' => 'ABORTED_LOCK_LOST'];
                $this->safeReleaseLock($m['lock_key'], $m['lock_token']);
                continue;
            }
            $m['last_renew_at'] = time();
            $healthyBiz[] = $payload;
            $healthyMeta[$soId] = $m;
        }

        $bizList = $healthyBiz;
        $activeMeta = $healthyMeta;
    }

    private function isLockAndLeaseStillValid(array $meta): bool
    {
        try {
            if (!$this->lock->isHeldBy($meta['lock_key'], $meta['lock_token'])) {
                return false;
            }
        } catch (Throwable) {
            return false;
        }
        return $this->taskRepo->isLeaseOwnedBy($meta['task_id'], $meta['lock_token']);
    }

    private function safeReleaseLock(string $lockKey, string $lockToken): void
    {
        try {
            $this->lock->release($lockKey, $lockToken);
        } catch (Throwable) {
            // 释放异常不覆盖业务主异常，依赖 TTL 过期自动回收
        }
    }

    private function buildOrderPayload(int $shopId, array $order): array
    {
        $orderId = (int) $order['id'];
        $items = Db::name('order_items')->where('order_id', $orderId)->select()->toArray();
        $skuIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['sku_id'], $items)));

        $mappingRows = Db::name('erp_sku_mappings')
            ->where('erp_platform', 'JUSHUITAN')
            ->where('sync_status', 1)
            ->whereIn('sku_id', $skuIds)
            ->select()
            ->toArray();

        $skuMap = [];
        foreach ($mappingRows as $row) {
            $skuMap[(int) $row['sku_id']] = $row;
        }

        $payment = Db::name('payment_orders')
            ->where('order_id', $orderId)
            ->where(static function ($q) {
                $q->where('status', 'SUCCESS')->whereOr('pay_status', 'PAID');
            })
            ->order('id', 'desc')
            ->find() ?: [];

        $store = Db::name('stores')->where('id', (int) $order['store_id'])->find() ?: [];

        return $this->mapper->mapSingleOrder($shopId, $order, $items, $skuMap, $payment, $store);
    }

    private function markOrderUploadSuccess(int $orderId, int $taskId, string $oId): void
    {
        $now = date('Y-m-d H:i:s');
        Db::transaction(function () use ($orderId, $taskId, $oId, $now) {
            Db::name('erp_sync_tasks')->where('id', $taskId)->update([
                'external_id'      => $oId,
                'task_status'      => self::STATUS_SUCCESS,
                'lease_owner'      => null,
                'lease_token'      => null,
                'lease_expires_at' => null,
                'last_error_code'  => '',
                'last_error_msg'   => '',
                'completed_at'     => $now,
                'version'          => Db::raw('version + 1'),
                'updated_at'       => $now,
            ]);
            Db::name('orders')->where('id', $orderId)->update([
                'erp_order_id'    => $oId,
                'erp_push_status' => self::STATUS_SUCCESS,
                'erp_pushed_at'   => $now,
                'updated_at'      => $now,
            ]);
            Db::name('erp_order_syncs')->where('order_id', $orderId)->update([
                'erp_order_id'    => $oId,
                'sync_status'     => self::STATUS_SUCCESS,
                'updated_at'      => $now,
            ]);
        });
    }

    private function markManualVerify(int $orderId, string $soId, int $taskId, string $reason): void
    {
        $now = date('Y-m-d H:i:s');
        Db::name('erp_sync_tasks')->where('id', $taskId)->update([
            'task_status'      => self::STATUS_MANUAL_VERIFY,
            'lease_owner'      => null,
            'lease_token'      => null,
            'lease_expires_at' => null,
            'last_error_code'  => 'VERIFY_UNKNOWN',
            'last_error_msg'   => mb_substr($reason, 0, 500),
            'version'          => Db::raw('version + 1'),
            'updated_at'       => $now,
        ]);
        Db::name('orders')->where('id', $orderId)->update([
            'erp_push_status' => self::STATUS_MANUAL_VERIFY,
            'updated_at'      => $now,
        ]);
        Db::name('erp_alert_records')->insert([
            'alert_type'  => 'ORDER_PUSH_MANUAL_VERIFY',
            'alert_level' => 'CRITICAL',
            'biz_no'      => mb_substr($soId, 0, 64),
            'title'       => '聚水潭推单超时查单无法确认，已阻断自动重推并转人工核实',
            'detail'      => json_encode(['order_id' => $orderId, 'task_id' => $taskId, 'reason' => $reason], JSON_UNESCAPED_UNICODE),
            'status'      => 'OPEN',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
    }

    private function markTimeoutVerify(int $orderId, int $taskId, string $env, string $reason, ?string $leaseToken = null): void
    {
        $now = date('Y-m-d H:i:s');
        $fields = [
            'task_status'      => self::STATUS_TIMEOUT_VERIFY,
            'lease_owner'      => null,
            'lease_token'      => null,
            'lease_expires_at' => null,
            'last_error_code'  => 'TIMEOUT',
            'last_error_msg'   => mb_substr($reason, 0, 500),
            'next_retry_at'    => date('Y-m-d H:i:s', time() + 60),
            'updated_at'       => $now,
        ];
        if ($leaseToken !== null) {
            if (!$this->taskRepo->updateTaskWithLeaseGuard($taskId, $leaseToken, $fields)) {
                return;
            }
        } else {
            $fields['version'] = Db::raw('version + 1');
            Db::name('erp_sync_tasks')->where('id', $taskId)->update($fields);
        }

        Db::name('orders')->where('id', $orderId)->update([
            'erp_push_status' => self::STATUS_TIMEOUT_VERIFY,
            'updated_at'      => $now,
        ]);
        Queue::later(60, JushuitanOrderPushJob::class, ['order_ids' => [$orderId], 'env' => $env], 'jst_openapi_order_push');
    }

    private function markOrderUploadFailure(
        int $orderId,
        string $soId,
        int $taskId,
        string $env,
        string $errCode,
        string $errMsg,
        bool $retryable,
        ?string $leaseToken = null
    ): void {
        $now = date('Y-m-d H:i:s');
        $task = Db::name('erp_sync_tasks')->where('id', $taskId)->find();
        $retryCount = (int) ($task['retry_count'] ?? 0);
        $maxRetry = count(self::RETRY_DELAYS);

        if ($retryable && $retryCount < $maxRetry) {
            $delay = self::RETRY_DELAYS[$retryCount];
            $fields = [
                'task_status'      => self::STATUS_RETRY_WAIT,
                'lease_owner'      => null,
                'lease_token'      => null,
                'lease_expires_at' => null,
                'retry_count'      => $retryCount + 1,
                'last_error_code'  => mb_substr($errCode, 0, 64),
                'last_error_msg'   => mb_substr($errMsg, 0, 500),
                'next_retry_at'    => date('Y-m-d H:i:s', time() + $delay),
                'updated_at'       => $now,
            ];
            if ($leaseToken !== null) {
                if (!$this->taskRepo->updateTaskWithLeaseGuard($taskId, $leaseToken, $fields)) {
                    return;
                }
            } else {
                $fields['version'] = Db::raw('version + 1');
                Db::name('erp_sync_tasks')->where('id', $taskId)->update($fields);
            }
            Queue::later($delay, JushuitanOrderPushJob::class, ['order_ids' => [$orderId], 'env' => $env], 'jst_openapi_order_push');
            return;
        }

        $fields = [
            'task_status'      => self::STATUS_FAILED,
            'lease_owner'      => null,
            'lease_token'      => null,
            'lease_expires_at' => null,
            'last_error_code'  => mb_substr($errCode, 0, 64),
            'last_error_msg'   => mb_substr($errMsg, 0, 500),
            'updated_at'       => $now,
        ];
        if ($leaseToken !== null) {
            if (!$this->taskRepo->updateTaskWithLeaseGuard($taskId, $leaseToken, $fields)) {
                return;
            }
        } else {
            $fields['version'] = Db::raw('version + 1');
            Db::name('erp_sync_tasks')->where('id', $taskId)->update($fields);
        }

        Db::name('orders')->where('id', $orderId)->update([
            'erp_push_status' => self::STATUS_FAILED,
            'updated_at'      => $now,
        ]);
        Db::name('erp_alert_records')->insert([
            'alert_type'  => 'ORDER_PUSH_FAILED',
            'alert_level' => 'CRITICAL',
            'biz_no'      => mb_substr($soId, 0, 64),
            'title'       => "聚水潭推单失败({$errCode})",
            'detail'      => json_encode(['order_id' => $orderId, 'task_id' => $taskId, 'error' => $errMsg], JSON_UNESCAPED_UNICODE),
            'status'      => 'OPEN',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
    }
}
