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
 * 聚水潭新版 OpenAPI 订单上传服务 (/open/jushuitan/orders/upload) — V14.6 三态防重与安全锁版
 * 严格实现：
 * 1. 微信支付验签成功后异步入队推单，单批最多 50 单，biz 最外层为 JSON 数组；
 * 2. 双重校验 top-level code === 0 与 data.datas[].issuccess === true && o_id > 0；
 * 3. 超时查单严格返回三态结果：FOUND / NOT_FOUND_CONFIRMED / UNKNOWN；
 *    仅在 NOT_FOUND_CONFIRMED（接口明确返回成功且列表中不含该单）才允许按原稳定 so_id 重推，
 *    UNKNOWN（超时/异常/无权限/结构异常）严禁自动重推，立即转 MANUAL_VERIFY 并告警；
 * 4. 使用 RedisDistributedLock（随机 Token + Lua 原子释放/续租 + fail-closed），杜绝锁误删与并发重复推单。
 */
final class JushuitanOrderService
{
    public const PATH_ORDERS_UPLOAD       = '/open/jushuitan/orders/upload';
    public const PATH_ORDERS_SINGLE_QUERY = '/open/orders/single/query';
    public const MAX_BATCH_SIZE           = 50;

    public const VERIFY_FOUND               = 'FOUND';
    public const VERIFY_NOT_FOUND_CONFIRMED = 'NOT_FOUND_CONFIRMED';
    public const VERIFY_UNKNOWN             = 'UNKNOWN';

    /** 指数退避重试延时（秒）：1m -> 5m -> 15m -> 30m -> 60m */
    private const RETRY_DELAYS = [60, 300, 900, 1800, 3600];

    private RedisDistributedLock $lock;

    public function __construct(
        private readonly JushuitanOpenApiClient $client = new JushuitanOpenApiClient(),
        private readonly JushuitanOrderMapper $mapper = new JushuitanOrderMapper(),
        private readonly JushuitanIntegrationRepository $integrationRepo = new JushuitanIntegrationRepository(),
        private readonly JushuitanSyncTaskRepository $taskRepo = new JushuitanSyncTaskRepository(),
        ?RedisDistributedLock $lock = null
    ) {
        $this->lock = $lock ?? new RedisDistributedLock();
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

        if ((string) ($task['task_status'] ?? '') === 'SUCCESS') {
            return ['queued' => false, 'reason' => 'TASK_ALREADY_SUCCESS', 'o_id' => (string) ($task['external_id'] ?? '')];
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
            $summary['results'] = array_merge($summary['results'], $chunkRes['results']);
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

    private function processSingleChunk(
        array $orderIds,
        array $integration,
        string $env,
        int $shopId,
        bool $manualTrigger
    ): array {
        $bizList = [];
        $activeMeta = []; // so_id => ['order_id'=>int, 'task_id'=>int, 'lock_key'=>string, 'lock_token'=>string]
        $res = ['success' => 0, 'failed' => 0, 'results' => []];

        foreach ($orderIds as $orderId) {
            $order = Db::name('orders')->where('id', $orderId)->find();
            if (!$order || !in_array((string) ($order['pay_status'] ?? ''), ['PAID', '1'], true)) {
                $res['results'][$orderId] = ['status' => 'SKIPPED_NOT_PAID'];
                continue;
            }
            $soId = (string) $order['order_no'];

            if (!empty($order['erp_order_id'])) {
                $res['success']++;
                $res['results'][$orderId] = ['status' => 'ALREADY_UPLOADED', 'o_id' => (string) $order['erp_order_id']];
                continue;
            }

            $idemKey = sprintf('%s:ORDER_PUSH:%d', $env, $orderId);
            $task = $this->taskRepo->upsertTask((int) $integration['id'], $env, 'ORDER_PUSH', $orderId, $soId, $idemKey);
            $taskId = (int) $task['id'];

            // 随机 Token + Lua 安全分布式锁（Redis 故障时抛出异常绝不静默绕过）
            $lockKey = 'jst:openapi:' . $env . ':order_push_lock:' . $orderId;
            $lockToken = $this->lock->acquire($lockKey, 60);
            if ($lockToken === null) {
                $res['results'][$orderId] = ['status' => 'SKIPPED_CONCURRENT_LOCK'];
                continue;
            }

            // 重新查库确认任务最新状态，防止多 Worker 竞争
            $freshTask = Db::name('erp_sync_tasks')->where('id', $taskId)->find() ?: $task;
            $taskStatus = (string) ($freshTask['task_status'] ?? 'PENDING');
            if ($taskStatus === 'SUCCESS') {
                $this->safeReleaseLock($lockKey, $lockToken);
                $res['success']++;
                $res['results'][$orderId] = ['status' => 'ALREADY_SUCCESS', 'o_id' => (string) ($freshTask['external_id'] ?? '')];
                continue;
            }

            // 若上次为网络超时/待核实状态，执行严格三态查单（绝不在 UNKNOWN 时盲目重推）
            if (in_array($taskStatus, ['TIMEOUT_VERIFY', 'MANUAL_VERIFY'], true)) {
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

                // 仅当 NOT_FOUND_CONFIRMED 时记录查单证据并允许使用同一稳定 so_id 重新推送
                Db::name('erp_sync_tasks')->where('id', $taskId)->update([
                    'last_error_code' => 'NOT_FOUND_CONFIRMED',
                    'last_error_msg'  => json_encode($verify['evidence'] ?? [], JSON_UNESCAPED_UNICODE),
                    'updated_at'      => date('Y-m-d H:i:s'),
                ]);
            }

            try {
                $payload = $this->buildOrderPayload($shopId, $order);
                Db::name('erp_sync_tasks')->where('id', $taskId)->update([
                    'task_status' => 'RUNNING',
                    'updated_at'  => date('Y-m-d H:i:s'),
                ]);
                $bizList[] = $payload;
                $activeMeta[$soId] = [
                    'order_id'   => $orderId,
                    'task_id'    => $taskId,
                    'lock_key'   => $lockKey,
                    'lock_token' => $lockToken,
                ];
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

        $batchBizNo = count($activeMeta) === 1 ? (string) array_key_first($activeMeta) : ('BATCH_' . count($activeMeta));
        $firstTaskId = (int) (reset($activeMeta)['task_id'] ?? 0);

        try {
            $apiResp = $this->client->post(self::PATH_ORDERS_UPLOAD, $bizList, 'ORDER', $batchBizNo, $env, $firstTaskId);

            if (!$apiResp->isSuccess()) {
                foreach ($activeMeta as $soId => $m) {
                    $this->markOrderUploadFailure($m['order_id'], $soId, $m['task_id'], $env, (string) $apiResp->bizCode, $apiResp->bizMessage, true);
                    $res['failed']++;
                    $res['results'][$m['order_id']] = ['status' => 'FAILED_BIZ_CODE', 'code' => $apiResp->bizCode, 'msg' => $apiResp->bizMessage];
                }
            } else {
                $parsed = $this->mapper->parseUploadResponseDatas($apiResp->data);
                foreach ($activeMeta as $soId => $m) {
                    $itemResult = $parsed[$soId] ?? null;
                    if ($itemResult !== null && $itemResult['issuccess']) {
                        $this->markOrderUploadSuccess($m['order_id'], $m['task_id'], $itemResult['o_id']);
                        $res['success']++;
                        $res['results'][$m['order_id']] = ['status' => 'SUCCESS', 'o_id' => $itemResult['o_id']];
                    } else {
                        $errMsg = $itemResult !== null ? ($itemResult['msg'] ?: 'issuccess=false') : '响应datas中缺少该so_id回执';
                        $retryable = !str_contains($errMsg, '商品') && !str_contains($errMsg, '店铺');
                        $this->markOrderUploadFailure($m['order_id'], $soId, $m['task_id'], $env, 'ITEM_UPLOAD_FAILED', $errMsg, $retryable);
                        $res['failed']++;
                        $res['results'][$m['order_id']] = ['status' => 'FAILED_ITEM', 'msg' => $errMsg];
                    }
                }
            }
        } catch (JushuitanApiException $e) {
            foreach ($activeMeta as $soId => $m) {
                if ($e->isTimeout) {
                    $this->markTimeoutVerify($m['order_id'], $m['task_id'], $env, $e->getMessage());
                    $res['failed']++;
                    $res['results'][$m['order_id']] = ['status' => 'TIMEOUT_VERIFY_SCHEDULED'];
                } else {
                    $this->markOrderUploadFailure($m['order_id'], $soId, $m['task_id'], $env, $e->bizCode ?: 'API_ERROR', $e->getMessage(), !$e->isTokenError);
                    $res['failed']++;
                    $res['results'][$m['order_id']] = ['status' => 'FAILED_EXCEPTION', 'msg' => $e->getMessage()];
                }
            }
        } finally {
            foreach ($activeMeta as $m) {
                $this->safeReleaseLock($m['lock_key'], $m['lock_token']);
            }
        }

        return $res;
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
                'external_id'     => $oId,
                'task_status'     => 'SUCCESS',
                'last_error_code' => '',
                'last_error_msg'  => '',
                'completed_at'    => $now,
                'updated_at'      => $now,
            ]);
            Db::name('orders')->where('id', $orderId)->update([
                'erp_order_id'    => $oId,
                'erp_push_status' => 'SUCCESS',
                'erp_pushed_at'   => $now,
                'updated_at'      => $now,
            ]);
            Db::name('erp_order_syncs')->where('order_id', $orderId)->update([
                'erp_order_id'    => $oId,
                'sync_status'     => 'SUCCESS',
                'updated_at'      => $now,
            ]);
        });
    }

    private function markManualVerify(int $orderId, string $soId, int $taskId, string $reason): void
    {
        $now = date('Y-m-d H:i:s');
        Db::name('erp_sync_tasks')->where('id', $taskId)->update([
            'task_status'     => 'MANUAL_VERIFY',
            'last_error_code' => 'VERIFY_UNKNOWN',
            'last_error_msg'  => mb_substr($reason, 0, 500),
            'updated_at'      => $now,
        ]);
        Db::name('orders')->where('id', $orderId)->update([
            'erp_push_status' => 'MANUAL_VERIFY',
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

    private function markTimeoutVerify(int $orderId, int $taskId, string $env, string $reason): void
    {
        $now = date('Y-m-d H:i:s');
        Db::name('erp_sync_tasks')->where('id', $taskId)->update([
            'task_status'     => 'TIMEOUT_VERIFY',
            'last_error_code' => 'TIMEOUT',
            'last_error_msg'  => mb_substr($reason, 0, 500),
            'next_retry_at'   => date('Y-m-d H:i:s', time() + 60),
            'updated_at'      => $now,
        ]);
        Db::name('orders')->where('id', $orderId)->update([
            'erp_push_status' => 'TIMEOUT_VERIFY',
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
        bool $retryable
    ): void {
        $now = date('Y-m-d H:i:s');
        $task = Db::name('erp_sync_tasks')->where('id', $taskId)->find();
        $retryCount = (int) ($task['retry_count'] ?? 0);
        $maxRetry = count(self::RETRY_DELAYS);

        if ($retryable && $retryCount < $maxRetry) {
            $delay = self::RETRY_DELAYS[$retryCount];
            Db::name('erp_sync_tasks')->where('id', $taskId)->update([
                'task_status'     => 'RETRY_WAIT',
                'retry_count'     => $retryCount + 1,
                'last_error_code' => mb_substr($errCode, 0, 64),
                'last_error_msg'  => mb_substr($errMsg, 0, 500),
                'next_retry_at'   => date('Y-m-d H:i:s', time() + $delay),
                'updated_at'      => $now,
            ]);
            Queue::later($delay, JushuitanOrderPushJob::class, ['order_ids' => [$orderId], 'env' => $env], 'jst_openapi_order_push');
            return;
        }

        Db::name('erp_sync_tasks')->where('id', $taskId)->update([
            'task_status'     => 'FAILED',
            'last_error_code' => mb_substr($errCode, 0, 64),
            'last_error_msg'  => mb_substr($errMsg, 0, 500),
            'updated_at'      => $now,
        ]);
        Db::name('orders')->where('id', $orderId)->update([
            'erp_push_status' => 'FAILED',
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
