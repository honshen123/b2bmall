<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Service;

use app\integration\Jushuitan\Client\JushuitanOpenApiClient;
use app\integration\Jushuitan\Exception\JushuitanApiException;
use app\integration\Jushuitan\Mapper\JushuitanOrderMapper;
use app\integration\Jushuitan\Queue\JushuitanOrderPushJob;
use app\integration\Jushuitan\Repository\JushuitanIntegrationRepository;
use app\integration\Jushuitan\Repository\JushuitanSyncTaskRepository;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Queue;
use Throwable;

/**
 * 聚水潭新版 OpenAPI 订单上传服务 (/open/jushuitan/orders/upload)
 * 严格实现：
 * 1. 微信支付验签成功后异步入队推单；
 * 2. 单批最多 50 单，biz 最外层为 JSON 数组；
 * 3. 双重校验 top-level code === 0 与 data.datas[].issuccess === true && o_id > 0；
 * 4. 回写 ERP 返回 o_id 至 orders.erp_order_id 与 erp_sync_tasks.external_id；
 * 5. 网络超时后置为 TIMEOUT_VERIFY，下次执行先查单核实 ERP 是否已接收，严禁盲目重复创建。
 */
final class JushuitanOrderService
{
    public const PATH_ORDERS_UPLOAD = '/open/jushuitan/orders/upload';
    /** 超时核实查单接口（沙箱联调需核验商家已开通该查询权限） */
    public const PATH_ORDERS_SINGLE_QUERY = '/open/orders/single/query';
    public const MAX_BATCH_SIZE = 50;

    /** 指数退避重试延时（秒）：1m -> 5m -> 15m -> 30m -> 60m */
    private const RETRY_DELAYS = [60, 300, 900, 1800, 3600];

    public function __construct(
        private readonly JushuitanOpenApiClient $client = new JushuitanOpenApiClient(),
        private readonly JushuitanOrderMapper $mapper = new JushuitanOrderMapper(),
        private readonly JushuitanIntegrationRepository $integrationRepo = new JushuitanIntegrationRepository(),
        private readonly JushuitanSyncTaskRepository $taskRepo = new JushuitanSyncTaskRepository()
    ) {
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
     * 超时防重核实：当推单发生网络超时后，先向 ERP 查询 so_id 是否已被接收，避免盲目重复创建
     */
    public function verifyOrderExistsInErp(string $soId, int $shopId, string $env): ?string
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
            if (!$resp->isSuccess() || !is_array($resp->data)) {
                return null;
            }
            $orders = $resp->data['orders'] ?? $resp->data['datas'] ?? [];
            if (is_array($orders)) {
                foreach ($orders as $row) {
                    if (is_array($row) && (string) ($row['so_id'] ?? '') === $soId && !empty($row['o_id'])) {
                        return (string) $row['o_id'];
                    }
                }
            }
        } catch (Throwable) {
            // 查单本身异常时返回 null，由上层保守处理，绝不盲目覆盖状态
        }
        return null;
    }

    private function processSingleChunk(
        array $orderIds,
        array $integration,
        string $env,
        int $shopId,
        bool $manualTrigger
    ): array {
        $bizList = [];
        $activeMeta = []; // so_id => ['order_id'=>int, 'task_id'=>int, 'lock_key'=>string]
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

            // 分布式单单防并发锁
            $lockKey = 'jst:openapi:' . $env . ':order_push_lock:' . $orderId;
            $redis = Cache::store('redis')->handler();
            if ($redis && method_exists($redis, 'set') && !$redis->set($lockKey, '1', ['nx', 'ex' => 60])) {
                $res['results'][$orderId] = ['status' => 'SKIPPED_CONCURRENT_LOCK'];
                continue;
            }

            // 若上次为网络超时状态，先核实 ERP 是否已收单，禁止盲目重推
            if ((string) ($task['task_status'] ?? '') === 'TIMEOUT_VERIFY') {
                $existingOid = $this->verifyOrderExistsInErp($soId, $shopId, $env);
                if ($existingOid !== null && $existingOid !== '') {
                    $this->markOrderUploadSuccess($orderId, $taskId, $existingOid);
                    Cache::store('redis')->delete($lockKey);
                    $res['success']++;
                    $res['results'][$orderId] = ['status' => 'RECOVERED_FROM_TIMEOUT_VERIFY', 'o_id' => $existingOid];
                    continue;
                }
            }

            try {
                $payload = $this->buildOrderPayload($shopId, $order);
                Db::name('erp_sync_tasks')->where('id', $taskId)->update([
                    'task_status' => 'RUNNING',
                    'updated_at'  => date('Y-m-d H:i:s'),
                ]);
                $bizList[] = $payload;
                $activeMeta[$soId] = ['order_id' => $orderId, 'task_id' => $taskId, 'lock_key' => $lockKey];
            } catch (Throwable $e) {
                // SKU 未映射或数据不合法属于不可重试业务错误 -> 立即转人工介入并告警
                $this->markOrderUploadFailure($orderId, $soId, $taskId, $env, 'PRECHECK_FAILED', $e->getMessage(), false);
                Cache::store('redis')->delete($lockKey);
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
                // 严格逐单检查 data.datas[].issuccess 与 o_id，不能仅凭 code=0 判定成功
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
                    // 网络超时：标记 TIMEOUT_VERIFY，延时 60s 后先查单核实再决定是否重推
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
                Cache::store('redis')->delete($m['lock_key']);
            }
        }

        return $res;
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
            ->where('pay_status', 'PAID')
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
                'updated_at'      => $now,
            ]);
            Db::name('erp_order_syncs')->where('order_id', $orderId)->update([
                'erp_order_id'    => $oId,
                'sync_status'     => 'SUCCESS',
                'last_error_code' => '',
                'last_error_msg'  => '',
                'pushed_at'       => $now,
                'updated_at'      => $now,
            ]);
        });
    }

    private function markTimeoutVerify(int $orderId, int $taskId, string $env, string $errMsg): void
    {
        $now = date('Y-m-d H:i:s');
        $nextAt = date('Y-m-d H:i:s', time() + 60);
        Db::name('erp_sync_tasks')->where('id', $taskId)->update([
            'task_status'     => 'TIMEOUT_VERIFY',
            'next_retry_at'   => $nextAt,
            'last_error_code' => 'NETWORK_TIMEOUT',
            'last_error_msg'  => mb_substr($errMsg, 0, 500),
            'updated_at'      => $now,
        ]);
        Queue::later(60, JushuitanOrderPushJob::class, [
            'order_ids' => [$orderId],
            'env'       => $env,
        ], 'jst_openapi_order_push');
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
        $task = Db::name('erp_sync_tasks')->where('id', $taskId)->find();
        $retryCount = (int) ($task['retry_count'] ?? 0) + 1;
        $maxRetry = (int) ($task['max_retry_count'] ?? 5);
        $now = date('Y-m-d H:i:s');

        if ($retryable && $retryCount <= $maxRetry) {
            $delay = self::RETRY_DELAYS[min($retryCount - 1, count(self::RETRY_DELAYS) - 1)];
            Db::name('erp_sync_tasks')->where('id', $taskId)->update([
                'task_status'     => 'FAILED',
                'retry_count'     => $retryCount,
                'next_retry_at'   => date('Y-m-d H:i:s', time() + $delay),
                'last_error_code' => mb_substr($errCode, 0, 64),
                'last_error_msg'  => mb_substr($errMsg, 0, 500),
                'updated_at'      => $now,
            ]);
            Queue::later($delay, JushuitanOrderPushJob::class, [
                'order_ids' => [$orderId],
                'env'       => $env,
            ], 'jst_openapi_order_push');
            return;
        }

        Db::name('erp_sync_tasks')->where('id', $taskId)->update([
            'task_status'     => 'MANUAL_INTERVENE',
            'retry_count'     => $retryCount,
            'last_error_code' => mb_substr($errCode, 0, 64),
            'last_error_msg'  => mb_substr($errMsg, 0, 500),
            'updated_at'      => $now,
        ]);

        Db::name('erp_alert_records')->insert([
            'alert_level' => 'CRITICAL',
            'alert_type'  => $errCode === 'PRECHECK_FAILED' ? 'UNMAPPED_SKU' : 'PUSH_DEAD_LETTER',
            'biz_no'      => $soId,
            'title'       => "订单 {$soId} 上传聚水潭失败已转人工干预",
            'detail'      => "环境:{$env}；错误码:{$errCode}；详情:{$errMsg}",
            'status'      => 'OPEN',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
    }
}
