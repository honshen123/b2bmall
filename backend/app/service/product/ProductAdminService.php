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
