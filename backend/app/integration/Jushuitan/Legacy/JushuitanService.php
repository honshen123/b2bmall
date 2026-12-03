<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Legacy;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use app\integration\Jushuitan\Qimen\Config\QimenConfigProvider;
use app\integration\Jushuitan\Qimen\Contracts\JushuitanQimenGatewayInterface;
use app\integration\Jushuitan\Qimen\Dto\InternalOrderPushDTO;
use app\integration\Jushuitan\Qimen\Dto\InternalOutboundSyncDTO;
use app\integration\Jushuitan\Qimen\Dto\QimenRequestDTO;
use app\integration\Jushuitan\Qimen\Dto\QimenResponseDTO;
use app\integration\Jushuitan\Qimen\Gateway\MockQimenGateway;
use app\integration\Jushuitan\Qimen\Gateway\PendingDocQimenGateway;
use app\integration\Jushuitan\Qimen\Service\ErpApiLogService;
use app\integration\Jushuitan\Qimen\Service\ErpIdempotencyGuard;
use app\integration\Jushuitan\Qimen\Service\ErpMonitorService;
use app\job\PushOrderToErpQimenJob;
use think\facade\Db;
use think\facade\Queue;
use Throwable;

/**
 * 聚水潭 ERP 独立核心集成服务（面向奇门 API 适配架构）
 * 统一编排：
 * 1. 商品 SKU 映射管理与推单前强校验；
 * 2. 微信支付成功后异步入队推单 + ERP 订单号回写；
 * 3. 指数退避重试与死信人工介入；
 * 4. 订单状态同步；
 * 5. 出库信息与多包裹物流单号同步（写入6表履约模型供小程序实时展示）；
 * 6. 全链路幂等、调用审计日志与异常监控告警。
 */
final class JushuitanService
{
    /** 失败重试指数退避秒数：1m -> 5m -> 15m -> 30m -> 60m */
    private const RETRY_DELAYS = [60, 300, 900, 1800, 3600];

    private JushuitanQimenGatewayInterface $gateway;
    private QimenConfigProvider $configProvider;
    private ErpApiLogService $logger;
    private ErpIdempotencyGuard $idempotency;
    private ErpMonitorService $monitor;

    public function __construct(
        ?JushuitanQimenGatewayInterface $gateway = null,
        ?QimenConfigProvider $configProvider = null,
        ?ErpApiLogService $logger = null,
        ?ErpIdempotencyGuard $idempotency = null,
        ?ErpMonitorService $monitor = null
    ) {
        $this->configProvider = $configProvider ?? new QimenConfigProvider();
        $this->logger = $logger ?? new ErpApiLogService();
        $this->idempotency = $idempotency ?? new ErpIdempotencyGuard();
        $this->monitor = $monitor ?? new ErpMonitorService();
        $this->gateway = $gateway ?? $this->resolveDefaultGateway();
    }

    // =========================================================================
    // 1. 商品 SKU 映射管理
    // =========================================================================

    public function bindSkuMapping(
        int $localSkuId,
        string $erpSkuId,
        string $erpItemId = '',
        bool $isCombine = false
    ): void {
        $erpSkuId = trim($erpSkuId);
        if ($localSkuId <= 0 || $erpSkuId === '') {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '本地 SKU ID 与聚水潭 ERP SKU 编码均不能为空');
        }

        $shopId = $this->configProvider->getConfig()['shop_id'];
        $now = date('Y-m-d H:i:s');
        $exists = Db::name('erp_sku_mappings')
            ->where('erp_platform', 'JUSHUITAN')
            ->where('sku_id', $localSkuId)
            ->find();

        if ($exists) {
            Db::name('erp_sku_mappings')->where('id', $exists['id'])->update([
                'erp_shop_id'    => $shopId,
                'erp_item_id'    => $erpItemId,
                'erp_sku_id'     => $erpSkuId,
                'is_combine'     => $isCombine ? 1 : 0,
                'sync_status'    => 1,
                'last_synced_at' => $now,
                'updated_at'     => $now,
            ]);
            return;
        }

        Db::name('erp_sku_mappings')->insert([
            'sku_id'         => $localSkuId,
            'erp_platform'   => 'JUSHUITAN',
            'erp_shop_id'    => $shopId,
            'erp_item_id'    => $erpItemId,
            'erp_sku_id'     => $erpSkuId,
            'is_combine'     => $isCombine ? 1 : 0,
            'sync_status'    => 1,
            'last_synced_at' => $now,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);
    }

    /**
     * 校验订单内所有商品是否均已完成 ERP SKU 映射，缺映射立即告警并阻断脏推单
     * @return array<int, array> sku_id => mapping row
     */
    public function resolveAndValidateOrderSkuMappings(int $orderId, string $orderNo, array $orderItems): array
    {
        $skuIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['sku_id'], $orderItems)));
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

        $missing = [];
        foreach ($orderItems as $item) {
            $sid = (int) $item['sku_id'];
            if (!isset($map[$sid]) || trim((string) $map[$sid]['erp_sku_id']) === '') {
                $missing[] = sprintf('SKU#%d(%s)', $sid, (string) ($item['sku_code'] ?? $item['product_name'] ?? ''));
            }
        }

        if (!empty($missing)) {
            $detail = '订单 ' . $orderNo . ' 存在未映射聚水潭编码的商品：' . implode('、', $missing);
            $this->monitor->raiseAlert('CRITICAL', 'UNMAPPED_SKU', $orderNo, '订单推单因缺少ERP SKU映射被阻断', $detail);
            throw new BusinessException(ErrorCode::ERP_PUSH_FAILED, $detail);
        }

        return $map;
    }

    // =========================================================================
    // 2. 微信支付成功后异步入队推单 & 订单推送执行
    // =========================================================================

    /**
     * 微信支付服务端验签回调入账成功后调用：幂等创建同步任务并投递 Redis 异步队列
     */
    public function dispatchOrderAfterPaid(int $orderId): array
    {
        $order = Db::name('orders')->where('id', $orderId)->find();
        if (!$order) {
            throw new BusinessException(ErrorCode::ORDER_NOT_FOUND, '订单不存在');
        }
        if ((int) $order['pay_status'] !== 1) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '仅允许对已确认微信支付成功的订单发起ERP推单');
        }

        $cfg = $this->configProvider->getConfig();
        $now = date('Y-m-d H:i:s');

        $syncRow = Db::name('erp_order_syncs')->where('order_id', $orderId)->find();
        if ($syncRow) {
            if ((string) $syncRow['sync_status'] === 'SUCCESS') {
                return ['queued' => false, 'reason' => 'ALREADY_SYNCED', 'erp_order_id' => $syncRow['erp_order_id']];
            }
            Db::name('erp_order_syncs')->where('id', $syncRow['id'])->update([
                'sync_status'   => 'PENDING',
                'next_retry_at' => $now,
                'updated_at'    => $now,
            ]);
        } else {
            Db::name('erp_order_syncs')->insert([
                'order_id'        => $orderId,
                'order_no'        => (string) $order['order_no'],
                'store_id'        => (int) $order['store_id'],
                'erp_platform'    => 'JUSHUITAN',
                'erp_shop_id'     => $cfg['shop_id'],
                'sync_status'     => 'PENDING',
                'retry_count'     => 0,
                'max_retry_count' => $cfg['max_retry'],
                'next_retry_at'   => $now,
                'created_at'      => $now,
                'updated_at'      => $now,
            ]);
        }

        Queue::push(PushOrderToErpQimenJob::class, ['order_id' => $orderId], 'erp_order_push');

        return ['queued' => true, 'order_id' => $orderId, 'order_no' => (string) $order['order_no']];
    }

    /**
     * 执行单笔订单推送到聚水潭奇门，并完成 ERP 单号回写 / 失败退避重试 / 死信告警
     */
    public function pushOrder(int $orderId, bool $manualTrigger = false): QimenResponseDTO
    {
        $order = Db::name('orders')->where('id', $orderId)->find();
        if (!$order) {
            throw new BusinessException(ErrorCode::ORDER_NOT_FOUND, '订单不存在');
        }
        $orderNo = (string) $order['order_no'];
        $idemKey = 'ORDER_PUSH:' . $orderId;

        if (!$manualTrigger && !$this->idempotency->acquire($idemKey, 'ORDER_PUSH', $orderNo)) {
            $existing = Db::name('erp_order_syncs')->where('order_id', $orderId)->find();
            return new QimenResponseDTO(
                success: true,
                httpStatus: 200,
                erpOrderNo: (string) ($existing['erp_order_id'] ?? ''),
                normalizedData: ['idempotent_skip' => true]
            );
        }

        Db::name('erp_order_syncs')->where('order_id', $orderId)->update([
            'sync_status' => 'PUSHING',
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);

        try {
            $dto = $this->assembleInternalOrderPushDTO($order);
            $request = new QimenRequestDTO(
                operation: 'order_push',
                bizType: 'ORDER',
                bizNo: $orderNo,
                idempotencyKey: $idemKey,
                internalPayload: $dto->toArray()
            );

            $resp = $this->gateway->send($request);

            $this->logger->record(
                'OUTBOUND',
                'qimen:order_push',
                'ORDER',
                $orderNo,
                ['idempotency_key' => $idemKey, 'driver' => $this->configProvider->getConfig()['driver']],
                $resp->rawRequest,
                $resp->httpStatus,
                $resp->rawResponse,
                $resp->success,
                $resp->errorCode,
                $resp->errorMessage,
                $resp->costMs
            );

            if ($resp->success && $resp->erpOrderNo !== '') {
                $now = date('Y-m-d H:i:s');
                Db::transaction(function () use ($orderId, $resp, $now) {
                    Db::name('erp_order_syncs')->where('order_id', $orderId)->update([
                        'erp_order_id'    => $resp->erpOrderNo,
                        'sync_status'     => 'SUCCESS',
                        'last_error_code' => '',
                        'last_error_msg'  => '',
                        'pushed_at'       => $now,
                        'updated_at'      => $now,
                    ]);
                    Db::name('orders')->where('id', $orderId)->update([
                        'erp_order_id'  => $resp->erpOrderNo,
                        'erp_pushed_at' => $now,
                        'updated_at'    => $now,
                    ]);
                });
                $this->idempotency->markSuccess($idemKey);
                return $resp;
            }

            $this->handlePushFailure($orderId, $orderNo, $idemKey, $resp->errorCode ?: 'PUSH_FAILED', $resp->errorMessage ?: 'ERP未返回单号', $resp->retryable);
            return $resp;
        } catch (Throwable $e) {
            $this->logger->record(
                'OUTBOUND',
                'qimen:order_push',
                'ORDER',
                $orderNo,
                ['idempotency_key' => $idemKey],
                '',
                0,
                '',
                false,
                'EXCEPTION',
                $e->getMessage(),
                0
            );
            $retryable = !($e instanceof BusinessException);
            $this->handlePushFailure($orderId, $orderNo, $idemKey, 'EXCEPTION', $e->getMessage(), $retryable);
            throw $e;
        }
    }

    // =========================================================================
    // 3. 订单状态同步
    // =========================================================================

    public function syncOrderStatus(int $orderId): array
    {
        $order = Db::name('orders')->where('id', $orderId)->find();
        if (!$order) {
            throw new BusinessException(ErrorCode::ORDER_NOT_FOUND, '订单不存在');
        }
        $orderNo = (string) $order['order_no'];
        $req = new QimenRequestDTO(
            operation: 'order_status',
            bizType: 'ORDER',
            bizNo: $orderNo,
            idempotencyKey: 'ORDER_STATUS:' . $orderId . ':' . date('YmdHi'),
            internalPayload: [
                'order_no'     => $orderNo,
                'erp_order_id' => (string) ($order['erp_order_id'] ?? ''),
            ]
        );
        $resp = $this->gateway->send($req);

        $this->logger->record(
            'OUTBOUND',
            'qimen:order_status',
            'ORDER',
            $orderNo,
            [],
            $resp->rawRequest,
            $resp->httpStatus,
            $resp->rawResponse,
            $resp->success,
            $resp->errorCode,
            $resp->errorMessage,
            $resp->costMs
        );

        return [
            'order_no'   => $orderNo,
            'success'    => $resp->success,
            'erp_status' => (string) ($resp->normalizedData['erp_status'] ?? ''),
            'raw'        => $resp->normalizedData,
        ];
    }

    // =========================================================================
    // 4. 出库信息与多包裹物流单号回传同步（驱动小程序端物流展示）
    // =========================================================================

    /**
     * 处理聚水潭出库与物流回传（支持奇门入站回调与定时主动拉取两种入口）
     * 完整写入 6 表履约模型：order_shipment_batches / order_packages / order_package_items / logistics_traces
     */
    public function syncOutboundAndLogistics(InternalOutboundSyncDTO $dto, string $rawBody = ''): array
    {
        $idemKey = 'OUTBOUND_SYNC:' . $dto->eventId;
        if (!$this->idempotency->acquire($idemKey, 'OUTBOUND_SYNC', $dto->orderNo, $rawBody)) {
            return ['processed' => false, 'reason' => 'IDEMPOTENT_DUPLICATE', 'order_no' => $dto->orderNo];
        }

        try {
            $order = Db::name('orders')->where('order_no', $dto->orderNo)->find();
            if (!$order) {
                throw new BusinessException(ErrorCode::ORDER_NOT_FOUND, "未找到商城订单 {$dto->orderNo}");
            }

            $orderId = (int) $order['id'];
            $storeId = (int) $order['store_id'];
            $logistics = $this->resolveLogisticsCompany($dto->erpLogisticsCode, $dto->erpLogisticsCompany);
            $warehouseId = $this->resolveWarehouseId($dto->erpWarehouseCode);
            $now = date('Y-m-d H:i:s');

            $batchId = 0;
            $packageIds = [];

            Db::transaction(function () use (
                $orderId,
                $storeId,
                $warehouseId,
                $dto,
                $logistics,
                $now,
                &$batchId,
                &$packageIds
            ) {
                $batchNo = $dto->erpOutboundNo !== '' ? $dto->erpOutboundNo : ('ERP_OUT_' . date('YmdHis') . '_' . $orderId);
                $existingBatch = Db::name('order_shipment_batches')
                    ->where('order_id', $orderId)
                    ->where('batch_no', $batchNo)
                    ->find();

                if ($existingBatch) {
                    $batchId = (int) $existingBatch['id'];
                } else {
                    $batchId = (int) Db::name('order_shipment_batches')->insertGetId([
                        'order_id'       => $orderId,
                        'store_id'       => $storeId,
                        'warehouse_id'   => $warehouseId,
                        'batch_no'       => $batchNo,
                        'erp_out_id'     => $dto->erpOutboundNo,
                        'ship_status'    => 'SHIPPED',
                        'shipped_at'     => $dto->shippedAt ?: $now,
                        'created_at'     => $now,
                        'updated_at'     => $now,
                    ]);
                }

                // 合并主包裹 + 多包裹子单号
                $allTrackingNos = array_values(array_unique(array_filter(array_merge([$dto->trackingNo], $dto->subTrackingNos))));
                foreach ($allTrackingNos as $idx => $trackingNo) {
                    $pkg = Db::name('order_packages')
                        ->where('order_id', $orderId)
                        ->where('tracking_no', $trackingNo)
                        ->find();

                    if ($pkg) {
                        $pkgId = (int) $pkg['id'];
                    } else {
                        $pkgId = (int) Db::name('order_packages')->insertGetId([
                            'order_id'          => $orderId,
                            'store_id'          => $storeId,
                            'shipment_batch_id' => $batchId,
                            'warehouse_id'      => $warehouseId,
                            'logistics_code'    => $logistics['logistics_code'],
                            'logistics_company' => $logistics['logistics_company'],
                            'tracking_no'       => $trackingNo,
                            'package_status'    => 'IN_TRANSIT',
                            'shipped_at'        => $dto->shippedAt ?: $now,
                            'created_at'        => $now,
                            'updated_at'        => $now,
                        ]);

                        // 主包裹挂接出库明细
                        if ($idx === 0 && !empty($dto->shippedItems)) {
                            $this->bindPackageItems($orderId, $pkgId, $dto->shippedItems, $now);
                        }
                    }

                    $packageIds[] = $pkgId;

                    // 写入初始出库物流轨迹，确保小程序立即可见
                    $this->appendLogisticsTraces($pkgId, $trackingNo, $dto, $now);
                }

                // 更新主订单履约状态（部分发货 / 全部已发货）
                $targetStatus = $dto->isAllShipped ? 'SHIPPED' : 'PARTIAL_SHIPPED';
                Db::name('orders')->where('id', $orderId)->update([
                    'order_status' => $targetStatus,
                    'shipped_at'   => $dto->shippedAt ?: $now,
                    'updated_at'   => $now,
                ]);
            });

            $this->idempotency->markSuccess($idemKey);
            return [
                'processed'   => true,
                'order_no'    => $dto->orderNo,
                'batch_id'    => $batchId,
                'package_ids' => $packageIds,
                'is_all'      => $dto->isAllShipped,
            ];
        } catch (Throwable $e) {
            $this->idempotency->markFailed($idemKey, $e->getMessage());
            $this->monitor->raiseAlert(
                'CRITICAL',
                'OUTBOUND_SYNC_FAIL',
                $dto->orderNo,
                "ERP出库/物流同步失败（订单 {$dto->orderNo}）",
                $e->getMessage()
            );
            throw $e;
        }
    }

    public function getGateway(): JushuitanQimenGatewayInterface
    {
        return $this->gateway;
    }

    // =========================================================================
    // 内部辅助方法
    // =========================================================================

    private function resolveDefaultGateway(): JushuitanQimenGatewayInterface
    {
        $driver = $this->configProvider->getConfig()['driver'];
        return match ($driver) {
            'mock'  => new MockQimenGateway(),
            default => new PendingDocQimenGateway(),
        };
    }

    private function assembleInternalOrderPushDTO(array $order): InternalOrderPushDTO
    {
        $orderId = (int) $order['id'];
        $orderNo = (string) $order['order_no'];
        $store = Db::name('stores')->where('id', (int) $order['store_id'])->find() ?: [];
        $items = Db::name('order_items')->where('order_id', $orderId)->select()->toArray();
        $skuMap = $this->resolveAndValidateOrderSkuMappings($orderId, $orderNo, $items);

        $pay = Db::name('payment_orders')
            ->where('order_id', $orderId)
            ->where('pay_status', 'PAID')
            ->order('id', 'desc')
            ->find() ?: [];

        $mappedItems = [];
        foreach ($items as $item) {
            $sid = (int) $item['sku_id'];
            $mappedItems[] = [
                'outer_oi_id'     => (string) $item['id'],
                'local_sku_id'    => $sid,
                'erp_sku_id'      => (string) $skuMap[$sid]['erp_sku_id'],
                'erp_item_id'     => (string) $skuMap[$sid]['erp_item_id'],
                'sku_name'        => (string) ($item['sku_name'] ?? $item['product_name'] ?? ''),
                'qty'             => (int) $item['qty'],
                'unit_price'      => number_format((float) $item['unit_price'], 2, '.', ''),
                'subtotal_amount' => number_format((float) $item['subtotal_amount'], 2, '.', ''),
            ];
        }

        return new InternalOrderPushDTO(
            orderId: $orderId,
            orderNo: $orderNo,
            storeId: (int) $order['store_id'],
            storeCode: (string) ($store['store_code'] ?? ''),
            storeName: (string) ($store['store_name'] ?? ''),
            orderStatus: (string) $order['order_status'],
            paidAt: (string) ($order['paid_at'] ?? ''),
            createdAt: (string) ($order['created_at'] ?? ''),
            goodsAmount: number_format((float) ($order['goods_amount'] ?? 0), 2, '.', ''),
            discountAmount: number_format((float) ($order['discount_amount'] ?? 0), 2, '.', ''),
            freightAmount: number_format((float) ($order['freight_amount'] ?? 0), 2, '.', ''),
            payableAmount: number_format((float) ($order['payable_amount'] ?? 0), 2, '.', ''),
            paymentOutTradeNo: (string) ($pay['out_trade_no'] ?? ''),
            wxTransactionId: (string) ($pay['wx_transaction_id'] ?? ''),
            payMode: (string) ($pay['pay_mode'] ?? 'SELF_MINIAPP'),
            receiverName: (string) ($order['receiver_name'] ?? ''),
            receiverMobile: (string) ($order['receiver_mobile'] ?? ''),
            receiverProvince: (string) ($order['receiver_province'] ?? ''),
            receiverCity: (string) ($order['receiver_city'] ?? ''),
            receiverDistrict: (string) ($order['receiver_district'] ?? ''),
            receiverAddress: (string) ($order['receiver_address'] ?? ''),
            buyerRemark: (string) ($order['buyer_remark'] ?? ''),
            dispatchBatchDate: (string) ($order['dispatch_batch_date'] ?? ''),
            items: $mappedItems
        );
    }

    private function handlePushFailure(
        int $orderId,
        string $orderNo,
        string $idemKey,
        string $errCode,
        string $errMsg,
        bool $retryable
    ): void {
        $this->idempotency->markFailed($idemKey, $errMsg);
        $sync = Db::name('erp_order_syncs')->where('order_id', $orderId)->find();
        $retryCount = (int) ($sync['retry_count'] ?? 0) + 1;
        $maxRetry = (int) ($sync['max_retry_count'] ?? 5);
        $now = date('Y-m-d H:i:s');

        if ($retryable && $retryCount <= $maxRetry) {
            $delay = self::RETRY_DELAYS[min($retryCount - 1, count(self::RETRY_DELAYS) - 1)];
            $nextRetryAt = date('Y-m-d H:i:s', time() + $delay);
            Db::name('erp_order_syncs')->where('order_id', $orderId)->update([
                'sync_status'     => 'FAILED',
                'retry_count'     => $retryCount,
                'next_retry_at'   => $nextRetryAt,
                'last_error_code' => mb_substr($errCode, 0, 64),
                'last_error_msg'  => mb_substr($errMsg, 0, 500),
                'updated_at'      => $now,
            ]);
            Queue::later($delay, PushOrderToErpQimenJob::class, ['order_id' => $orderId], 'erp_order_push');
            return;
        }

        // 超过最大重试次数或不可重试业务错误 -> 标记人工干预并发出严重告警
        Db::name('erp_order_syncs')->where('order_id', $orderId)->update([
            'sync_status'     => 'MANUAL_INTERVENE',
            'retry_count'     => $retryCount,
            'last_error_code' => mb_substr($errCode, 0, 64),
            'last_error_msg'  => mb_substr($errMsg, 0, 500),
            'updated_at'      => $now,
        ]);

        $this->monitor->raiseAlert(
            'CRITICAL',
            'PUSH_DEAD_LETTER',
            $orderNo,
            "订单 {$orderNo} 推送聚水潭ERP失败已进入人工干预",
            "错误码: {$errCode}；原因: {$errMsg}；已重试 {$retryCount} 次，请在后台排查后手动补推。"
        );
    }

    private function resolveLogisticsCompany(string $erpLcId, string $erpCompany): array
    {
        $row = Db::name('erp_logistics_mappings')
            ->where('erp_platform', 'JUSHUITAN')
            ->where('erp_lc_id', $erpLcId)
            ->where('status', 1)
            ->find();

        if ($row) {
            return [
                'logistics_code'    => (string) $row['logistics_code'],
                'logistics_company' => (string) $row['logistics_company'],
            ];
        }

        return [
            'logistics_code'    => $erpLcId !== '' ? strtoupper($erpLcId) : 'OTHER',
            'logistics_company' => $erpCompany !== '' ? $erpCompany : '其他物流',
        ];
    }

    private function resolveWarehouseId(string $erpWarehouseCode): int
    {
        if ($erpWarehouseCode !== '') {
            $wh = Db::name('warehouses')->where('code', $erpWarehouseCode)->find();
            if ($wh) {
                return (int) $wh['id'];
            }
        }
        return (int) (Db::name('warehouses')->order('id', 'asc')->value('id') ?: 1);
    }

    private function bindPackageItems(int $orderId, int $packageId, array $shippedItems, string $now): void
    {
        $orderItems = Db::name('order_items')->where('order_id', $orderId)->select()->toArray();
        $byId = [];
        foreach ($orderItems as $oi) {
            $byId[(int) $oi['id']] = $oi;
        }

        foreach ($shippedItems as $si) {
            $oiId = (int) ($si['outer_oi_id'] ?? 0);
            $oi = $byId[$oiId] ?? null;
            $qty = max(1, (int) ($si['shipped_qty'] ?? 1));
            Db::name('order_package_items')->insert([
                'package_id'    => $packageId,
                'order_item_id' => $oiId,
                'sku_id'        => (int) ($oi['sku_id'] ?? 0),
                'shipped_qty'   => $qty,
                'created_at'    => $now,
            ]);
        }
    }

    private function appendLogisticsTraces(int $packageId, string $trackingNo, InternalOutboundSyncDTO $dto, string $now): void
    {
        $nodes = !empty($dto->traces)
            ? $dto->traces
            : [[
                'trace_time' => $dto->shippedAt ?: $now,
                'status'     => 'SHIPPED',
                'context'    => sprintf('聚水潭仓库已出库发货（单号：%s）', $trackingNo),
            ]];

        foreach ($nodes as $node) {
            Db::name('logistics_traces')->insert([
                'package_id'   => $packageId,
                'tracking_no'  => $trackingNo,
                'trace_time'   => (string) ($node['trace_time'] ?? $now),
                'trace_status' => (string) ($node['status'] ?? 'IN_TRANSIT'),
                'trace_desc'   => mb_substr((string) ($node['context'] ?? ''), 0, 500),
                'created_at'   => $now,
            ]);
        }
    }
}
