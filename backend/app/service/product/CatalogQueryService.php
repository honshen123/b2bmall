<?php

declare(strict_types=1);

namespace app\service\product;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use think\facade\Db;

/**
 * 小程序端 & H5 配货端商品目录查询服务
 * 强制根据门店审核状态过滤批发价：
 * - 未审核/未开批发权限：严禁下发 wholesale_price 与门店协议价，仅返回 retail_price
 * - 已审核通过门店：下发门店独立协议价 > 总部统一批发价，并附带分仓实时可售库存与起订/整箱规则
 */
final class CatalogQueryService
{
    public function listForStore(int $storeId, array $filters, int $page, int $pageSize, bool $forceWholesale = false): array
    {
        $storeContext = $this->resolveStorePricingContext($storeId, $forceWholesale);
        $canViewWholesale = $storeContext['can_view_wholesale'];
        $warehouseId = $storeContext['warehouse_id'];

        $query = Db::name('products')
            ->whereNull('deleted_at')
            ->where('status', 1);

        if (!empty($filters['category_id'])) {
            $query->where('category_id', (int) $filters['category_id']);
        }
        if (!empty($filters['keyword'])) {
            $kw = '%' . trim((string) $filters['keyword']) . '%';
            $matchedProductIds = Db::name('product_skus')
                ->whereNull('deleted_at')
                ->where(static function ($q) use ($kw): void {
                    $q->whereLike('sku_code', $kw)->whereOrLike('barcode', $kw)->whereOrLike('spec_name', $kw);
                })
                ->column('product_id');

            $query->where(static function ($q) use ($kw, $matchedProductIds): void {
                $q->whereLike('name', $kw)->whereOrLike('spu_code', $kw);
                if (!empty($matchedProductIds)) {
                    $q->whereOrIn('id', $matchedProductIds);
                }
            });
        }

        $total = (int) (clone $query)->count();
        $products = $query
            ->field('id,category_id,spu_code,name,subtitle,main_image,unit,sales_count')
            ->order('sort', 'asc')
            ->order('id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        if (empty($products)) {
            return [
                'list'               => [],
                'total'              => 0,
                'price_visible_mode' => $canViewWholesale ? 'WHOLESALE' : 'RETAIL_ONLY',
            ];
        }

        $productIds = array_column($products, 'id');
        $skus = Db::name('product_skus')
            ->whereIn('product_id', $productIds)
            ->whereNull('deleted_at')
            ->where('status', 1)
            ->select()
            ->toArray();

        $skuIds = array_column($skus, 'id');
        $priceMap = $canViewWholesale
            ? (new PriceEngineService())->resolveSkuPrices($storeId, $skuIds)
            : [];

        $stockMap = $this->loadStockMap($warehouseId, $skuIds);

        $groupedSkus = [];
        foreach ($skus as $sku) {
            $sid = (int) $sku['id'];
            $avail = (int) ($stockMap[$sid] ?? 0);
            $item = [
                'id'                 => $sid,
                'sku_code'           => (string) $sku['sku_code'],
                'barcode'            => (string) $sku['barcode'],
                'spec_name'          => (string) $sku['spec_name'],
                'sku_name'           => (string) $sku['spec_name'],
                'spec_text'          => (string) $sku['spec_name'],
                'image_url'          => (string) $sku['image_url'],
                'retail_price'       => number_format((float) $sku['retail_price'], 2, '.', ''),
                'min_order_qty'      => (int) $sku['min_order_qty'],
                'case_pack_qty'      => (int) $sku['case_pack_qty'],
                'is_whole_case_only' => (int) $sku['is_whole_case_only'],
                'order_step_qty'     => (int) $sku['order_step_qty'],
                'available_qty'      => $avail,
                'is_out_of_stock'    => $avail < (int) $sku['min_order_qty'] ? 1 : 0,
            ];

            if ($canViewWholesale && isset($priceMap[$sid])) {
                $item['wholesale_price'] = $priceMap[$sid]['unit_price'];
                $item['final_price'] = $priceMap[$sid]['unit_price'];
                $item['price_source'] = $priceMap[$sid]['price_source'];
            } else {
                $item['wholesale_price'] = null;
                $item['final_price'] = $item['retail_price'];
                $item['price_source'] = 'RETAIL_ONLY';
            }

            $groupedSkus[(int) $sku['product_id']][] = $item;
        }

        foreach ($products as &$p) {
            $pSkus = $groupedSkus[(int) $p['id']] ?? [];
            $first = $pSkus[0] ?? null;
            $p['cover_image'] = (string) ($p['main_image'] ?? '');
            $p['retail_price'] = $first ? $first['retail_price'] : '0.00';
            $p['wholesale_price'] = $first ? $first['wholesale_price'] : null;
            $p['final_price'] = $first ? $first['final_price'] : '0.00';
            $p['price_source'] = $first ? $first['price_source'] : 'RETAIL_ONLY';
            $p['total_available_qty'] = array_sum(array_column($pSkus, 'available_qty'));
            $p['min_order_qty'] = $first ? $first['min_order_qty'] : 1;
            $p['case_pack_qty'] = $first ? $first['case_pack_qty'] : 1;
            $p['is_whole_case_only'] = $first ? $first['is_whole_case_only'] : 0;
            $p['skus'] = $pSkus;
        }
        unset($p);

        return [
            'list'               => $products,
            'total'              => $total,
            'price_visible_mode' => $canViewWholesale ? 'WHOLESALE' : 'RETAIL_ONLY',
            'warehouse_id'       => $warehouseId,
        ];
    }

    public function detailForStore(int $storeId, int $productId, bool $forceWholesale = false): array
    {
        $product = Db::name('products')
            ->where('id', $productId)
            ->whereNull('deleted_at')
            ->where('status', 1)
            ->find();

        if (!$product) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '商品不存在或已下架');
        }

        $storeContext = $this->resolveStorePricingContext($storeId, $forceWholesale);
        $canViewWholesale = $storeContext['can_view_wholesale'];
        $warehouseId = $storeContext['warehouse_id'];

        $skus = Db::name('product_skus')
            ->where('product_id', $productId)
            ->whereNull('deleted_at')
            ->where('status', 1)
            ->select()
            ->toArray();

        $skuIds = array_column($skus, 'id');
        $priceMap = $canViewWholesale
            ? (new PriceEngineService())->resolveSkuPrices($storeId, $skuIds)
            : [];
        $stockMap = $this->loadStockMap($warehouseId, $skuIds);

        $formattedSkus = [];
        foreach ($skus as $sku) {
            $sid = (int) $sku['id'];
            $avail = (int) ($stockMap[$sid] ?? 0);
            $row = [
                'id'                 => $sid,
                'sku_code'           => (string) $sku['sku_code'],
                'barcode'            => (string) $sku['barcode'],
                'spec_name'          => (string) $sku['spec_name'],
                'sku_name'           => (string) $sku['spec_name'],
                'spec_text'          => (string) $sku['spec_name'],
                'image_url'          => (string) $sku['image_url'],
                'retail_price'       => number_format((float) $sku['retail_price'], 2, '.', ''),
                'min_order_qty'      => (int) $sku['min_order_qty'],
                'case_pack_qty'      => (int) $sku['case_pack_qty'],
                'is_whole_case_only' => (int) $sku['is_whole_case_only'],
                'order_step_qty'     => (int) $sku['order_step_qty'],
                'available_qty'      => $avail,
                'is_out_of_stock'    => $avail < (int) $sku['min_order_qty'] ? 1 : 0,
            ];
            if ($canViewWholesale && isset($priceMap[$sid])) {
                $row['wholesale_price'] = $priceMap[$sid]['unit_price'];
                $row['final_price'] = $priceMap[$sid]['unit_price'];
                $row['price_source'] = $priceMap[$sid]['price_source'];
            } else {
                $row['wholesale_price'] = null;
                $row['final_price'] = $row['retail_price'];
                $row['price_source'] = 'RETAIL_ONLY';
            }
            $formattedSkus[] = $row;
        }

        $firstSku = $formattedSkus[0] ?? null;
        $product['cover_image'] = (string) ($product['main_image'] ?? '');
        return array_merge($product, [
            'product'             => $product,
            'skus'                => $formattedSkus,
            'retail_price'        => $firstSku ? $firstSku['retail_price'] : '0.00',
            'wholesale_price'     => $firstSku ? $firstSku['wholesale_price'] : null,
            'final_price'         => $firstSku ? $firstSku['final_price'] : '0.00',
            'price_source'        => $firstSku ? $firstSku['price_source'] : 'RETAIL_ONLY',
            'total_available_qty' => array_sum(array_column($formattedSkus, 'available_qty')),
            'min_order_qty'       => $firstSku ? $firstSku['min_order_qty'] : 1,
            'case_pack_qty'       => $firstSku ? $firstSku['case_pack_qty'] : 1,
            'is_whole_case_only'  => $firstSku ? $firstSku['is_whole_case_only'] : 0,
            'price_visible_mode'  => $canViewWholesale ? 'WHOLESALE' : 'RETAIL_ONLY',
            'warehouse_id'        => $warehouseId,
        ]);
    }

    private function resolveStorePricingContext(int $storeId, bool $forceWholesale): array
    {
        if ($storeId <= 0) {
            return ['can_view_wholesale' => false, 'warehouse_id' => 1];
        }

        $store = Db::name('stores')
            ->field('id,audit_status,can_view_wholesale,status,default_warehouse_id')
            ->where('id', $storeId)
            ->whereNull('deleted_at')
            ->find();

        if (!$store) {
            return ['can_view_wholesale' => false, 'warehouse_id' => 1];
        }

        $canView = $forceWholesale
            || ((int) $store['audit_status'] === 1 && (int) $store['can_view_wholesale'] === 1 && (int) $store['status'] === 1);

        return [
            'can_view_wholesale' => $canView,
            'warehouse_id'       => max(1, (int) $store['default_warehouse_id']),
        ];
    }

    private function loadStockMap(int $warehouseId, array $skuIds): array
    {
        if (empty($skuIds)) {
            return [];
        }
        return Db::name('sku_stocks')
            ->where('warehouse_id', $warehouseId)
            ->whereIn('sku_id', $skuIds)
            ->column('available_qty', 'sku_id');
    }
}
