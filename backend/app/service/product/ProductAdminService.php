<?php

declare(strict_types=1);

namespace app\service\product;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use think\facade\Db;

/**
 * PC 管理后台商品 SPU、SKU、上下架与 ERP 编码映射管理服务
 */
final class ProductAdminService
{
    public function list(array $filters, int $page, int $pageSize): array
    {
        $query = Db::name('products')
            ->alias('p')
            ->leftJoin('categories c', 'c.id = p.category_id')
            ->whereNull('p.deleted_at');

        if (!empty($filters['category_id'])) {
            $query->where('p.category_id', (int) $filters['category_id']);
        }
        if (isset($filters['status']) && $filters['status'] !== '') {
            $query->where('p.status', (int) $filters['status']);
        }
        if (!empty($filters['keyword'])) {
            $kw = '%' . trim((string) $filters['keyword']) . '%';
            $query->where(static function ($q) use ($kw): void {
                $q->whereLike('p.name', $kw)->whereOrLike('p.spu_code', $kw);
            });
        }

        $total = (int) (clone $query)->count();
        $list = $query
            ->field('p.*, c.name AS category_name')
            ->order('p.sort', 'asc')
            ->order('p.id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        $productIds = array_column($list, 'id');
        $skuMap = [];
        if (!empty($productIds)) {
            $skus = Db::name('product_skus')
                ->whereIn('product_id', $productIds)
                ->whereNull('deleted_at')
                ->select()
                ->toArray();
            foreach ($skus as $sku) {
                $skuMap[(int) $sku['product_id']][] = $sku;
            }
        }

        foreach ($list as &$item) {
            $item['skus'] = $skuMap[(int) $item['id']] ?? [];
        }
        unset($item);

        return ['list' => $list, 'total' => $total];
    }

    public function saveProductWithSkus(array $input, int $productId = 0): array
    {
        $skusInput = (array) ($input['skus'] ?? []);
        if (empty($skusInput)) {
            throw new BusinessException(ErrorCode::VALIDATION_FAILED, '商品至少包含一个SKU');
        }

        $now = date('Y-m-d H:i:s');

        $savedId = Db::transaction(function () use ($input, $skusInput, $productId, $now): int {
            $spuData = [
                'category_id'  => (int) $input['category_id'],
                'spu_code'     => trim((string) $input['spu_code']),
                'name'         => trim((string) $input['name']),
                'subtitle'     => (string) ($input['subtitle'] ?? ''),
                'main_image'   => (string) ($input['main_image'] ?? ''),
                'gallery_json' => isset($input['gallery']) ? json_encode($input['gallery'], JSON_UNESCAPED_SLASHES) : null,
                'detail_html'  => (string) ($input['detail_html'] ?? ''),
                'unit'         => (string) ($input['unit'] ?? '件'),
                'sort'         => (int) ($input['sort'] ?? 0),
                'status'       => (int) ($input['status'] ?? 0),
                'updated_at'   => $now,
            ];

            if ($productId > 0) {
                if (!Db::name('products')->where('id', $productId)->whereNull('deleted_at')->find()) {
                    throw new BusinessException(ErrorCode::NOT_FOUND, '商品不存在');
                }
                Db::name('products')->where('id', $productId)->update($spuData);
                $pid = $productId;
            } else {
                $spuData['created_at'] = $now;
                $pid = (int) Db::name('products')->insertGetId($spuData);
            }

            foreach ($skusInput as $skuRow) {
                $skuId = (int) ($skuRow['id'] ?? 0);
                $skuPayload = [
                    'product_id'         => $pid,
                    'sku_code'           => trim((string) ($skuRow['sku_code'] ?? '')),
                    'barcode'            => trim((string) ($skuRow['barcode'] ?? '')),
                    'spec_name'          => trim((string) ($skuRow['spec_name'] ?? '默认规格')),
                    'spec_json'          => isset($skuRow['spec_json']) ? json_encode($skuRow['spec_json'], JSON_UNESCAPED_UNICODE) : null,
                    'image_url'          => (string) ($skuRow['image_url'] ?? ''),
                    'retail_price'       => number_format((float) ($skuRow['retail_price'] ?? 0), 2, '.', ''),
                    'wholesale_price'    => number_format((float) ($skuRow['wholesale_price'] ?? 0), 2, '.', ''),
                    'cost_price'         => number_format((float) ($skuRow['cost_price'] ?? 0), 2, '.', ''),
                    'min_order_qty'      => max(1, (int) ($skuRow['min_order_qty'] ?? 1)),
                    'case_pack_qty'      => max(1, (int) ($skuRow['case_pack_qty'] ?? 1)),
                    'is_whole_case_only' => (int) ($skuRow['is_whole_case_only'] ?? 0),
                    'order_step_qty'     => max(1, (int) ($skuRow['order_step_qty'] ?? 1)),
                    'stock_warn_qty'     => max(0, (int) ($skuRow['stock_warn_qty'] ?? 10)),
                    'weight_gram'        => max(0, (int) ($skuRow['weight_gram'] ?? 0)),
                    'status'             => (int) ($skuRow['status'] ?? 1),
                    'updated_at'         => $now,
                ];

                if ($skuPayload['sku_code'] === '') {
                    throw new BusinessException(ErrorCode::VALIDATION_FAILED, 'SKU编码不能为空');
                }

                if ($skuId > 0) {
                    Db::name('product_skus')->where('id', $skuId)->where('product_id', $pid)->update($skuPayload);
                } else {
                    $skuPayload['created_at'] = $now;
                    $newSkuId = (int) Db::name('product_skus')->insertGetId($skuPayload);
                    // 自动为主仓初始化库存行（强库存校验默认 0，严禁超卖）
                    Db::name('sku_stocks')->insert([
                        'warehouse_id'  => 1,
                        'sku_id'        => $newSkuId,
                        'erp_stock_qty' => 0,
                        'reserved_qty'  => 0,
                        'confirmed_qty' => 0,
                        'available_qty' => 0,
                        'allow_oversell'=> 0,
                        'version'       => 1,
                        'created_at'    => $now,
                        'updated_at'    => $now,
                    ]);
                }
            }

            return $pid;
        });

        return $this->detail($savedId);
    }

    public function detail(int $productId): array
    {
        $product = Db::name('products')->where('id', $productId)->whereNull('deleted_at')->find();
        if (!$product) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '商品不存在');
        }
        $skus = Db::name('product_skus')
            ->where('product_id', $productId)
            ->whereNull('deleted_at')
            ->select()
            ->toArray();

        $product['skus'] = $skus;
        return (array) $product;
    }

    public function toggleStatus(int $productId, int $status): void
    {
        $updated = Db::name('products')
            ->where('id', $productId)
            ->whereNull('deleted_at')
            ->update(['status' => $status === 1 ? 1 : 0, 'updated_at' => date('Y-m-d H:i:s')]);

        if ($updated === 0) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '商品不存在');
        }
    }

    /**
     * 商品安全归档（严禁物理删除已产生业务关联的商品，存在进行中订单时阻止归档）
     */
    public function archive(int $productId): array
    {
        $product = Db::name('products')->where('id', $productId)->whereNull('deleted_at')->find();
        if (!$product) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '商品不存在或已归档');
        }

        $activeOrderCount = (int) Db::name('order_items')
            ->alias('oi')
            ->join('orders o', 'o.id = oi.order_id')
            ->where('oi.product_id', $productId)
            ->whereIn('o.status', ['PENDING_PAY', 'PENDING_SHIP', 'PAID_PENDING_SHIP', 'PARTIAL_SHIPPED'])
            ->count();
        if ($activeOrderCount > 0) {
            throw new BusinessException(
                ErrorCode::BAD_REQUEST,
                "该商品存在 {$activeOrderCount} 条进行中订单明细，禁止归档，请先下架并待订单履约完成"
            );
        }

        $now = date('Y-m-d H:i:s');
        Db::transaction(static function () use ($productId, $now): void {
            Db::name('products')->where('id', $productId)->update([
                'status'     => 0,
                'deleted_at' => $now,
                'updated_at' => $now,
            ]);
            Db::name('product_skus')->where('product_id', $productId)->update([
                'status'     => 0,
                'updated_at' => $now,
            ]);
            $skuIds = Db::name('product_skus')->where('product_id', $productId)->column('id');
            if (!empty($skuIds)) {
                Db::name('cart_items')->whereIn('sku_id', $skuIds)->delete();
            }
        });

        return ['id' => $productId, 'archived' => true, 'deleted_at' => $now];
    }

    /**
     * SKU 基础资料列表（与聚水潭 ERP SKU 映射解耦独立维护）
     */
    public function listSkus(array $filters, int $page, int $pageSize): array
    {
        $query = Db::name('product_skus')
            ->alias('sku')
            ->join('products p', 'p.id = sku.product_id')
            ->whereNull('p.deleted_at');

        if (!empty($filters['keyword'])) {
            $kw = '%' . trim((string) $filters['keyword']) . '%';
            $query->where(static function ($q) use ($kw): void {
                $q->whereLike('sku.sku_code', $kw)
                    ->whereOrLike('sku.spec_name', $kw)
                    ->whereOrLike('sku.barcode', $kw)
                    ->whereOrLike('p.name', $kw)
                    ->whereOrLike('p.spu_code', $kw);
            });
        }
        if (isset($filters['status']) && $filters['status'] !== '') {
            $query->where('sku.status', (int) $filters['status']);
        }

        $total = (int) (clone $query)->count();
        $list = $query
            ->field('sku.*, p.name AS product_name, p.spu_code')
            ->order('sku.id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return ['list' => $list, 'total' => $total];
    }

    /**
     * 编辑 SKU 基础资料（规格名、条码、批发价/零售价、起订量、箱规、启停状态）
     */
    /**
     * 新增 SKU 基础资料（校验所属商品未归档、SKU 编码与条码全局唯一）
     */
    public function createSku(array $input): array
    {
        $productId = (int) ($input['product_id'] ?? 0);
        $skuCode = trim((string) ($input['sku_code'] ?? ''));
        $specName = trim((string) ($input['spec_name'] ?? ''));
        $barcode = trim((string) ($input['barcode'] ?? ''));

        if ($productId <= 0 || $skuCode === '') {
            throw new BusinessException(ErrorCode::VALIDATION_FAILED, '所属商品 ID 与 SKU 编码不能为空');
        }
        $product = Db::name('products')->where('id', $productId)->find();
        if (!$product) {
            throw new BusinessException(ErrorCode::NOT_FOUND, "所属商品(#{$productId})不存在");
        }
        if (!empty($product['deleted_at'])) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '所属商品已归档，禁止新增 SKU');
        }
        if (Db::name('product_skus')->where('sku_code', $skuCode)->find()) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, "SKU 编码 {$skuCode} 已存在，禁止重复创建");
        }
        if ($barcode !== '' && Db::name('product_skus')->where('barcode', $barcode)->find()) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, "商品条码 {$barcode} 已被其他 SKU 使用");
        }

        $now = date('Y-m-d H:i:s');
        $id = (int) Db::name('product_skus')->insertGetId([
            'product_id'      => $productId,
            'sku_code'        => $skuCode,
            'name'            => trim((string) ($input['name'] ?? ($product['name'] . ' ' . $specName))),
            'spec_name'       => $specName,
            'barcode'         => $barcode !== '' ? $barcode : null,
            'wholesale_price' => number_format(max(0, (float) ($input['wholesale_price'] ?? 0)), 2, '.', ''),
            'retail_price'    => number_format(max(0, (float) ($input['retail_price'] ?? 0)), 2, '.', ''),
            'min_order_qty'   => max(1, (int) ($input['min_order_qty'] ?? 1)),
            'case_pack_qty'   => max(1, (int) ($input['case_pack_qty'] ?? 1)),
            'stock_warn_qty'  => max(0, (int) ($input['stock_warn_qty'] ?? 10)),
            'status'          => isset($input['status']) ? ((int) $input['status'] === 1 ? 1 : 0) : 1,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);

        return (array) Db::name('product_skus')->where('id', $id)->find();
    }

    /**
     * 编辑 SKU 基础资料（禁止修改已归档商品的 SKU，校验 sku_code 与条码唯一性）
     */
    public function updateSku(int $skuId, array $input): array
    {
        $sku = Db::name('product_skus')->where('id', $skuId)->find();
        if (!$sku) {
            throw new BusinessException(ErrorCode::NOT_FOUND, 'SKU 不存在');
        }
        $product = Db::name('products')->where('id', (int) $sku['product_id'])->find();
        if (!$product || !empty($product['deleted_at'])) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '所属商品已归档，禁止继续修改其 SKU 资料');
        }

        $now = date('Y-m-d H:i:s');
        $update = ['updated_at' => $now];
        if (array_key_exists('sku_code', $input)) {
            $newCode = trim((string) $input['sku_code']);
            if ($newCode === '') {
                throw new BusinessException(ErrorCode::VALIDATION_FAILED, 'SKU 编码不能为空');
            }
            if (Db::name('product_skus')->where('sku_code', $newCode)->where('id', '<>', $skuId)->find()) {
                throw new BusinessException(ErrorCode::BAD_REQUEST, "SKU 编码 {$newCode} 已被其他 SKU 占用");
            }
            $update['sku_code'] = $newCode;
        }
        if (array_key_exists('spec_name', $input)) {
            $update['spec_name'] = trim((string) $input['spec_name']);
        }
        if (array_key_exists('barcode', $input)) {
            $newBarcode = trim((string) $input['barcode']);
            if ($newBarcode !== '' && Db::name('product_skus')->where('barcode', $newBarcode)->where('id', '<>', $skuId)->find()) {
                throw new BusinessException(ErrorCode::BAD_REQUEST, "商品条码 {$newBarcode} 已被其他 SKU 占用");
            }
            $update['barcode'] = $newBarcode !== '' ? $newBarcode : null;
        }
        if (array_key_exists('wholesale_price', $input)) {
            $update['wholesale_price'] = number_format(max(0, (float) $input['wholesale_price']), 2, '.', '');
        }
        if (array_key_exists('retail_price', $input)) {
            $update['retail_price'] = number_format(max(0, (float) $input['retail_price']), 2, '.', '');
        }
        if (array_key_exists('min_order_qty', $input)) {
            $update['min_order_qty'] = max(1, (int) $input['min_order_qty']);
        }
        if (array_key_exists('case_pack_qty', $input)) {
            $update['case_pack_qty'] = max(1, (int) $input['case_pack_qty']);
        }
        if (array_key_exists('stock_warn_qty', $input)) {
            $update['stock_warn_qty'] = max(0, (int) $input['stock_warn_qty']);
        }
        if (array_key_exists('status', $input)) {
            $update['status'] = (int) $input['status'] === 1 ? 1 : 0;
        }

        Db::name('product_skus')->where('id', $skuId)->update($update);
        return (array) Db::name('product_skus')->where('id', $skuId)->find();
    }

    /**
     * 单独启停 SKU（禁止启停已归档商品的 SKU）
     */
    public function toggleSkuStatus(int $skuId, int $status): array
    {
        return $this->updateSku($skuId, ['status' => $status === 1 ? 1 : 0]);
    }

    public function bindErpSkuMapping(array $input): array
    {
        $skuId = (int) $input['sku_id'];
        if (!Db::name('product_skus')->where('id', $skuId)->whereNull('deleted_at')->find()) {
            throw new BusinessException(ErrorCode::NOT_FOUND, 'SKU不存在');
        }

        $now = date('Y-m-d H:i:s');
        $existing = Db::name('erp_sku_mappings')
            ->where('erp_platform', 'JUSHUITAN')
            ->where('sku_id', $skuId)
            ->find();

        $data = [
            'sku_id'        => $skuId,
            'erp_platform'  => 'JUSHUITAN',
            'erp_shop_id'   => (string) ($input['erp_shop_id'] ?? ''),
            'erp_item_id'   => (string) ($input['erp_item_id'] ?? ''),
            'erp_sku_id'    => trim((string) $input['erp_sku_id']),
            'is_combine'    => (int) ($input['is_combine'] ?? 0),
            'sync_status'   => 1,
            'last_synced_at'=> $now,
            'updated_at'    => $now,
        ];

        if ($existing) {
            Db::name('erp_sku_mappings')->where('id', (int) $existing['id'])->update($data);
            $id = (int) $existing['id'];
        } else {
            $data['created_at'] = $now;
            $id = (int) Db::name('erp_sku_mappings')->insertGetId($data);
        }

        return (array) Db::name('erp_sku_mappings')->where('id', $id)->find();
    }
}
