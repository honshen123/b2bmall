<?php

declare(strict_types=1);

namespace app\service\product;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use think\facade\Db;

/**
 * 门店独立协议批发价管理服务
 */
final class StoreAgreementPriceService
{
    public function list(array $filters, int $page, int $pageSize): array
    {
        $query = Db::name('store_sku_prices')
            ->alias('ssp')
            ->join('stores s', 's.id = ssp.store_id')
            ->join('product_skus sku', 'sku.id = ssp.sku_id')
            ->join('products p', 'p.id = sku.product_id');

        if (!empty($filters['store_id'])) {
            $query->where('ssp.store_id', (int) $filters['store_id']);
        }
        if (!empty($filters['sku_id'])) {
            $query->where('ssp.sku_id', (int) $filters['sku_id']);
        }
        if (!empty($filters['keyword'])) {
            $kw = '%' . trim((string) $filters['keyword']) . '%';
            $query->where(static function ($q) use ($kw): void {
                $q->whereLike('s.name', $kw)
                    ->whereOrLike('p.name', $kw)
                    ->whereOrLike('sku.sku_code', $kw)
                    ->whereOrLike('ssp.agreement_no', $kw);
            });
        }

        $total = (int) (clone $query)->count();
        $list = $query
            ->field('ssp.*, s.name AS store_name, s.store_code, p.name AS product_name, sku.sku_code, sku.spec_name, sku.wholesale_price AS hq_unified_price')
            ->order('ssp.id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return ['list' => $list, 'total' => $total];
    }

    public function upsert(array $input, int $adminId): array
    {
        $storeId = (int) $input['store_id'];
        $skuId = (int) $input['sku_id'];

        if (!Db::name('stores')->where('id', $storeId)->whereNull('deleted_at')->find()) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '目标门店不存在');
        }
        if (!Db::name('product_skus')->where('id', $skuId)->whereNull('deleted_at')->find()) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '目标SKU不存在');
        }

        $now = date('Y-m-d H:i:s');
        $payload = [
            'store_id'           => $storeId,
            'sku_id'             => $skuId,
            'agreement_no'       => (string) ($input['agreement_no'] ?? ''),
            'agreement_price'    => number_format((float) $input['agreement_price'], 2, '.', ''),
            'effective_start_at' => !empty($input['effective_start_at']) ? (string) $input['effective_start_at'] : null,
            'effective_end_at'   => !empty($input['effective_end_at']) ? (string) $input['effective_end_at'] : null,
            'status'             => (int) ($input['status'] ?? 1),
            'remark'             => (string) ($input['remark'] ?? ''),
            'updated_at'         => $now,
        ];

        $existing = Db::name('store_sku_prices')
            ->where('store_id', $storeId)
            ->where('sku_id', $skuId)
            ->find();

        if ($existing) {
            Db::name('store_sku_prices')->where('id', (int) $existing['id'])->update($payload);
            $id = (int) $existing['id'];
        } else {
            $payload['created_by'] = $adminId;
            $payload['created_at'] = $now;
            $id = (int) Db::name('store_sku_prices')->insertGetId($payload);
        }

        return (array) Db::name('store_sku_prices')->where('id', $id)->find();
    }

    public function delete(int $id): void
    {
        $deleted = Db::name('store_sku_prices')->where('id', $id)->delete();
        if ($deleted === 0) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '协议价记录不存在');
        }
    }
}
