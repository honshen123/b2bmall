<?php

declare(strict_types=1);

namespace app\service\cart;

use app\common\Context;
use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use app\service\product\PriceEngineService;
use app\websocket\CartSyncServer;
use think\facade\Cache;
use think\facade\Db;

/**
 * 并发增强版服务端共享购物车服务（H5 与小程序统一使用）
 * 解决：
 * 1. 门店强隔离防串店（每次响应显式回传 store_id 与 cart_version）
 * 2. 多人同时配货/店长与总部并发修改（Redis门店写锁 + store_carts.cart_version 乐观锁冲突返回最新快照）
 * 3. 商品批量加购（单批次返回成功项与库存/规则失败明细）
 * 4. 价格变动自动标出（对比 price_at_add 与实时生效协议价/统一价）
 * 5. 购物车过期归档（72h）与一键异常恢复
 * 6. 断网重连版本比对（client_version < server_version 自动下发全量快照）
 */
final class UnifiedCartService
{
    private const CACHE_PREFIX = 'cart:pro:store:';
    private const LOCK_PREFIX = 'lock:cart:store:';
    private const DEFAULT_EXPIRE_HOURS = 72;

    public function getCart(int $storeId, bool $bypassCache = false): array
    {
        $cacheKey = self::CACHE_PREFIX . $storeId;
        if (!$bypassCache) {
            $cached = Cache::store('redis')->get($cacheKey);
            if (is_array($cached) && (int) ($cached['store_id'] ?? 0) === $storeId) {
                return $cached;
            }
        }

        $store = $this->requireActiveStore($storeId, Context::terminal() === 'MINIAPP');
        $warehouseId = max(1, (int) $store['default_warehouse_id']);
        $cartMeta = $this->ensureStoreCartMeta($storeId);

        $rows = Db::name('cart_items')
            ->alias('ci')
            ->join('product_skus sku', 'sku.id = ci.sku_id')
            ->join('products p', 'p.id = ci.product_id')
            ->where('ci.store_id', $storeId)
            ->where('ci.status', 1)
            ->field('ci.*, p.name AS product_name, p.main_image, p.status AS product_status, sku.sku_code, sku.spec_name, sku.image_url AS sku_image, sku.min_order_qty, sku.case_pack_qty, sku.is_whole_case_only, sku.order_step_qty, sku.status AS sku_status')
            ->order('ci.updated_at', 'desc')
            ->select()
            ->toArray();

        $skuIds = array_column($rows, 'sku_id');
        $priceMap = (new PriceEngineService())->resolveSkuPrices($storeId, $skuIds);
        $stockMap = empty($skuIds) ? [] : Db::name('sku_stocks')
            ->where('warehouse_id', $warehouseId)
            ->whereIn('sku_id', $skuIds)
            ->column('available_qty', 'sku_id');

        $items = [];
        $totalQty = 0;
        $checkedQty = 0;
        $checkedAmount = '0.00';
        $priceChangedCount = 0;
        $oosCount = 0;

        foreach ($rows as $row) {
            $skuId = (int) $row['sku_id'];
            $qty = (int) $row['qty'];
            $currentPrice = $priceMap[$skuId]['unit_price'] ?? number_format((float) $row['price_snapshot'], 2, '.', '');
            $priceAtAdd = ((float) $row['price_at_add']) > 0
                ? number_format((float) $row['price_at_add'], 2, '.', '')
                : number_format((float) $row['price_snapshot'], 2, '.', '');

            $priceChanged = $currentPrice !== $priceAtAdd;
            if ($priceChanged) {
                $priceChangedCount++;
            }

            $avail = (int) ($stockMap[$skuId] ?? 0);
            $isOos = ($avail < $qty || (int) $row['product_status'] !== 1 || (int) $row['sku_status'] !== 1) ? 1 : 0;
            if ($isOos === 1) {
                $oosCount++;
            }

            $subtotal = PriceEngineService::mulAmount($currentPrice, $qty);
            $totalQty += $qty;
            if ((int) $row['is_checked'] === 1) {
                $checkedQty += $qty;
                $checkedAmount = function_exists('bcadd') ? bcadd($checkedAmount, $subtotal, 2) : number_format((float) $checkedAmount + (float) $subtotal, 2, '.', '');
            }

            $items[] = [
                'id'                 => (int) $row['id'],
                'item_version'       => (int) ($row['item_version'] ?? 1),
                'store_id'           => $storeId,
                'product_id'         => (int) $row['product_id'],
                'sku_id'             => $skuId,
                'product_name'       => (string) $row['product_name'],
                'sku_code'           => (string) $row['sku_code'],
                'spec_name'          => (string) $row['spec_name'],
                'sku_name'           => (string) $row['spec_name'],
                'spec_text'          => (string) $row['spec_name'],
                'image'              => (string) ($row['sku_image'] ?: $row['main_image']),
                'cover_image'        => (string) ($row['sku_image'] ?: $row['main_image']),
                'qty'                => $qty,
                'price_at_add'       => $priceAtAdd,
                'unit_price'         => $currentPrice,
                'current_unit_price' => $currentPrice,
                'retail_price'       => number_format((float) ($row['retail_price'] ?? 0), 2, '.', ''),
                'price_changed'      => $priceChanged ? 1 : 0,
                'price_diff'         => number_format((float) $currentPrice - (float) $priceAtAdd, 2, '.', ''),
                'price_source'       => $priceMap[$skuId]['price_source'] ?? 'HQ_UNIFIED',
                'subtotal_amount'    => $subtotal,
                'min_order_qty'      => (int) $row['min_order_qty'],
                'case_pack_qty'      => (int) $row['case_pack_qty'],
                'is_whole_case_only' => (int) $row['is_whole_case_only'],
                'order_step_qty'     => (int) $row['order_step_qty'],
                'available_qty'      => $avail,
                'is_out_of_stock'    => $isOos,
                'is_checked'         => (int) $row['is_checked'],
                'checked'            => ((int) $row['is_checked']) === 1,
                'source_type'        => (string) $row['source_type'],
                'updated_at'         => (string) $row['updated_at'],
            ];
        }

        // 检查是否存在可一键恢复的过期归档批次
        $latestExpireBatch = (string) Db::name('cart_items')
            ->where('store_id', $storeId)
            ->where('status', 0)
            ->where('expire_batch_no', '<>', '')
            ->order('expired_at', 'desc')
            ->value('expire_batch_no', '');

        $payload = [
            'store_id'             => $storeId,
            'store_name'           => (string) $store['name'],
            'warehouse_id'         => $warehouseId,
            'cart_version'         => (int) $cartMeta['cart_version'],
            'version'              => (int) $cartMeta['cart_version'],
            'expires_at'           => (string) $cartMeta['expires_at'],
            'active_editor'        => [
                'terminal' => (string) $cartMeta['active_editor_terminal'],
                'name'     => (string) $cartMeta['active_editor_name'],
                'at'       => (string) $cartMeta['last_active_at'],
            ],
            'items'                => $items,
            'total_sku_count'      => count($items),
            'total_qty'            => $totalQty,
            'checked_qty'          => $checkedQty,
            'checked_amount'       => $checkedAmount,
            'total_amount'         => $checkedAmount,
            'price_changed_count'  => $priceChangedCount,
            'out_of_stock_count'   => $oosCount,
            'has_out_of_stock'     => $oosCount > 0,
            'recoverable_batch_no' => $latestExpireBatch,
            'synced_at'            => date('Y-m-d H:i:s'),
        ];

        Cache::store('redis')->set($cacheKey, $payload, 600);
        return $payload;
    }

    /**
     * 断网重连版本比对接口：客户端版本落后则直接下发最新全量购物车
     */
    public function syncCheck(int $storeId, int $clientVersion): array
    {
        $cartMeta = $this->ensureStoreCartMeta($storeId);
        $serverVersion = (int) $cartMeta['cart_version'];

        if ($clientVersion === $serverVersion) {
            return [
                'store_id'       => $storeId,
                'need_full_sync' => false,
                'cart_version'   => $serverVersion,
            ];
        }

        return [
            'store_id'       => $storeId,
            'need_full_sync' => true,
            'cart_version'   => $serverVersion,
            'cart'           => $this->getCart($storeId, true),
        ];
    }

    /**
     * 批量加入购物车（支持一次传 1~50 个 SKU，带门店写锁 + 乐观锁 + 逐项库存与规则校验）
     * @param array<int, array{sku_id:int, qty:int}> $entries
     */
    public function batchAddItems(int $storeId, array $entries, ?int $expectedVersion = null): array
    {
        if (empty($entries) || count($entries) > 50) {
            throw new BusinessException(ErrorCode::VALIDATION_FAILED, '批量加购数量须在 1~50 条之间');
        }

        return $this->withStoreLock($storeId, function () use ($storeId, $entries, $expectedVersion): array {
            $store = $this->requireActiveStore($storeId, Context::terminal() === 'MINIAPP');
            $warehouseId = max(1, (int) $store['default_warehouse_id']);
            $sourceType = Context::terminal() === 'H5' ? 'HQ_H5' : 'STORE_MINIAPP';
            $priceEngine = new PriceEngineService();
            $now = date('Y-m-d H:i:s');

            $succeeded = [];
            $failed = [];

            Db::transaction(function () use ($storeId, $warehouseId, $entries, $expectedVersion, $sourceType, $priceEngine, $now, &$succeeded, &$failed): void {
                $newVersion = $this->lockAndBumpCartVersion($storeId, $expectedVersion);

                $skuIds = array_values(array_unique(array_map(static fn (array $e): int => (int) ($e['sku_id'] ?? 0), $entries)));
                $skus = Db::name('product_skus')
                    ->alias('sku')
                    ->join('products p', 'p.id = sku.product_id')
                    ->whereIn('sku.id', $skuIds)
                    ->whereNull('sku.deleted_at')
                    ->whereNull('p.deleted_at')
                    ->where('sku.status', 1)
                    ->where('p.status', 1)
                    ->column('sku.*, p.name AS product_name', 'sku.id');

                $priceMap = $priceEngine->resolveSkuPrices($storeId, $skuIds);
                $stockMap = Db::name('sku_stocks')->where('warehouse_id', $warehouseId)->whereIn('sku_id', $skuIds)->column('available_qty', 'sku_id');

                foreach ($entries as $entry) {
                    $skuId = (int) ($entry['sku_id'] ?? 0);
                    $addQty = (int) ($entry['qty'] ?? 0);

                    if ($skuId <= 0 || $addQty <= 0 || !isset($skus[$skuId])) {
                        $failed[] = ['sku_id' => $skuId, 'reason' => '商品SKU不存在或已下架'];
                        continue;
                    }

                    $sku = $skus[$skuId];
                    $existing = Db::name('cart_items')
                        ->where('store_id', $storeId)
                        ->where('sku_id', $skuId)
                        ->where('status', 1)
                        ->lock(true)
                        ->find();

                    $beforeQty = $existing ? (int) $existing['qty'] : 0;
                    $targetQty = $beforeQty + $addQty;

                    try {
                        $priceEngine->validatePurchaseRule($sku, $targetQty);
                    } catch (BusinessException $e) {
                        $failed[] = ['sku_id' => $skuId, 'reason' => $e->getMessage()];
                        continue;
                    }

                    $avail = (int) ($stockMap[$skuId] ?? 0);
                    if ($avail < $targetQty) {
                        $failed[] = [
                            'sku_id'        => $skuId,
                            'reason'        => "库存不足(可售 {$avail}，目标 {$targetQty})",
                            'available_qty' => $avail,
                        ];
                        continue;
                    }

                    $unitPrice = $priceMap[$skuId]['unit_price'] ?? number_format((float) $sku['wholesale_price'], 2, '.', '');

                    if ($existing) {
                        Db::name('cart_items')->where('id', (int) $existing['id'])->update([
                            'qty'             => $targetQty,
                            'item_version'    => (int) ($existing['item_version'] ?? 1) + 1,
                            'price_snapshot'  => $unitPrice,
                            'updated_by_type' => Context::actorType(),
                            'updated_by_id'   => Context::actorId(),
                            'updated_at'      => $now,
                        ]);
                    } else {
                        Db::name('cart_items')->insert([
                            'store_id'        => $storeId,
                            'product_id'      => (int) $sku['product_id'],
                            'sku_id'          => $skuId,
                            'qty'             => $targetQty,
                            'item_version'    => 1,
                            'price_snapshot'  => $unitPrice,
                            'price_at_add'    => $unitPrice,
                            'source_type'     => $sourceType,
                            'is_checked'      => 1,
                            'created_by_type' => Context::actorType(),
                            'created_by_id'   => Context::actorId(),
                            'updated_by_type' => Context::actorType(),
                            'updated_by_id'   => Context::actorId(),
                            'status'          => 1,
                            'created_at'      => $now,
                            'updated_at'      => $now,
                        ]);
                    }

                    $this->writeChangeLog($storeId, 0, $skuId, $existing ? 'INC' : 'ADD', $beforeQty, $targetQty, $newVersion, '批量加入/累加购物车');
                    $succeeded[] = ['sku_id' => $skuId, 'qty' => $targetQty, 'unit_price' => $unitPrice];
                }
            });

            $cart = $this->refreshAndBroadcast($storeId, 'cart.batch_updated');
            return [
                'cart'            => $cart,
                'succeeded_count' => count($succeeded),
                'failed_count'    => count($failed),
                'succeeded'       => $succeeded,
                'failed'          => $failed,
            ];
        });
    }

    /**
     * 修改数量（强制校验 expected_version 乐观锁，冲突时直接携带最新快照返回）
     */
    public function updateItemQty(int $storeId, int $cartItemId, int $qty, int $expectedVersion, ?int $isChecked = null): array
    {
        return $this->withStoreLock($storeId, function () use ($storeId, $cartItemId, $qty, $expectedVersion, $isChecked): array {
            $store = $this->requireActiveStore($storeId, Context::terminal() === 'MINIAPP');
            $warehouseId = max(1, (int) $store['default_warehouse_id']);

            Db::transaction(function () use ($storeId, $warehouseId, $cartItemId, $qty, $expectedVersion, $isChecked): void {
                $newVersion = $this->lockAndBumpCartVersion($storeId, $expectedVersion);

                $item = Db::name('cart_items')
                    ->where('id', $cartItemId)
                    ->where('store_id', $storeId)
                    ->where('status', 1)
                    ->lock(true)
                    ->find();
                if (!$item) {
                    throw new BusinessException(ErrorCode::NOT_FOUND, '购物车商品不存在或已被他人移除');
                }

                $sku = Db::name('product_skus')->where('id', (int) $item['sku_id'])->find();
                $priceEngine = new PriceEngineService();
                $priceEngine->validatePurchaseRule((array) $sku, $qty);

                $avail = (int) Db::name('sku_stocks')->where('warehouse_id', $warehouseId)->where('sku_id', (int) $item['sku_id'])->value('available_qty', 0);
                if ($avail < $qty) {
                    throw new BusinessException(ErrorCode::STOCK_INSUFFICIENT, "库存不足(当前可售 {$avail}，请求 {$qty})");
                }

                $priceMap = $priceEngine->resolveSkuPrices($storeId, [(int) $item['sku_id']]);
                $unitPrice = $priceMap[(int) $item['sku_id']]['unit_price'] ?? number_format((float) $item['price_snapshot'], 2, '.', '');

                $update = [
                    'qty'             => $qty,
                    'item_version'    => (int) ($item['item_version'] ?? 1) + 1,
                    'price_snapshot'  => $unitPrice,
                    'updated_by_type' => Context::actorType(),
                    'updated_by_id'   => Context::actorId(),
                    'updated_at'      => date('Y-m-d H:i:s'),
                ];
                if ($isChecked !== null) {
                    $update['is_checked'] = $isChecked === 1 ? 1 : 0;
                }

                Db::name('cart_items')->where('id', $cartItemId)->update($update);
                $this->writeChangeLog($storeId, 0, (int) $item['sku_id'], $qty >= (int) $item['qty'] ? 'INC' : 'DEC', (int) $item['qty'], $qty, $newVersion, '修改购物车数量');
            });

            return $this->refreshAndBroadcast($storeId, 'cart.updated');
        });
    }

    public function removeItem(int $storeId, int $cartItemId, int $expectedVersion): array
    {
        return $this->withStoreLock($storeId, function () use ($storeId, $cartItemId, $expectedVersion): array {
            $this->requireActiveStore($storeId, Context::terminal() === 'MINIAPP');

            Db::transaction(function () use ($storeId, $cartItemId, $expectedVersion): void {
                $newVersion = $this->lockAndBumpCartVersion($storeId, $expectedVersion);
                $item = Db::name('cart_items')->where('id', $cartItemId)->where('store_id', $storeId)->where('status', 1)->lock(true)->find();
                if (!$item) {
                    throw new BusinessException(ErrorCode::NOT_FOUND, '购物车明细不存在或已被移除');
                }
                Db::name('cart_items')->where('id', $cartItemId)->update([
                    'status'          => 0,
                    'updated_by_type' => Context::actorType(),
                    'updated_by_id'   => Context::actorId(),
                    'updated_at'      => date('Y-m-d H:i:s'),
                ]);
                $this->writeChangeLog($storeId, 0, (int) $item['sku_id'], 'REMOVE', (int) $item['qty'], 0, $newVersion, '移除购物车商品');
            });

            return $this->refreshAndBroadcast($storeId, 'cart.updated');
        });
    }

    /**
     * 定时归档超时未操作购物车（保留 expire_batch_no 支持异常恢复）
     */
    public function expireStaleCarts(): int
    {
        $now = date('Y-m-d H:i:s');
        $staleStores = Db::name('store_carts')
            ->where('status', 'ACTIVE')
            ->where('expires_at', '<=', $now)
            ->select()
            ->toArray();

        $archivedCount = 0;
        foreach ($staleStores as $sc) {
            $storeId = (int) $sc['store_id'];
            $batchNo = 'EXP_' . date('YmdHis') . '_' . $storeId;

            Db::transaction(static function () use ($storeId, $batchNo, $now): void {
                Db::name('cart_items')
                    ->where('store_id', $storeId)
                    ->where('status', 1)
                    ->update([
                        'status'          => 0,
                        'expire_batch_no' => $batchNo,
                        'expired_at'      => $now,
                        'updated_at'      => $now,
                    ]);

                Db::name('store_carts')->where('store_id', $storeId)->update([
                    'status'       => 'EXPIRED',
                    'cart_version' => Db::raw('cart_version + 1'),
                    'updated_at'   => $now,
                ]);
            });

            Cache::store('redis')->delete(self::CACHE_PREFIX . $storeId);
            CartSyncServer::publishToStore($storeId, 'cart.expired', ['store_id' => $storeId, 'recoverable_batch_no' => $batchNo]);
            $archivedCount++;
        }

        return $archivedCount;
    }

    /**
     * 一键恢复最近过期归档的购物车商品（恢复时自动按最新实时价格与库存校验）
     */
    public function recoverExpiredCart(int $storeId, string $batchNo): array
    {
        $rows = Db::name('cart_items')
            ->where('store_id', $storeId)
            ->where('status', 0)
            ->where('expire_batch_no', $batchNo)
            ->select()
            ->toArray();

        if (empty($rows)) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '未找到可恢复的过期购物车批次');
        }

        $entries = array_map(static fn (array $r): array => [
            'sku_id' => (int) $r['sku_id'],
            'qty'    => (int) $r['qty'],
        ], $rows);

        return $this->batchAddItems($storeId, $entries, null);
    }

    public function listLogs(int $storeId, int $pickingListId = 0, int $limit = 50): array
    {
        $q = Db::name('picking_change_logs')->where('store_id', $storeId);
        if ($pickingListId > 0) {
            $q->where('picking_list_id', $pickingListId);
        }
        return $q->order('id', 'desc')->limit(min(100, $limit))->select()->toArray();
    }

    /**
     * 门店级 Redis 写锁封装，防止并发写冲突
     */
    private function withStoreLock(int $storeId, callable $callback): array
    {
        $lockKey = self::LOCK_PREFIX . $storeId;
        /** @var \Redis $redis */
        $redis = Cache::store('redis')->handler();
        if (!$redis->set($lockKey, Context::requestId(), ['nx', 'ex' => 5])) {
            throw new BusinessException(ErrorCode::PICKING_VERSION_CONFLICT, '当前门店购物车正被他人修改，请稍后重试', null, 409);
        }

        try {
            return $callback();
        } finally {
            $redis->del($lockKey);
        }
    }

    private function lockAndBumpCartVersion(int $storeId, ?int $expectedVersion): int
    {
        $this->ensureStoreCartMeta($storeId);
        $meta = Db::name('store_carts')->where('store_id', $storeId)->lock(true)->find();
        $currentVersion = (int) $meta['cart_version'];

        if ($expectedVersion !== null && $expectedVersion > 0 && $currentVersion !== $expectedVersion) {
            // 乐观锁冲突：把服务端最新快照一并返回给前端，前端无缝覆盖并提示协作者姓名
            throw new BusinessException(
                ErrorCode::PICKING_VERSION_CONFLICT,
                sprintf('购物车已被 %s(%s) 更新，请确认最新数量后重试', $meta['active_editor_name'] ?: '其他成员', $meta['active_editor_terminal']),
                ['latest_cart' => $this->getCart($storeId, true)],
                409
            );
        }

        $newVersion = $currentVersion + 1;
        $now = date('Y-m-d H:i:s');
        Db::name('store_carts')->where('store_id', $storeId)->update([
            'cart_version'           => $newVersion,
            'status'                 => 'ACTIVE',
            'active_editor_terminal' => Context::terminal(),
            'active_editor_type'     => Context::actorType(),
            'active_editor_id'       => Context::actorId(),
            'active_editor_name'     => Context::actorName(),
            'last_active_at'         => $now,
            'expires_at'             => date('Y-m-d H:i:s', time() + self::DEFAULT_EXPIRE_HOURS * 3600),
            'updated_at'             => $now,
        ]);

        return $newVersion;
    }

    private function ensureStoreCartMeta(int $storeId): array
    {
        $meta = Db::name('store_carts')->where('store_id', $storeId)->find();
        if ($meta) {
            return (array) $meta;
        }
        $now = date('Y-m-d H:i:s');
        $expiresAt = date('Y-m-d H:i:s', time() + self::DEFAULT_EXPIRE_HOURS * 3600);
        Db::name('store_carts')->insert([
            'store_id'       => $storeId,
            'cart_version'   => 1,
            'status'         => 'ACTIVE',
            'last_active_at' => $now,
            'expires_at'     => $expiresAt,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);
        return (array) Db::name('store_carts')->where('store_id', $storeId)->find();
    }

    private function refreshAndBroadcast(int $storeId, string $event): array
    {
        $cart = $this->getCart($storeId, true);
        CartSyncServer::publishToStore($storeId, $event, [
            'store_id'            => $storeId,
            'cart_version'        => $cart['cart_version'],
            'total_sku_count'     => $cart['total_sku_count'],
            'total_qty'           => $cart['total_qty'],
            'checked_amount'      => $cart['checked_amount'],
            'price_changed_count' => $cart['price_changed_count'],
            'out_of_stock_count'  => $cart['out_of_stock_count'],
            'operator_terminal'   => Context::terminal(),
            'operator_name'       => Context::actorName(),
        ]);
        return $cart;
    }

    private function requireActiveStore(int $storeId, bool $checkWholesale): array
    {
        $store = Db::name('stores')->where('id', $storeId)->whereNull('deleted_at')->find();
        if (!$store || (int) $store['status'] !== 1) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '门店不存在或已停用');
        }
        if ($checkWholesale && ((int) $store['audit_status'] !== 1 || (int) $store['can_view_wholesale'] !== 1)) {
            throw new BusinessException(ErrorCode::STORE_NOT_AUDITED, null, null, 403);
        }
        return (array) $store;
    }

    private function writeChangeLog(int $storeId, int $pickingId, int $skuId, string $action, int $beforeQty, int $afterQty, int $version, string $remark): void
    {
        Db::name('picking_change_logs')->insert([
            'store_id'          => $storeId,
            'picking_list_id'   => $pickingId,
            'sku_id'            => $skuId,
            'related_sku_id'    => 0,
            'action_type'       => $action,
            'before_qty'        => $beforeQty,
            'after_qty'         => $afterQty,
            'list_version'      => $version,
            'operator_terminal' => Context::terminal(),
            'operator_type'     => Context::actorType(),
            'operator_id'       => Context::actorId(),
            'operator_name'     => Context::actorName(),
            'remark'            => $remark,
            'created_at'        => date('Y-m-d H:i:s'),
        ]);
    }
}
