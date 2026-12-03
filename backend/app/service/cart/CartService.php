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
 * 服务端共享购物车服务（H5 配货端与微信小程序端共用同一数据源）
 * - MySQL (cart_items) 持久化 + Redis 缓存 + Workerman WebSocket 实时广播
 * - 严格按 store_id 隔离，禁止不同门店串数据
 */
final class CartService
{
    private const CACHE_PREFIX = 'cart:store:';

    public function getStoreCart(int $storeId, bool $bypassCache = false): array
    {
        $cacheKey = self::CACHE_PREFIX . $storeId;
        if (!$bypassCache) {
            $cached = Cache::store('redis')->get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $store = $this->requireActiveStore($storeId);
        $warehouseId = max(1, (int) $store['default_warehouse_id']);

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
        $totalAmount = '0.00';
        $checkedAmount = '0.00';

        foreach ($rows as $row) {
            $skuId = (int) $row['sku_id'];
            $qty = (int) $row['qty'];
            $unitPrice = $priceMap[$skuId]['unit_price'] ?? number_format((float) $row['price_snapshot'], 2, '.', '');
            $priceSource = $priceMap[$skuId]['price_source'] ?? 'HQ_UNIFIED';
            $avail = (int) ($stockMap[$skuId] ?? 0);
            $subtotal = PriceEngineService::mulAmount($unitPrice, $qty);
            $isOos = ($avail < $qty || (int) $row['product_status'] !== 1 || (int) $row['sku_status'] !== 1) ? 1 : 0;

            $totalQty += $qty;
            if ((int) $row['is_checked'] === 1) {
                $checkedQty += $qty;
                $checkedAmount = $this->addAmount($checkedAmount, $subtotal);
            }

            $items[] = [
                'id'                 => (int) $row['id'],
                'store_id'           => $storeId,
                'product_id'         => (int) $row['product_id'],
                'sku_id'             => $skuId,
                'product_name'       => (string) $row['product_name'],
                'sku_code'           => (string) $row['sku_code'],
                'spec_name'          => (string) $row['spec_name'],
                'image'              => (string) ($row['sku_image'] ?: $row['main_image']),
                'qty'                => $qty,
                'unit_price'         => $unitPrice,
                'price_source'       => $priceSource,
                'subtotal_amount'    => $subtotal,
                'min_order_qty'      => (int) $row['min_order_qty'],
                'case_pack_qty'      => (int) $row['case_pack_qty'],
                'is_whole_case_only' => (int) $row['is_whole_case_only'],
                'order_step_qty'     => (int) $row['order_step_qty'],
                'available_qty'      => $avail,
                'is_out_of_stock'    => $isOos,
                'is_checked'         => (int) $row['is_checked'],
                'source_type'        => (string) $row['source_type'],
                'updated_at'         => (string) $row['updated_at'],
            ];
        }

        $payload = [
            'store_id'       => $storeId,
            'warehouse_id'   => $warehouseId,
            'items'          => $items,
            'total_sku_count'=> count($items),
            'total_qty'      => $totalQty,
            'checked_qty'    => $checkedQty,
            'total_amount'   => $totalAmount ?? $checkedAmount,
            'checked_amount' => $checkedAmount,
            'synced_at'      => date('Y-m-d H:i:s'),
        ];

        Cache::store('redis')->set($cacheKey, $payload, 600);
        return $payload;
    }

    public function addItem(int $storeId, int $skuId, int $qty, string $sourceType): array
    {
        $store = $this->requireActiveStore($storeId, $sourceType === 'STORE_MINIAPP');
        $warehouseId = max(1, (int) $store['default_warehouse_id']);

        $sku = Db::name('product_skus')
            ->alias('sku')
            ->join('products p', 'p.id = sku.product_id')
            ->where('sku.id', $skuId)
            ->whereNull('sku.deleted_at')
            ->whereNull('p.deleted_at')
            ->where('sku.status', 1)
            ->where('p.status', 1)
            ->field('sku.*')
            ->find();

        if (!$sku) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '商品或SKU已下架');
        }

        $priceEngine = new PriceEngineService();
        $now = date('Y-m-d H:i:s');

        Db::transaction(function () use ($storeId, $warehouseId, $skuId, $qty, $sourceType, $sku, $priceEngine, $now): void {
            $existing = Db::name('cart_items')
                ->where('store_id', $storeId)
                ->where('sku_id', $skuId)
                ->where('status', 1)
                ->lock(true)
                ->find();

            $beforeQty = $existing ? (int) $existing['qty'] : 0;
            $newQty = $beforeQty + $qty;

            $priceEngine->validatePurchaseRule((array) $sku, $newQty);
            $this->assertStockSufficient($warehouseId, $skuId, $newQty, (string) $sku['spec_name']);

            $priceMap = $priceEngine->resolveSkuPrices($storeId, [$skuId]);
            $unitPrice = $priceMap[$skuId]['unit_price'] ?? number_format((float) $sku['wholesale_price'], 2, '.', '');

            if ($existing) {
                Db::name('cart_items')->where('id', (int) $existing['id'])->update([
                    'qty'             => $newQty,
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
                    'qty'             => $newQty,
                    'price_snapshot'  => $unitPrice,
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

            $this->recordChangeLog($storeId, 0, $skuId, 0, $existing ? 'INC' : 'ADD', $beforeQty, $newQty, 1, '购物车添加/累加商品');
        });

        return $this->refreshAndBroadcast($storeId, 'cart.updated');
    }

    public function updateItem(int $storeId, int $cartItemId, int $qty, ?int $isChecked = null): array
    {
        $store = $this->requireActiveStore($storeId, Context::terminal() === 'MINIAPP');
        $warehouseId = max(1, (int) $store['default_warehouse_id']);

        Db::transaction(function () use ($storeId, $warehouseId, $cartItemId, $qty, $isChecked): void {
            $item = Db::name('cart_items')
                ->where('id', $cartItemId)
                ->where('store_id', $storeId)
                ->where('status', 1)
                ->lock(true)
                ->find();

            if (!$item) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '购物车明细不存在');
            }

            $sku = Db::name('product_skus')->where('id', (int) $item['sku_id'])->find();
            if (!$sku) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '商品SKU不存在');
            }

            $priceEngine = new PriceEngineService();
            $priceEngine->validatePurchaseRule((array) $sku, $qty);
            $this->assertStockSufficient($warehouseId, (int) $item['sku_id'], $qty, (string) $sku['spec_name']);

            $priceMap = $priceEngine->resolveSkuPrices($storeId, [(int) $item['sku_id']]);
            $unitPrice = $priceMap[(int) $item['sku_id']]['unit_price'] ?? number_format((float) $item['price_snapshot'], 2, '.', '');

            $beforeQty = (int) $item['qty'];
            $update = [
                'qty'             => $qty,
                'price_snapshot'  => $unitPrice,
                'updated_by_type' => Context::actorType(),
                'updated_by_id'   => Context::actorId(),
                'updated_at'      => date('Y-m-d H:i:s'),
            ];
            if ($isChecked !== null) {
                $update['is_checked'] = $isChecked === 1 ? 1 : 0;
            }

            Db::name('cart_items')->where('id', $cartItemId)->update($update);

            $action = $qty >= $beforeQty ? 'INC' : 'DEC';
            $this->recordChangeLog($storeId, 0, (int) $item['sku_id'], 0, $action, $beforeQty, $qty, 1, '更新购物车数量');
        });

        return $this->refreshAndBroadcast($storeId, 'cart.updated');
    }

    public function removeItem(int $storeId, int $cartItemId): array
    {
        $this->requireActiveStore($storeId, Context::terminal() === 'MINIAPP');

        Db::transaction(function () use ($storeId, $cartItemId): void {
            $item = Db::name('cart_items')
                ->where('id', $cartItemId)
                ->where('store_id', $storeId)
                ->where('status', 1)
                ->lock(true)
                ->find();

            if (!$item) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '购物车明细不存在');
            }

            Db::name('cart_items')->where('id', $cartItemId)->update([
                'status'          => 0,
                'updated_by_type' => Context::actorType(),
                'updated_by_id'   => Context::actorId(),
                'updated_at'      => date('Y-m-d H:i:s'),
            ]);

            $this->recordChangeLog($storeId, 0, (int) $item['sku_id'], 0, 'REMOVE', (int) $item['qty'], 0, 1, '从购物车移除商品');
        });

        return $this->refreshAndBroadcast($storeId, 'cart.updated');
    }

    public function invalidateCache(int $storeId): void
    {
        Cache::store('redis')->delete(self::CACHE_PREFIX . $storeId);
    }

    private function refreshAndBroadcast(int $storeId, string $event): array
    {
        $cart = $this->getStoreCart($storeId, true);
        CartSyncServer::publishToStore($storeId, $event, [
            'store_id'          => $storeId,
            'total_sku_count'   => $cart['total_sku_count'],
            'total_qty'         => $cart['total_qty'],
            'checked_amount'    => $cart['checked_amount'],
            'operator_terminal' => Context::terminal(),
            'operator_name'     => Context::actorName(),
        ]);
        return $cart;
    }

    private function requireActiveStore(int $storeId, bool $checkWholesale = false): array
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

    private function assertStockSufficient(int $warehouseId, int $skuId, int $qty, string $specName): void
    {
        $avail = (int) Db::name('sku_stocks')
            ->where('warehouse_id', $warehouseId)
            ->where('sku_id', $skuId)
            ->value('available_qty', 0);

        if ($avail < $qty) {
            throw new BusinessException(
                ErrorCode::STOCK_INSUFFICIENT,
                "{$specName} 实时可售库存不足(仅剩 {$avail}，需 {$qty})"
            );
        }
    }

    private function recordChangeLog(
        int $storeId,
        int $pickingListId,
        int $skuId,
        int $relatedSkuId,
        string $action,
        int $beforeQty,
        int $afterQty,
        int $version,
        string $remark
    ): void {
        Db::name('picking_change_logs')->insert([
            'store_id'          => $storeId,
            'picking_list_id'   => $pickingListId,
            'sku_id'            => $skuId,
            'related_sku_id'    => $relatedSkuId,
            'action_type'       => $action,
            'before_qty'        => $beforeQty,
            'after_qty'         => $afterQty,
            'list_version'      => $version,
            'operator_terminal' => Context::terminal() ?: 'SYSTEM',
            'operator_type'     => Context::actorType() ?: 'SYSTEM',
            'operator_id'       => Context::actorId(),
            'operator_name'     => Context::actorName(),
            'remark'            => $remark,
            'created_at'        => date('Y-m-d H:i:s'),
        ]);
    }

    private function addAmount(string $a, string $b): string
    {
        if (function_exists('bcadd')) {
            return bcadd($a, $b, 2);
        }
        return number_format((float) $a + (float) $b, 2, '.', '');
    }
}
