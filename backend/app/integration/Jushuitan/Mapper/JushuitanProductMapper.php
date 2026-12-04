<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Mapper;

/**
 * 聚水潭商品资料查询 (/open/sku/query) 响应映射器
 * 用于核对 ERP 商品编码(sku_id)、款式编码(i_id)及上下架状态，支撑 erp_sku_mappings 映射维护
 */
final class JushuitanProductMapper
{
    /**
     * 将 /open/sku/query 返回的 data.datas[] 标准化为内部商品 SKU 结构
     *
     * @return array<int, array{erp_sku_id:string, erp_item_id:string, name:string, properties_value:string, enabled:bool, modified:string}>
     */
    public function parseSkuQueryResponse(mixed $data): array
    {
        $rows = is_array($data) && isset($data['datas']) && is_array($data['datas'])
            ? $data['datas']
            : [];

        $result = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $skuId = trim((string) ($row['sku_id'] ?? ''));
            if ($skuId === '') {
                continue;
            }
            $result[] = [
                'erp_sku_id'       => $skuId,
                'erp_item_id'      => trim((string) ($row['i_id'] ?? '')),
                'name'             => trim((string) ($row['name'] ?? '')),
                'properties_value' => trim((string) ($row['properties_value'] ?? '')),
                'enabled'          => (int) ($row['enabled'] ?? 1) === 1,
                'modified'         => trim((string) ($row['modified'] ?? '')),
            ];
        }

        return $result;
    }
}
