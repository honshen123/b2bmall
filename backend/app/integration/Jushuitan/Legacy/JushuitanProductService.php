<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Legacy;

use think\facade\Db;

/**
 * 聚水潭店铺查询与商品 SKU 资料同步服务 (/open/shops/query, /open/sku/query)
 */
final class JushuitanProductService
{
    private JushuitanClient $client;

    public function __construct()
    {
        $this->client = new JushuitanClient();
    }

    public function queryShops(int $pageIndex = 1, int $pageSize = 50): array
    {
        return $this->client->post('/open/shops/query', [
            'page_index' => $pageIndex,
            'page_size'  => min(100, $pageSize),
        ], 'ITEM', 'SHOPS');
    }

    /**
     * 按修改时间增量拉取聚水潭普通商品 SKU 资料，并按 sku_code 自动尝试匹配映射表
     */
    public function syncSkusIncremental(string $modifiedBegin, string $modifiedEnd, int $pageIndex = 1, int $pageSize = 30): array
    {
        $resp = $this->client->post('/open/sku/query', [
            'page_index'     => $pageIndex,
            'page_size'      => min(50, $pageSize),
            'modified_begin' => $modifiedBegin,
            'modified_end'   => $modifiedEnd,
        ], 'ITEM', "SKU_SYNC_{$pageIndex}");

        $datas = (array) ($resp['data']['datas'] ?? []);
        $matched = 0;
        $now = date('Y-m-d H:i:s');
        $shopId = (string) $this->client->getErpShopId();

        foreach ($datas as $row) {
            $erpSkuId = trim((string) ($row['sku_id'] ?? ''));
            if ($erpSkuId === '') {
                continue;
            }
            $localSku = Db::name('product_skus')->where('sku_code', $erpSkuId)->whereNull('deleted_at')->find();
            if (!$localSku) {
                continue;
            }

            $exists = Db::name('erp_sku_mappings')
                ->where('erp_platform', 'JUSHUITAN')
                ->where('sku_id', (int) $localSku['id'])
                ->find();

            if (!$exists) {
                Db::name('erp_sku_mappings')->insert([
                    'sku_id'         => (int) $localSku['id'],
                    'erp_platform'   => 'JUSHUITAN',
                    'erp_shop_id'    => $shopId,
                    'erp_item_id'    => (string) ($row['i_id'] ?? ''),
                    'erp_sku_id'     => $erpSkuId,
                    'is_combine'     => 0,
                    'sync_status'    => 1,
                    'last_synced_at' => $now,
                    'created_at'     => $now,
                    'updated_at'     => $now,
                ]);
                $matched++;
            }
        }

        return [
            'fetched'  => count($datas),
            'matched'  => $matched,
            'has_next' => (bool) ($resp['data']['has_next'] ?? false),
        ];
    }
}
