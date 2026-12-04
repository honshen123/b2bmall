<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Service;

use app\integration\Jushuitan\Client\JushuitanOpenApiClient;
use app\integration\Jushuitan\Mapper\JushuitanAfterSaleMapper;
use app\integration\Jushuitan\Queue\JushuitanAfterSalePushJob;
use app\integration\Jushuitan\Repository\JushuitanIntegrationRepository;
use app\integration\Jushuitan\Repository\JushuitanSyncTaskRepository;
use app\service\system\SystemConfigService;
use RuntimeException;
use think\facade\Db;
use think\facade\Queue;
use Throwable;

/**
 * 聚水潭新版 OpenAPI 售后同步服务 (/open/aftersale/upload)
 * 严格遵循：
 * 1. 仅在总部审核通过后触发异步上传；
 * 2. 发货前退款自动执行 ERP 发货拦截联动（整单取消 / 部分退款回传 refund_status=success）；
 * 3. 严格与微信原路退款解耦：本服务绝不修改 refund_orders 或把售后单标记为微信退款成功，
 *    微信退款入账仅以微信支付 API v3 服务端验签退款回调为准。
 */
final class JushuitanAfterSaleService
{
    public const PATH_AFTERSALE_UPLOAD = '/open/aftersale/upload';
    public const PATH_ORDER_CANCEL     = '/open/jushuitan/orderbyoid/cancel';

    /** 总部审核通过后允许推送聚水潭的售后状态集合（兼容 AfterSaleService 真实枚举与历史别名） */
    public const APPROVED_SYNCABLE_STATUSES = [
        'WAIT_RETURN_GOODS',
        'WAIT_WAREHOUSE_RECEIVE',
        'REFUNDING',
        'APPROVED',
        'WAIT_RETURN_SHIP',
        'RETURN_SHIPPED',
    ];

    public function __construct(
        private readonly JushuitanOpenApiClient $client = new JushuitanOpenApiClient(),
        private readonly JushuitanAfterSaleMapper $mapper = new JushuitanAfterSaleMapper(),
        private readonly JushuitanIntegrationRepository $integrationRepo = new JushuitanIntegrationRepository(),
        private readonly JushuitanSyncTaskRepository $taskRepo = new JushuitanSyncTaskRepository()
    ) {
    }

    /**
     * 总部审核通过后调用：幂等落任务并投递售后异步推送队列
     */
    public function enqueueApprovedAfterSale(int $afterSaleId, ?string $env = null, string $triggerMode = 'AUTO', int $adminId = 0): array
    {
        $as = Db::name('after_sales')->where('id', $afterSaleId)->find();
        if (!$as) {
            return ['queued' => false, 'reason' => 'AFTERSALE_NOT_FOUND'];
        }
        if (!in_array((string) ($as['status'] ?? $as['after_sale_status'] ?? ''), self::APPROVED_SYNCABLE_STATUSES, true)) {
            return ['queued' => false, 'reason' => 'NOT_APPROVED_BY_HQ'];
        }

        $integration = $this->integrationRepo->getIntegration($env);
        $envNorm = (string) $integration['env'];
        $idemKey = sprintf('%s:AFTERSALE_PUSH:%d', $envNorm, $afterSaleId);

        $task = $this->taskRepo->upsertTask(
            (int) $integration['id'],
            $envNorm,
            'AFTERSALE_PUSH',
            $afterSaleId,
            (string) $as['after_sale_no'],
            $idemKey,
            ['after_sale_id' => $afterSaleId, 'trigger_mode' => $triggerMode, 'admin_id' => $adminId]
        );

        Queue::push(JushuitanAfterSalePushJob::class, [
            'after_sale_id' => $afterSaleId,
            'env'           => $envNorm,
        ], 'jst_openapi_aftersale_push');

        return ['queued' => true, 'task_id' => (int) $task['id'], 'after_sale_no' => (string) $as['after_sale_no']];
    }

    /**
     * 执行单笔售后同步（含发货前拦截联动 + /open/aftersale/upload + 回写 erp_as_id）
     */
    public function pushAfterSale(int $afterSaleId, ?string $env = null): array
    {
        $as = Db::name('after_sales')->where('id', $afterSaleId)->find();
        if (!$as || !in_array((string) ($as['status'] ?? $as['after_sale_status'] ?? ''), self::APPROVED_SYNCABLE_STATUSES, true)) {
            throw new RuntimeException("售后单 #{$afterSaleId} 不存在或尚未通过总部审核");
        }

        $order = Db::name('orders')->where('id', (int) $as['order_id'])->find();
        if (!$order) {
            throw new RuntimeException("售后单关联原订单 #{$as['order_id']} 不存在");
        }

        $integration = $this->integrationRepo->getIntegration($env);
        $envNorm = (string) $integration['env'];
        $shopId = (int) ($integration['shop_id'] ?? 0);
        $outerAsId = (string) $as['after_sale_no'];
        $idemKey = sprintf('%s:AFTERSALE_PUSH:%d', $envNorm, $afterSaleId);
        $task = $this->taskRepo->upsertTask((int) $integration['id'], $envNorm, 'AFTERSALE_PUSH', $afterSaleId, $outerAsId, $idemKey);
        $taskId = (int) $task['id'];

        $asItems = Db::name('after_sale_items')->where('after_sale_id', $afterSaleId)->select()->toArray();
        $allOrderItems = Db::name('order_items')->where('order_id', (int) $order['id'])->select()->toArray();
        $skuMap = $this->loadSkuMappings(array_merge($asItems, $allOrderItems));

        try {
            // 1. 发货前退款 ERP 发货拦截联动
            $interceptResult = $this->interceptUnshippedOrderIfNeeded($shopId, $as, $order, $asItems, $allOrderItems, $skuMap, $envNorm, $taskId);

            // 2. 上传售后单至 /open/aftersale/upload
            $warehouseType = (new SystemConfigService())->getInt('jst_as_default_warehouse_type', 2);
            $payload = $this->mapper->mapAfterSaleUpload($shopId, $as, $order, $asItems, $skuMap, $warehouseType);
            $resp = $this->client->post(self::PATH_AFTERSALE_UPLOAD, [$payload], 'AFTERSALE', $outerAsId, $envNorm, $taskId);

            if (!$resp->isSuccess()) {
                throw new RuntimeException("code={$resp->bizCode}: {$resp->bizMessage}");
            }

            $parsed = $this->mapper->parseAfterSaleResponse($resp->data);
            $itemRes = $parsed[$outerAsId] ?? null;
            if ($itemRes === null || !$itemRes['issuccess']) {
                $err = $itemRes !== null ? ($itemRes['msg'] ?: 'issuccess=false') : '响应缺少对应 outer_as_id 回执';
                throw new RuntimeException($err);
            }

            // 3. 仅回写 ERP 售后单号与同步状态（严格不触碰微信退款状态！）
            $now = date('Y-m-d H:i:s');
            Db::transaction(function () use ($afterSaleId, $taskId, $itemRes, $now) {
                Db::name('erp_sync_tasks')->where('id', $taskId)->update([
                    'external_id'     => $itemRes['as_id'],
                    'task_status'     => 'SUCCESS',
                    'last_error_code' => '',
                    'last_error_msg'  => '',
                    'completed_at'    => $now,
                    'updated_at'      => $now,
                ]);
                Db::name('erp_after_sale_syncs')->where('after_sale_id', $afterSaleId)->update([
                    'erp_as_id'      => $itemRes['as_id'],
                    'sync_status'    => 'SUCCESS',
                    'last_error_msg' => '',
                    'synced_at'      => $now,
                    'updated_at'     => $now,
                ]);
            });

            return [
                'success'          => true,
                'outer_as_id'      => $outerAsId,
                'erp_as_id'        => $itemRes['as_id'],
                'intercept_result' => $interceptResult,
                'wechat_refund'    => 'DECOUPLED_WAIT_WXPAY_CALLBACK',
            ];
        } catch (Throwable $e) {
            $now = date('Y-m-d H:i:s');
            Db::name('erp_sync_tasks')->where('id', $taskId)->update([
                'task_status'    => 'FAILED',
                'retry_count'    => (int) ($task['retry_count'] ?? 0) + 1,
                'last_error_msg' => mb_substr($e->getMessage(), 0, 500),
                'updated_at'     => $now,
            ]);
            throw $e;
        }
    }

    /**
     * 发货前退款拦截联动：
     * - 整单全退：调用 /open/jushuitan/orderbyoid/cancel 拦截仓库配货发货
     * - 部分退款：按官方文档通过 /open/jushuitan/orders/upload 回传 refund_qty 与 refund_status=success
     */
    /**
     * 解析售后期间订单的真实履约前状态：
     * 门店申请售后后 orders.status 会变为 AFTER_SALE，真实原状态保存在 status_before_after_sale。
     */
    public static function resolveEffectiveOrderStatus(array $order): string
    {
        $raw = (string) ($order['status'] ?? $order['order_status'] ?? '');
        if ($raw === 'AFTER_SALE' && !empty($order['status_before_after_sale'])) {
            return (string) $order['status_before_after_sale'];
        }
        return $raw;
    }

    private function interceptUnshippedOrderIfNeeded(
        int $shopId,
        array $as,
        array $order,
        array $asItems,
        array $allOrderItems,
        array $skuMap,
        string $env,
        int $taskId
    ): string {
        $orderStatus = self::resolveEffectiveOrderStatus($order);
        if (!in_array($orderStatus, ['PAID_PENDING_SHIP', 'PENDING_SHIP'], true)) {
            return 'NOT_REQUIRED_ALREADY_SHIPPED';
        }
        $type = strtoupper((string) ($as['after_sale_type'] ?? ''));
        if (!in_array($type, ['REFUND_ONLY', 'RETURN_REFUND'], true)) {
            return 'NOT_REFUND_TYPE';
        }

        $totalOrderQty = array_sum(array_map(static fn (array $r): int => (int) $r['qty'], $allOrderItems));
        $refundQtyMap = [];
        $totalRefundQty = 0;
        foreach ($asItems as $ai) {
            $oiId = (int) ($ai['order_item_id'] ?? 0);
            $q = (int) ($ai['apply_qty'] ?? $ai['qty'] ?? 0);
            $refundQtyMap[$oiId] = ($refundQtyMap[$oiId] ?? 0) + $q;
            $totalRefundQty += $q;
        }

        // 1. 发货前整单全额退款 -> 触发 ERP 订单取消拦截
        if ($totalOrderQty > 0 && $totalRefundQty >= $totalOrderQty && !empty($order['erp_order_id'])) {
            $cancelResp = $this->client->post(
                self::PATH_ORDER_CANCEL,
                [
                    'o_ids'       => [(int) $order['erp_order_id']],
                    'cancel_type' => '买家申请发货前整单退款',
                    'remark'      => '售后单:' . $as['after_sale_no'],
                ],
                'AFTERSALE',
                (string) $as['after_sale_no'],
                $env,
                $taskId
            );
            return $cancelResp->isSuccess() ? 'FULL_ORDER_CANCEL_SENT' : ('CANCEL_WARN:' . $cancelResp->bizMessage);
        }

        // 2. 发货前部分退款 -> 回传订单明细 refund_status=success 拦截对应明细发货
        $patchOrder = $this->mapper->mapPreShipPartialRefundOrderPatch($shopId, $order, $allOrderItems, $refundQtyMap, $skuMap);
        $patchResp = $this->client->post(
            JushuitanOrderService::PATH_ORDERS_UPLOAD,
            [$patchOrder],
            'AFTERSALE',
            (string) $as['after_sale_no'],
            $env,
            $taskId
        );
        return $patchResp->isSuccess() ? 'PARTIAL_REFUND_INTERCEPT_SENT' : ('PATCH_WARN:' . $patchResp->bizMessage);
    }

    private function loadSkuMappings(array $items): array
    {
        $skuIds = array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) ($r['sku_id'] ?? 0), $items))));
        if (empty($skuIds)) {
            return [];
        }
        $rows = Db::name('erp_sku_mappings')
            ->where('erp_platform', 'JUSHUITAN')
            ->where('sync_status', 1)
            ->whereIn('sku_id', $skuIds)
            ->select()
            ->toArray();

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['sku_id']] = $row;
        }
        return $map;
    }
}
