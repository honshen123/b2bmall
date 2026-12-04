<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Legacy;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use think\facade\Cache;
use think\facade\Db;

/**
 * 聚水潭自有商城订单上传、幂等防重推、取消拦截与发货前部分退服务
 * 严格遵循 /open/jushuitan/orders/upload (docType=4&docId=18) 与 /open/jushuitan/orderbyoid/cancel
 */
final class JushuitanOrderService
{
    private JushuitanClient $client;

    public function __construct()
    {
        $this->client = new JushuitanClient();
    }

    /**
     * 推送已支付采购订单至聚水潭 ERP（含分布式锁、SKU映射校验、逐单 issuccess 校验）
     */
    public function pushOrder(int $orderId): array
    {
        $lockKey = "erp:jst:push_order:{$orderId}";
        /** @var \Redis $redis */
        $redis = Cache::store('redis')->handler();
        if (!$redis->set($lockKey, '1', ['nx', 'ex' => 30])) {
            throw new BusinessException(ErrorCode::DUPLICATE_REQUEST, '该订单正在推送聚水潭ERP，请勿重复操作');
        }

        try {
            $order = Db::name('orders')->where('id', $orderId)->find();
            if (!$order) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '订单不存在');
            }
            if ($order['pay_status'] !== 'PAID') {
                throw new BusinessException(ErrorCode::ORDER_STATE_INVALID, '仅已支付订单允许推送至聚水潭ERP');
            }

            $syncRow = Db::name('erp_order_syncs')->where('order_id', $orderId)->find();
            if ($syncRow && $syncRow['sync_status'] === 'SUCCESS' && !empty($syncRow['erp_order_id'])) {
                return ['order_no' => $order['order_no'], 'erp_order_id' => $syncRow['erp_order_id'], 'idempotent' => true];
            }

            $store = Db::name('stores')->where('id', (int) $order['store_id'])->find();
            $payment = Db::name('payment_orders')
                ->where('order_id', $orderId)
                ->where('status', 'SUCCESS')
                ->order('id', 'desc')
                ->find();

            if (!$payment) {
                throw new BusinessException(ErrorCode::PAYMENT_FAILED, '未找到已验签成功的微信支付流水，禁止推单');
            }

            $items = Db::name('order_items')->where('order_id', $orderId)->select()->toArray();
            $erpItems = [];
            foreach ($items as $it) {
                $erpSkuId = trim((string) $it['erp_sku_id']);
                if ($erpSkuId === '') {
                    $erpSkuId = (string) Db::name('erp_sku_mappings')
                        ->where('erp_platform', 'JUSHUITAN')
                        ->where('sku_id', (int) $it['sku_id'])
                        ->value('erp_sku_id', '');
                }
                if ($erpSkuId === '') {
                    $this->markSyncManualIntervene($orderId, "SKU({$it['sku_code']})未配置聚水潭ERP映射编码");
                    throw new BusinessException(ErrorCode::ERP_API_ERROR, "SKU({$it['sku_code']})未绑定聚水潭商品编码，已转人工干预");
                }

                $erpItems[] = [
                    'sku_id'           => $erpSkuId,
                    'shop_sku_id'      => (string) $it['sku_code'],
                    'outer_oi_id'      => (string) $it['id'], // 拆单合单与售后溯源唯一主键
                    'name'             => mb_substr((string) $it['product_name'], 0, 100),
                    'properties_value' => mb_substr((string) $it['spec_name'], 0, 100),
                    'qty'              => (int) $it['qty'],
                    'base_price'       => (float) number_format((float) $it['unit_price'], 2, '.', ''),
                    'price'            => (float) number_format((float) $it['unit_price'], 2, '.', ''),
                    'amount'           => (float) number_format((float) $it['subtotal_amount'], 2, '.', ''),
                ];
            }

            $shopId = $this->client->getErpShopId();
            if ($shopId <= 0) {
                throw new BusinessException(ErrorCode::ERP_API_ERROR, '未配置聚水潭自有商城店铺ID(erp_shop_id)');
            }

            $payAmount = (float) number_format((float) $order['payable_amount'], 2, '.', '');
            $freight = (float) number_format((float) $order['freight_amount'], 2, '.', '');
            $isProxy = ($payment['pay_mode'] ?? '') === 'PROXY_MINIAPP';
            $outerPayId = !empty($payment['transaction_id']) ? (string) $payment['transaction_id'] : (string) $payment['out_trade_no'];
            $buyerAccount = $isProxy
                ? 'PROXY:' . (string) $payment['payer_openid']
                : (string) $payment['payer_openid'];

            $batchTag = !empty($order['dispatch_batch_date'])
                ? sprintf('[批次:%s][%s]', $order['dispatch_batch_date'], ((int) $order['is_after_cutoff']) === 1 ? '截单后顺延' : '当日批次')
                : '';

            $orderPayload = [
                'shop_id'          => $shopId,
                'so_id'            => (string) $order['order_no'],
                'order_date'       => (string) $order['created_at'],
                'shop_status'      => 'WAIT_SELLER_SEND_GOODS',
                'shop_buyer_id'    => mb_substr((string) ($store['store_code'] ?? ('ST_' . $order['store_id'])), 0, 50),
                'receiver_state'   => (string) $order['receiver_province'],
                'receiver_city'    => (string) $order['receiver_city'],
                'receiver_district'=> (string) $order['receiver_district'],
                'receiver_address' => mb_substr((string) $order['receiver_address'], 0, 200),
                'receiver_name'    => mb_substr((string) $order['receiver_name'], 0, 50),
                'receiver_mobile'  => mb_substr((string) $order['receiver_mobile'], 0, 50),
                'pay_amount'       => $payAmount,
                'freight'          => $freight,
                'buyer_message'    => mb_substr(trim($batchTag . ' ' . (string) $order['store_remark']), 0, 400),
                'remark'           => mb_substr((string) $order['admin_remark'], 0, 1000),
                'labels'           => ((int) $order['is_after_cutoff']) === 1 ? '次日批次' : '当日批次',
                'items'            => $erpItems,
                'pay'              => [
                    'outer_pay_id'   => mb_substr($outerPayId, 0, 50),
                    'pay_date'       => (string) ($order['paid_at'] ?: $payment['paid_at']),
                    'payment'        => $isProxy ? '微信代付' : '微信支付',
                    'seller_account' => mb_substr((string) ($payment['mchid'] ?: '微信商户'), 0, 50),
                    'buyer_account'  => mb_substr($buyerAccount, 0, 200),
                    'amount'         => $payAmount,
                ],
            ];

            // 若门店分配了非主仓且已配置聚水潭 wms_co_id，附带分仓编号
            $wmsCoId = (int) Db::name('warehouses')->where('id', (int) $order['primary_warehouse_id'])->value('erp_wms_co_id', 0);
            if ($wmsCoId > 0 && (int) $order['primary_warehouse_id'] !== 1) {
                $orderPayload['wms_co_id'] = $wmsCoId;
            }

            Db::name('erp_order_syncs')->where('order_id', $orderId)->update([
                'erp_shop_id' => (string) $shopId,
                'sync_status' => 'PUSHING',
                'updated_at'  => date('Y-m-d H:i:s'),
            ]);

            // 注意：/open/jushuitan/orders/upload 的 biz 最外层必须是数组 [ { ... } ]
            $resp = $this->client->post('/open/jushuitan/orders/upload', [$orderPayload], 'ORDER', (string) $order['order_no']);

            // 严禁仅凭外层 code=0 判成功！必须逐单校验 datas[0].issuccess === true && o_id > 0
            $itemResp = (array) ($resp['data']['datas'][0] ?? []);
            $isSuccess = ((int) ($resp['code'] ?? -1) === 0)
                && (($itemResp['issuccess'] ?? false) === true)
                && ((int) ($itemResp['o_id'] ?? 0) > 0);

            $now = date('Y-m-d H:i:s');
            if (!$isSuccess) {
                $errMsg = (string) ($itemResp['msg'] ?? $resp['msg'] ?? 'ERP返回推单失败');
                Db::name('erp_order_syncs')->where('order_id', $orderId)->update([
                    'sync_status'    => 'FAILED',
                    'last_error_code'=> (string) ($resp['code'] ?? ''),
                    'last_error_msg' => mb_substr($errMsg, 0, 500),
                    'updated_at'     => $now,
                ]);
                Db::name('orders')->where('id', $orderId)->update(['erp_push_status' => 'PUSH_FAILED', 'updated_at' => $now]);
                throw new BusinessException(ErrorCode::ERP_API_ERROR, "聚水潭订单上传失败: {$errMsg}");
            }

            $erpOrderId = (string) $itemResp['o_id'];
            Db::transaction(static function () use ($orderId, $erpOrderId, $now): void {
                Db::name('erp_order_syncs')->where('order_id', $orderId)->update([
                    'erp_order_id'   => $erpOrderId,
                    'sync_status'    => 'SUCCESS',
                    'last_error_code'=> '',
                    'last_error_msg' => '',
                    'pushed_at'      => $now,
                    'updated_at'     => $now,
                ]);

                Db::name('orders')->where('id', $orderId)->update([
                    'erp_push_status' => 'PUSHED',
                    'erp_order_id'    => $erpOrderId,
                    'updated_at'      => $now,
                ]);
            });

            return ['order_no' => $order['order_no'], 'erp_order_id' => $erpOrderId, 'idempotent' => false];
        } finally {
            $redis->del($lockKey);
        }
    }

    /**
     * 发货前整单退款取消拦截：调用 /open/jushuitan/orderbyoid/cancel
     */
    public function cancelOrderInErp(int $orderId, string $cancelRemark = '门店发货前退款取消'): array
    {
        $order = Db::name('orders')->where('id', $orderId)->find();
        if (!$order || empty($order['erp_order_id'])) {
            return ['skipped' => true, 'reason' => '订单尚未推送至ERP'];
        }

        return $this->client->post('/open/jushuitan/orderbyoid/cancel', [
            'o_ids'       => [(int) $order['erp_order_id']],
            'cancel_type' => '买家取消',
            'remark'      => $cancelRemark,
        ], 'ORDER', (string) $order['order_no']);
    }

    private function markSyncManualIntervene(int $orderId, string $reason): void
    {
        $now = date('Y-m-d H:i:s');
        Db::name('erp_order_syncs')->where('order_id', $orderId)->update([
            'sync_status'    => 'MANUAL_INTERVENE',
            'last_error_msg' => mb_substr($reason, 0, 500),
            'updated_at'     => $now,
        ]);
        Db::name('orders')->where('id', $orderId)->update([
            'erp_push_status' => 'MANUAL_INTERVENE',
            'updated_at'      => $now,
        ]);
    }
}
