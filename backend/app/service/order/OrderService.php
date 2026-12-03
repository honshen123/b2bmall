<?php

declare(strict_types=1);

namespace app\service\order;

use app\common\Context;
use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use app\job\ReleaseExpiredStockJob;
use app\service\cart\CartService;
use app\service\cart\PickingListService;
use app\service\product\PriceEngineService;
use app\service\stock\StockService;
use app\service\system\SystemConfigService;
use app\websocket\CartSyncServer;
use think\facade\Db;
use think\facade\Queue;

/**
 * 正式采购订单结算、商品/价格快照固化、15分钟库存预占与查询服务
 */
final class OrderService
{
    public function preview(int $storeId, array $input): array
    {
        $store = $this->requirePurchaseAuthorizedStore($storeId);
        $warehouseId = max(1, (int) $store['default_warehouse_id']);
        $resolved = $this->resolveCheckoutLines($storeId, $warehouseId, $input, false);
        $batchEstimate = (new DispatchBatchService())->resolveBatch($warehouseId);

        return [
            'store_id'                => $storeId,
            'warehouse_id'            => $warehouseId,
            'items'                   => $resolved['items'],
            'total_qty'               => $resolved['total_qty'],
            'goods_amount'            => $resolved['goods_amount'],
            'freight_amount'          => '0.00',
            'payable_amount'          => $resolved['goods_amount'],
            'estimated_batch'         => $batchEstimate,
            'reserve_minutes'         => (new SystemConfigService())->getInt('stock_reserve_minutes', 15),
        ];
    }

    /**
     * 提交正式采购订单（强库存校验 + 15分钟预占 + 商品/价格快照 + 投递超时释放队列）
     */
    public function createOrder(int $storeId, int $userId, array $input): array
    {
        $store = $this->requirePurchaseAuthorizedStore($storeId);
        $warehouseId = max(1, (int) $store['default_warehouse_id']);
        $settlementType = (string) ($input['settlement_type'] ?? 'FULL_PAY');
        $configSvc = new SystemConfigService();

        if ($settlementType === 'BALANCE' && !$configSvc->getBool('balance_pay_enabled', false)) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '第一阶段暂未开启余额支付，请使用全额微信支付或代付');
        }
        if ($settlementType === 'MONTHLY_CREDIT' && !$configSvc->getBool('monthly_credit_enabled', false)) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '第一阶段暂未开启月结账期，请使用全额微信支付或代付');
        }

        $address = Db::name('store_addresses')
            ->where('id', (int) $input['address_id'])
            ->where('store_id', $storeId)
            ->where('status', 1)
            ->find();

        if (!$address) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '收货地址不存在或不属于当前门店');
        }

        $reserveMinutes = max(1, $configSvc->getInt('stock_reserve_minutes', 15));
        $now = date('Y-m-d H:i:s');
        $payExpireAt = date('Y-m-d H:i:s', time() + $reserveMinutes * 60);

        $order = Db::transaction(function () use ($storeId, $userId, $warehouseId, $settlementType, $address, $input, $reserveMinutes, $now, $payExpireAt): array {
            $orderSource = (string) $input['order_source'];
            $pickingListId = (int) ($input['picking_list_id'] ?? 0);
            $pickingVersion = (int) ($input['picking_version'] ?? 0);

            if ($orderSource === 'PICKING_LIST') {
                (new PickingListService())->assertReadyForCheckout($storeId, $pickingListId, $pickingVersion);
            }

            $resolved = $this->resolveCheckoutLines($storeId, $warehouseId, $input, true);
            $orderNo = 'B2B' . date('YmdHis') . str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

            $orderId = (int) Db::name('orders')->insertGetId([
                'order_no'            => $orderNo,
                'store_id'            => $storeId,
                'user_id'             => $userId,
                'primary_warehouse_id'=> $warehouseId,
                'picking_list_id'     => $pickingListId,
                'picking_version'     => $pickingVersion,
                'order_source'        => $orderSource,
                'settlement_type'     => $settlementType,
                'status'              => 'PENDING_PAY',
                'order_status'        => 'PENDING_PAY',
                'pay_status'          => 'UNPAID',
                'ship_status'         => 'UNSHIPPED',
                'erp_push_status'     => 'NOT_PUSHED',
                'total_qty'           => $resolved['total_qty'],
                'goods_amount'        => $resolved['goods_amount'],
                'freight_amount'      => '0.00',
                'discount_amount'     => '0.00',
                'payable_amount'      => $resolved['goods_amount'],
                'paid_amount'         => '0.00',
                'refunded_amount'     => '0.00',
                'receiver_name'       => (string) $address['receiver_name'],
                'receiver_mobile'     => (string) $address['receiver_mobile'],
                'receiver_province'   => (string) $address['province'],
                'receiver_city'       => (string) $address['city'],
                'receiver_district'   => (string) $address['district'],
                'receiver_address'    => (string) $address['detail_address'],
                'store_remark'        => (string) ($input['store_remark'] ?? ''),
                'pay_expire_at'       => $payExpireAt,
                'created_at'          => $now,
                'updated_at'          => $now,
            ]);

            // 1. 强库存校验并预占 15 分钟
            (new StockService())->reserveForOrder(
                $orderId,
                $orderNo,
                $storeId,
                $warehouseId,
                $resolved['items'],
                $reserveMinutes
            );

            // 2. 固化订单商品与价格快照（生成稳定外部明细关联 ID outer_oi_id 供聚水潭推单与出库回传绑定）
            $orderItemRows = [];
            foreach ($resolved['items'] as $lineIdx => $line) {
                $orderItemRows[] = [
                    'order_id'              => $orderId,
                    'outer_oi_id'           => sprintf('%s-%02d', $orderNo, $lineIdx + 1),
                    'store_id'              => $storeId,
                    'assigned_warehouse_id' => $warehouseId,
                    'product_id'            => (int) $line['product_id'],
                    'sku_id'                => (int) $line['sku_id'],
                    'sku_code'              => (string) $line['sku_code'],
                    'erp_sku_id'            => (string) $line['erp_sku_id'],
                    'barcode'               => (string) $line['barcode'],
                    'product_name'          => (string) $line['product_name'],
                    'spec_name'             => (string) $line['spec_name'],
                    'sku_image'             => (string) $line['sku_image'],
                    'retail_price_snapshot' => (string) $line['retail_price'],
                    'unit_price'            => (string) $line['unit_price'],
                    'price_source'          => (string) $line['price_source'],
                    'qty'                   => (int) $line['qty'],
                    'subtotal_amount'       => (string) $line['subtotal_amount'],
                    'created_at'            => $now,
                    'updated_at'            => $now,
                ];
            }
            Db::name('order_items')->insertAll($orderItemRows);

            // 3. 锁定配货清单或清理已结算购物车行
            if ($orderSource === 'PICKING_LIST' && $pickingListId > 0) {
                Db::name('picking_lists')->where('id', $pickingListId)->update([
                    'status'             => 'CONVERTED',
                    'converted_order_id' => $orderId,
                    'converted_at'       => $now,
                    'updated_at'         => $now,
                ]);
            } elseif (!empty($resolved['cart_item_ids'])) {
                Db::name('cart_items')->whereIn('id', $resolved['cart_item_ids'])->update([
                    'status'     => 2,
                    'updated_at' => $now,
                ]);
            }

            Db::name('order_status_logs')->insert([
                'order_id'      => $orderId,
                'store_id'      => $storeId,
                'from_status'   => '',
                'to_status'     => 'PENDING_PAY',
                'action'        => 'CREATE_ORDER',
                'operator_type' => 'USER',
                'operator_id'   => $userId,
                'remark'        => "门店提交采购订单，库存预占{$reserveMinutes}分钟",
                'created_at'    => $now,
            ]);

            return (array) Db::name('orders')->where('id', $orderId)->find();
        });

        // 事务提交后清理缓存、推送WS并投递15分钟超时自动释放库存队列
        (new CartService())->invalidateCache($storeId);
        if ((int) $order['picking_list_id'] > 0) {
            CartSyncServer::publishToStore($storeId, 'picking.converted', [
                'picking_list_id' => (int) $order['picking_list_id'],
                'order_id'        => (int) $order['id'],
                'order_no'        => (string) $order['order_no'],
            ]);
        }

        Queue::later($reserveMinutes * 60 + 5, ReleaseExpiredStockJob::class, ['order_id' => (int) $order['id']], 'b2b_stock_release');

        return $this->detailForStore($storeId, (int) $order['id']);
    }

    public function cancelOrder(int $storeId, int $orderId, int $userId, string $reason): array
    {
        Db::transaction(function () use ($storeId, $orderId, $userId, $reason): void {
            $order = Db::name('orders')
                ->where('id', $orderId)
                ->where('store_id', $storeId)
                ->lock(true)
                ->find();

            if (!$order) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '订单不存在');
            }
            if ($order['status'] !== 'PENDING_PAY') {
                throw new BusinessException(ErrorCode::ORDER_STATE_INVALID, '仅待付款订单允许直接取消');
            }

            $now = date('Y-m-d H:i:s');
            (new StockService())->releaseReservation($orderId, (string) $order['order_no'], $reason ?: '门店主动取消待付款订单', $userId);

            Db::name('orders')->where('id', $orderId)->update([
                'status'        => 'CANCELLED',
                'order_status'  => 'CANCELLED',
                'ship_status'   => 'CANCELLED',
                'cancelled_at'  => $now,
                'cancel_reason' => $reason ?: '门店主动取消',
                'updated_at'    => $now,
            ]);

            Db::name('proxy_pay_tokens')
                ->where('order_id', $orderId)
                ->where('status', 'ACTIVE')
                ->update(['status' => 'REVOKED', 'updated_at' => $now]);

            Db::name('order_status_logs')->insert([
                'order_id'      => $orderId,
                'store_id'      => $storeId,
                'from_status'   => 'PENDING_PAY',
                'to_status'     => 'CANCELLED',
                'action'        => 'USER_CANCEL',
                'operator_type' => 'USER',
                'operator_id'   => $userId,
                'remark'        => $reason ?: '门店主动取消订单并释放库存',
                'created_at'    => $now,
            ]);
        });

        return $this->detailForStore($storeId, $orderId);
    }

    public function listForStore(int $storeId, array $filters, int $page, int $pageSize): array
    {
        $query = Db::name('orders')->where('store_id', $storeId);
        if (!empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }
        if (!empty($filters['keyword'])) {
            $query->whereLike('order_no', '%' . trim((string) $filters['keyword']) . '%');
        }

        $total = (int) (clone $query)->count();
        $list = $query->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        return ['list' => $list, 'total' => $total];
    }

    public function detailForStore(int $storeId, int $orderId): array
    {
        $order = Db::name('orders')->where('id', $orderId)->where('store_id', $storeId)->find();
        if (!$order) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '订单不存在');
        }
        return $this->hydrateOrderDetail((array) $order);
    }

    /**
     * 统一规范化后台订单列表查询筛选与返回 DTO（完全兼容 order_status/status、pay_status、erp_sync_status/erp_push_status、ship_status、时间范围）
     */
    public static function normalizeAdminOrderFilters(array $filters): array
    {
        $orderStatus = trim((string) ($filters['order_status'] ?? $filters['status'] ?? ''));
        $statusMap = [
            'PAID_PENDING_SHIP' => ['PENDING_SHIP', 'PAID_PENDING_SHIP'],
            'PENDING_SHIP'      => ['PENDING_SHIP', 'PAID_PENDING_SHIP'],
        ];
        $erpStatus = trim((string) ($filters['erp_sync_status'] ?? $filters['erp_push_status'] ?? ''));
        $erpMap = [
            'PENDING' => ['NOT_PUSHED', 'PENDING'],
            'SUCCESS' => ['PUSHED', 'SUCCESS'],
            'FAILED'  => ['FAILED', 'MANUAL_INTERVENE', 'AUTH_ERROR'],
        ];

        return [
            'store_id'            => trim((string) ($filters['store_id'] ?? '')),
            'order_statuses'      => $orderStatus !== '' ? ($statusMap[$orderStatus] ?? [$orderStatus]) : [],
            'pay_status'          => trim((string) ($filters['pay_status'] ?? '')),
            'erp_statuses'        => $erpStatus !== '' ? ($erpMap[$erpStatus] ?? [$erpStatus]) : [],
            'ship_status'         => trim((string) ($filters['ship_status'] ?? '')),
            'dispatch_batch_date' => trim((string) ($filters['dispatch_batch_date'] ?? '')),
            'start_date'          => trim((string) ($filters['start_date'] ?? '')),
            'end_date'            => trim((string) ($filters['end_date'] ?? '')),
            'keyword'             => trim((string) ($filters['keyword'] ?? '')),
        ];
    }

    public static function formatAdminOrderDto(array $row): array
    {
        $rawStatus = (string) ($row['status'] ?? $row['order_status'] ?? '');
        $rawErp = (string) ($row['erp_push_status'] ?? $row['erp_sync_status'] ?? 'NOT_PUSHED');
        $shipStatus = match ($rawStatus) {
            'CANCELLED'             => 'CANCELLED',
            'PARTIAL_SHIPPED'       => 'PARTIAL',
            'SHIPPED', 'COMPLETED'  => 'SHIPPED',
            default                 => 'UNSHIPPED',
        };
        $row['order_status'] = $rawStatus === 'PENDING_SHIP' ? 'PAID_PENDING_SHIP' : $rawStatus;
        $row['status'] = $rawStatus;
        $row['pay_status'] = (string) ($row['pay_status'] ?? 'UNPAID');
        $row['ship_status'] = $shipStatus;
        $row['erp_sync_status'] = $rawErp === 'NOT_PUSHED' ? 'PENDING' : ($rawErp === 'PUSHED' ? 'SUCCESS' : $rawErp);
        $row['erp_push_status'] = $rawErp;
        return $row;
    }

    public function listForAdmin(array $filters, int $page, int $pageSize): array
    {
        $norm = self::normalizeAdminOrderFilters($filters);
        $query = Db::name('orders')
            ->alias('o')
            ->join('stores s', 's.id = o.store_id');

        if ($norm['store_id'] !== '') {
            if (ctype_digit($norm['store_id'])) {
                $query->where('o.store_id', (int) $norm['store_id']);
            } else {
                $query->whereLike('s.store_code', '%' . $norm['store_id'] . '%');
            }
        }
        if (!empty($norm['order_statuses'])) {
            $query->whereIn('o.status', $norm['order_statuses']);
        }
        if ($norm['pay_status'] !== '') {
            $query->where('o.pay_status', $norm['pay_status']);
        }
        if (!empty($norm['erp_statuses'])) {
            $query->whereIn('o.erp_push_status', $norm['erp_statuses']);
        }
        if ($norm['ship_status'] !== '') {
            if ($norm['ship_status'] === 'UNSHIPPED') {
                $query->whereIn('o.status', ['PENDING_PAY', 'PENDING_SHIP', 'PAID_PENDING_SHIP']);
            } elseif ($norm['ship_status'] === 'CANCELLED') {
                $query->where('o.status', 'CANCELLED');
            } elseif ($norm['ship_status'] === 'PARTIAL') {
                $query->where('o.status', 'PARTIAL_SHIPPED');
            } elseif ($norm['ship_status'] === 'SHIPPED') {
                $query->whereIn('o.status', ['SHIPPED', 'COMPLETED']);
            }
        }
        if ($norm['dispatch_batch_date'] !== '') {
            $query->where('o.dispatch_batch_date', $norm['dispatch_batch_date']);
        }
        if ($norm['start_date'] !== '') {
            $query->where('o.created_at', '>=', $norm['start_date'] . ' 00:00:00');
        }
        if ($norm['end_date'] !== '') {
            $query->where('o.created_at', '<=', $norm['end_date'] . ' 23:59:59');
        }
        if ($norm['keyword'] !== '') {
            $kw = '%' . $norm['keyword'] . '%';
            $query->where(static function ($q) use ($kw): void {
                $q->whereLike('o.order_no', $kw)
                    ->whereOrLike('s.name', $kw)
                    ->whereOrLike('s.store_code', $kw)
                    ->whereOrLike('o.erp_order_id', $kw);
            });
        }

        $total = (int) (clone $query)->count();
        $rows = $query
            ->field('o.*, s.name AS store_name, s.store_code')
            ->order('o.id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        $list = array_map([self::class, 'formatAdminOrderDto'], $rows);
        return ['list' => $list, 'total' => $total];
    }

    public function detailForAdmin(int $orderId): array
    {
        $order = Db::name('orders')->where('id', $orderId)->find();
        if (!$order) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '订单不存在');
        }
        return $this->hydrateOrderDetail((array) $order);
    }

    private function hydrateOrderDetail(array $order): array
    {
        $orderId = (int) $order['id'];
        $dto = self::formatAdminOrderDto($order);
        return array_merge($dto, [
            'order'            => $dto,
            'items'            => Db::name('order_items')->where('order_id', $orderId)->select()->toArray(),
            'payments'         => Db::name('payment_orders')->where('order_id', $orderId)->order('id', 'desc')->select()->toArray(),
            'shipment_batches' => Db::name('order_shipment_batches')->where('order_id', $orderId)->order('batch_seq', 'asc')->select()->toArray(),
            'packages'         => Db::name('order_packages')->where('order_id', $orderId)->order('id', 'asc')->select()->toArray(),
            'status_logs'      => Db::name('order_status_logs')->where('order_id', $orderId)->order('id', 'desc')->select()->toArray(),
        ]);
    }

    private function resolveCheckoutLines(int $storeId, int $warehouseId, array $input, bool $strictStock): array
    {
        $orderSource = (string) $input['order_source'];
        $rawLines = [];
        $cartItemIds = [];

        if ($orderSource === 'PICKING_LIST') {
            $pickingListId = (int) ($input['picking_list_id'] ?? 0);
            $rows = Db::name('picking_list_items')
                ->where('picking_list_id', $pickingListId)
                ->where('store_id', $storeId)
                ->where('is_removed_by_store', 0)
                ->whereIn('item_status', ['NORMAL', 'REPLACED_IN'])
                ->select()
                ->toArray();
            foreach ($rows as $r) {
                $rawLines[] = ['sku_id' => (int) $r['sku_id'], 'qty' => (int) $r['current_qty']];
            }
        } else {
            $selectedIds = array_values(array_filter(array_map('intval', (array) ($input['cart_item_ids'] ?? []))));
            $q = Db::name('cart_items')->where('store_id', $storeId)->where('status', 1);
            if (!empty($selectedIds)) {
                $q->whereIn('id', $selectedIds);
            } else {
                $q->where('is_checked', 1);
            }
            $rows = $q->select()->toArray();
            foreach ($rows as $r) {
                $cartItemIds[] = (int) $r['id'];
                $rawLines[] = ['sku_id' => (int) $r['sku_id'], 'qty' => (int) $r['qty']];
            }
        }

        if (empty($rawLines)) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '没有可结算的有效商品');
        }

        $skuIds = array_column($rawLines, 'sku_id');
        $skus = Db::name('product_skus')
            ->alias('sku')
            ->join('products p', 'p.id = sku.product_id')
            ->whereIn('sku.id', $skuIds)
            ->whereNull('sku.deleted_at')
            ->whereNull('p.deleted_at')
            ->where('sku.status', 1)
            ->where('p.status', 1)
            ->column('sku.*, p.name AS product_name, p.main_image', 'sku.id');

        $erpMap = Db::name('erp_sku_mappings')
            ->where('erp_platform', 'JUSHUITAN')
            ->whereIn('sku_id', $skuIds)
            ->column('erp_sku_id', 'sku_id');

        $stockMap = Db::name('sku_stocks')
            ->where('warehouse_id', $warehouseId)
            ->whereIn('sku_id', $skuIds)
            ->column('available_qty', 'sku_id');

        $priceEngine = new PriceEngineService();
        $priceMap = $priceEngine->resolveSkuPrices($storeId, $skuIds);

        $items = [];
        $totalQty = 0;
        $goodsAmount = '0.00';

        foreach ($rawLines as $rl) {
            $skuId = $rl['sku_id'];
            $qty = $rl['qty'];
            if (!isset($skus[$skuId])) {
                throw new BusinessException(ErrorCode::NOT_FOUND, "SKU#{$skuId} 已下架，无法结算");
            }
            $sku = $skus[$skuId];
            $priceEngine->validatePurchaseRule($sku, $qty);

            $avail = (int) ($stockMap[$skuId] ?? 0);
            if ($strictStock && $avail < $qty) {
                throw new BusinessException(
                    ErrorCode::STOCK_INSUFFICIENT,
                    "{$sku['product_name']}({$sku['spec_name']}) 库存不足(仅剩 {$avail}，需 {$qty})，禁止结算"
                );
            }

            $unitPrice = $priceMap[$skuId]['unit_price'] ?? number_format((float) $sku['wholesale_price'], 2, '.', '');
            $priceSource = $priceMap[$skuId]['price_source'] ?? 'HQ_UNIFIED';
            $subtotal = PriceEngineService::mulAmount($unitPrice, $qty);
            $totalQty += $qty;
            $goodsAmount = function_exists('bcadd') ? bcadd($goodsAmount, $subtotal, 2) : number_format((float) $goodsAmount + (float) $subtotal, 2, '.', '');

            $items[] = [
                'product_id'    => (int) $sku['product_id'],
                'sku_id'        => $skuId,
                'sku_code'      => (string) $sku['sku_code'],
                'erp_sku_id'    => (string) ($erpMap[$skuId] ?? ''),
                'barcode'       => (string) $sku['barcode'],
                'product_name'  => (string) $sku['product_name'],
                'spec_name'     => (string) $sku['spec_name'],
                'sku_image'     => (string) ($sku['image_url'] ?: $sku['main_image']),
                'retail_price'  => number_format((float) $sku['retail_price'], 2, '.', ''),
                'unit_price'    => $unitPrice,
                'price_source'  => $priceSource,
                'qty'           => $qty,
                'available_qty' => $avail,
                'subtotal_amount'=> $subtotal,
            ];
        }

        return [
            'items'         => $items,
            'total_qty'     => $totalQty,
            'goods_amount'  => $goodsAmount,
            'cart_item_ids' => $cartItemIds,
        ];
    }

    private function requirePurchaseAuthorizedStore(int $storeId): array
    {
        $store = Db::name('stores')->where('id', $storeId)->whereNull('deleted_at')->find();
        if (!$store || (int) $store['status'] !== 1) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '门店不存在或已禁用');
        }
        if ((int) $store['audit_status'] !== 1 || (int) $store['can_view_wholesale'] !== 1) {
            throw new BusinessException(ErrorCode::STORE_NOT_AUDITED, null, null, 403);
        }
        return (array) $store;
    }

    public function adminCancelUnpaidOrder(int $orderId, int $adminId, string $reason = '总部人工取消未支付订单'): array
    {
        $order = Db::name('orders')->where('id', $orderId)->find();
        if (!$order) {
            throw new \app\common\BusinessException('订单不存在', 40401);
        }
        if ((string) $order['order_status'] !== 'PENDING_PAY' || (string) ($order['pay_status'] ?? 'UNPAID') === 'PAID') {
            throw new \app\common\BusinessException('仅待付款订单允许取消，已支付或已履约订单严禁取消/删除', 40009);
        }
        return $this->cancelOrder((int) $order['store_id'], $orderId, $adminId, trim($reason) !== '' ? trim($reason) : '总部人工取消未支付订单');
    }
}
