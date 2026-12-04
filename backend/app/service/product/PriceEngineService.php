<?php

declare(strict_types=1);

namespace app\service\product;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use think\facade\Db;

/**
 * 商品定价与采购数量规则引擎
 * 规则7: 总部统一批发价 + 门店独立协议价（有效协议价优先）
 * 规则2: 强制校验最低起订量(MOQ)、整箱采购倍数与步长
 */
final class PriceEngineService
{
    /**
     * 批量解析指定门店对一组 SKU 的生效批发价
     * @param int[] $skuIds
     * @return array<int, array{unit_price:string, price_source:string, agreement_no:string, retail_price:string, wholesale_price:string}>
     */
    public function resolveSkuPrices(int $storeId, array $skuIds): array
    {
        $skuIds = array_values(array_unique(array_filter(array_map('intval', $skuIds))));
        if (empty($skuIds)) {
            return [];
        }

        $skus = Db::name('product_skus')
            ->whereIn('id', $skuIds)
            ->whereNull('deleted_at')
            ->column('retail_price,wholesale_price', 'id');

        $now = date('Y-m-d H:i:s');
        $agreements = [];
        if ($storeId > 0) {
            $rows = Db::name('store_sku_prices')
                ->where('store_id', $storeId)
                ->whereIn('sku_id', $skuIds)
                ->where('status', 1)
                ->where(static function ($q) use ($now): void {
                    $q->whereNull('effective_start_at')->whereOr('effective_start_at', '<=', $now);
                })
                ->where(static function ($q) use ($now): void {
                    $q->whereNull('effective_end_at')->whereOr('effective_end_at', '>=', $now);
                })
                ->select()
                ->toArray();

            foreach ($rows as $row) {
                $agreements[(int) $row['sku_id']] = $row;
            }
        }

        $result = [];
        foreach ($skuIds as $skuId) {
            if (!isset($skus[$skuId])) {
                continue;
            }
            $retail = number_format((float) $skus[$skuId]['retail_price'], 2, '.', '');
            $unified = number_format((float) $skus[$skuId]['wholesale_price'], 2, '.', '');

            if (isset($agreements[$skuId])) {
                $result[$skuId] = [
                    'unit_price'      => number_format((float) $agreements[$skuId]['agreement_price'], 2, '.', ''),
                    'price_source'    => 'STORE_AGREEMENT',
                    'agreement_no'    => (string) $agreements[$skuId]['agreement_no'],
                    'retail_price'    => $retail,
                    'wholesale_price' => $unified,
                ];
            } else {
                $result[$skuId] = [
                    'unit_price'      => $unified,
                    'price_source'    => 'HQ_UNIFIED',
                    'agreement_no'    => '',
                    'retail_price'    => $retail,
                    'wholesale_price' => $unified,
                ];
            }
        }

        return $result;
    }

    /**
     * 强校验单个 SKU 的采购数量是否满足 MOQ / 整箱采购 / 步长规则
     */
    public function validatePurchaseRule(array $sku, int $qty): void
    {
        if ($qty <= 0) {
            throw new BusinessException(ErrorCode::PICKING_RULE_VIOLATION, '采购数量必须大于0');
        }

        $minQty = max(1, (int) ($sku['min_order_qty'] ?? 1));
        $casePack = max(1, (int) ($sku['case_pack_qty'] ?? 1));
        $isWholeCase = ((int) ($sku['is_whole_case_only'] ?? 0)) === 1;
        $stepQty = max(1, (int) ($sku['order_step_qty'] ?? 1));
        $specName = (string) ($sku['spec_name'] ?? $sku['sku_code'] ?? '商品');

        if ($qty < $minQty) {
            throw new BusinessException(
                ErrorCode::PICKING_RULE_VIOLATION,
                "{$specName} 最低起订量为 {$minQty}，当前数量 {$qty} 不满足要求"
            );
        }

        if ($isWholeCase && ($qty % $casePack !== 0)) {
            throw new BusinessException(
                ErrorCode::PICKING_RULE_VIOLATION,
                "{$specName} 需按整箱({$casePack}件/箱)采购，当前数量 {$qty} 非整箱倍数"
            );
        }

        if (!$isWholeCase && $stepQty > 1 && (($qty - $minQty) % $stepQty !== 0)) {
            throw new BusinessException(
                ErrorCode::PICKING_RULE_VIOLATION,
                "{$specName} 采购数量增减步长为 {$stepQty}"
            );
        }
    }

    /**
     * 精确金额乘法（避免浮点误差）
     */
    public static function mulAmount(string $unitPrice, int $qty): string
    {
        if (function_exists('bcmul')) {
            return bcmul($unitPrice, (string) $qty, 2);
        }
        return number_format(((int) round(((float) $unitPrice) * 100) * $qty) / 100, 2, '.', '');
    }
}
