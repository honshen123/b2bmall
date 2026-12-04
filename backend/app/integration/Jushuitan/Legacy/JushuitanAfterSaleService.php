<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Legacy;

use app\service\system\SystemConfigService;
use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use think\facade\Db;

/**
 * 聚水潭售后单上传与手动补推服务（严格遵循 /open/aftersale/upload docType=9&docId=41）
 * - 严禁将售后单上传成功等同于微信退款成功
 * - 组合装商品必传 outer_oi_id；独立线下运费补偿不混入 refund 与 items[].freight
 */
final class JushuitanAfterSaleService
{
    private JushuitanClient $client;

    public function __construct()
    {
        $this->client = new JushuitanClient();
    }

    public function pushAfterSale(int $afterSaleId, string $triggerMode = 'AUTO', int $adminId = 0): array
    {
        $as = Db::name('after_sales')->where('id', $afterSaleId)->find();
        if (!$as) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '售后单不存在');
        }
        if ($as['status'] === 'PENDING_AUDIT' || $as['status'] === 'AUDIT_REJECTED') {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '售后单尚未经总部审核通过，禁止同步至ERP');
        }

        $order = Db::name('orders')->where('id', (int) $as['order_id'])->find();
        if (!$order) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '关联原订单不存在');
        }

        $asItems = Db::name('after_sale_items')->where('after_sale_id', $afterSaleId)->select()->toArray();
        if (empty($asItems)) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '售后商品明细为空');
        }

        $erpItems = [];
        foreach ($asItems as $it) {
            $orderItem = Db::name('order_items')->where('id', (int) $it['order_item_id'])->find();
            $erpSkuId = (string) ($orderItem['erp_sku_id'] ?? '');
            if ($erpSkuId === '') {
                $erpSkuId = (string) Db::name('erp_sku_mappings')
                    ->where('erp_platform', 'JUSHUITAN')
                    ->where('sku_id', (int) $it['sku_id'])
                    ->value('erp_sku_id', '');
            }

            $erpItems[] = [
                'outer_oi_id'      => (string) $it['order_item_id'], // 组合装商品必传，防整单取消
                'sku_id'           => $erpSkuId,
                'qty'              => (int) $it['apply_qty'],
                'amount'           => (float) number_format((float) $it['refund_amount'], 2, '.', ''),
                'type'             => '退货',
                'name'             => mb_substr((string) $it['product_name'], 0, 100),
                'properties_value' => mb_substr((string) $it['spec_name'], 0, 100),
                'des'              => mb_substr((string) $as['reason_desc'], 0, 200),
                'freight'          => 0, // 运费补偿独立走线下财务打款，不混入ERP退款
            ];
        }

        $erpType = $as['after_sale_type'] === 'REFUND_ONLY' ? '仅退款' : '普通退货';
        $goodStatus = match ($as['status']) {
            'WAIT_RETURN_GOODS'      => 'BUYER_RECEIVED',
            'WAIT_WAREHOUSE_RECEIVE' => 'BUYER_RETURNED_GOODS',
            'REFUNDING', 'REFUNDED'  => $as['after_sale_type'] === 'REFUND_ONLY' ? 'BUYER_NOT_RECEIVED' : 'SELLER_RECEIVED',
            default                  => 'BUYER_RECEIVED',
        };
        $shopStatus = match ($as['status']) {
            'WAIT_RETURN_GOODS'      => 'WAIT_BUYER_RETURN_GOODS',
            'WAIT_WAREHOUSE_RECEIVE' => 'WAIT_SELLER_CONFIRM_GOODS',
            'REFUNDING'              => 'WAIT_SELLER_CONFIRM_GOODS',
            'REFUNDED'               => 'SUCCESS',
            default                  => 'WAIT_SELLER_AGREE',
        };

        $payload = [
            'shop_id'           => $this->client->getErpShopId(),
            'outer_as_id'       => (string) $as['after_sale_no'],
            'so_id'             => (string) $as['order_no'],
            'type'              => $erpType,
            'shop_status'       => $shopStatus,
            'good_status'       => $goodStatus,
            'question_type'     => (string) ($as['reason_code'] ?: '商品质量/数量问题'),
            'total_amount'      => (float) number_format((float) $order['payable_amount'], 2, '.', ''),
            'refund'            => (float) number_format((float) $as['approved_refund_amount'], 2, '.', ''),
            'payment'           => 0,
            'warehouse_type'    => (new SystemConfigService())->getInt('jst_as_default_warehouse_type', 2),
            'logistics_company' => (string) $as['return_logistics_company'],
            'l_id'              => (string) $as['return_tracking_no'],
            'remark'            => mb_substr((string) $as['audit_remark'], 0, 200),
            'items'             => $erpItems,
        ];

        $now = date('Y-m-d H:i:s');
        $this->upsertSyncRecord($afterSaleId, (string) $as['after_sale_no'], (int) $as['order_id'], $triggerMode, $adminId, 'PUSHING');

        // /open/aftersale/upload 的 biz 为数组
        $resp = $this->client->post('/open/aftersale/upload', [$payload], 'AFTERSALE', (string) $as['after_sale_no']);
        $itemResp = (array) ($resp['data']['datas'][0] ?? []);
        $isSuccess = ((int) ($resp['code'] ?? -1) === 0) && (($itemResp['issuccess'] ?? false) === true);

        if (!$isSuccess) {
            $err = (string) ($itemResp['msg'] ?? $resp['msg'] ?? 'ERP售后单上传失败');
            $this->upsertSyncRecord($afterSaleId, (string) $as['after_sale_no'], (int) $as['order_id'], $triggerMode, $adminId, 'FAILED', '', $err);
            Db::name('after_sales')->where('id', $afterSaleId)->update(['erp_sync_status' => 'SYNC_FAILED', 'updated_at' => $now]);
            throw new BusinessException(ErrorCode::ERP_API_ERROR, "聚水潭售后上传失败: {$err}");
        }

        $erpAsId = (string) ($itemResp['as_id'] ?? '');
        $this->upsertSyncRecord($afterSaleId, (string) $as['after_sale_no'], (int) $as['order_id'], $triggerMode, $adminId, 'SUCCESS', $erpAsId, '');
        Db::name('after_sales')->where('id', $afterSaleId)->update([
            'erp_sync_status' => 'SYNCED',
            'erp_as_id'       => $erpAsId,
            'updated_at'      => $now,
        ]);

        return ['after_sale_no' => $as['after_sale_no'], 'erp_as_id' => $erpAsId, 'issuccess' => true];
    }

    private function upsertSyncRecord(
        int $afterSaleId,
        string $afterSaleNo,
        int $orderId,
        string $triggerMode,
        int $adminId,
        string $status,
        string $erpAsId = '',
        string $errMsg = ''
    ): void {
        $now = date('Y-m-d H:i:s');
        $exists = Db::name('erp_after_sale_syncs')->where('after_sale_id', $afterSaleId)->find();
        $data = [
            'sync_trigger_mode'     => $triggerMode,
            'sync_status'           => $status,
            'erp_as_id'             => $erpAsId,
            'last_error_msg'        => mb_substr($errMsg, 0, 500),
            'triggered_by_admin_id' => $adminId,
            'synced_at'             => $status === 'SUCCESS' ? $now : null,
            'updated_at'            => $now,
        ];

        if ($exists) {
            if ($status === 'FAILED') {
                $data['retry_count'] = (int) $exists['retry_count'] + 1;
            }
            Db::name('erp_after_sale_syncs')->where('id', (int) $exists['id'])->update($data);
        } else {
            $data['after_sale_id'] = $afterSaleId;
            $data['after_sale_no'] = $afterSaleNo;
            $data['order_id'] = $orderId;
            $data['retry_count'] = $status === 'FAILED' ? 1 : 0;
            $data['created_at'] = $now;
            Db::name('erp_after_sale_syncs')->insert($data);
        }
    }
}
