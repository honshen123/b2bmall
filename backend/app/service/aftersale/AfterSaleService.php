<?php

declare(strict_types=1);

namespace app\service\aftersale;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use app\integration\wechat\WechatPayV3Client;
use app\job\ErpPushAfterSaleJob;
use app\service\product\PriceEngineService;
use app\service\system\SystemConfigService;
use think\facade\Db;
use think\facade\Queue;

/**
 * 售后申请、总部审核判责、退货物流、仓库签收与微信支付 API v3 原路退款服务
 */
final class AfterSaleService
{
    public function apply(int $storeId, int $userId, array $input): array
    {
        $orderId = (int) $input['order_id'];
        $now = date('Y-m-d H:i:s');

        $asId = Db::transaction(function () use ($storeId, $userId, $orderId, $input, $now): int {
            $order = Db::name('orders')
                ->where('id', $orderId)
                ->where('store_id', $storeId)
                ->lock(true)
                ->find();

            if (!$order) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '订单不存在');
            }
            if ($order['pay_status'] !== 'PAID' && $order['pay_status'] !== 'PARTIAL_REFUND') {
                throw new BusinessException(ErrorCode::ORDER_STATE_INVALID, '仅已付款订单可发起售后');
            }

            $asItems = [];
            $applyTotal = '0.00';
            foreach ((array) $input['items'] as $row) {
                $oiId = (int) ($row['order_item_id'] ?? 0);
                $applyQty = (int) ($row['apply_qty'] ?? 0);
                $oi = Db::name('order_items')->where('id', $oiId)->where('order_id', $orderId)->lock(true)->find();
                if (!$oi || $applyQty <= 0) {
                    throw new BusinessException(ErrorCode::VALIDATION_FAILED, '售后商品明细无效');
                }
                $maxQty = (int) $oi['qty'] - (int) $oi['refunded_qty'];
                if ($applyQty > $maxQty) {
                    throw new BusinessException(ErrorCode::BAD_REQUEST, "{$oi['product_name']} 可售后数量不足(最多 {$maxQty})");
                }

                $lineRefund = PriceEngineService::mulAmount((string) $oi['unit_price'], $applyQty);
                $applyTotal = function_exists('bcadd') ? bcadd($applyTotal, $lineRefund, 2) : number_format((float) $applyTotal + (float) $lineRefund, 2, '.', '');
                $asItems[] = [
                    'order_item_id' => $oiId,
                    'sku_id'        => (int) $oi['sku_id'],
                    'product_name'  => (string) $oi['product_name'],
                    'spec_name'     => (string) $oi['spec_name'],
                    'apply_qty'     => $applyQty,
                    'unit_price'    => (string) $oi['unit_price'],
                    'refund_amount' => $lineRefund,
                    'created_at'    => $now,
                ];
            }

            $asNo = 'AS' . date('YmdHis') . strtoupper(bin2hex(random_bytes(3)));
            $asId = (int) Db::name('after_sales')->insertGetId([
                'after_sale_no'       => $asNo,
                'order_id'            => $orderId,
                'order_no'            => (string) $order['order_no'],
                'store_id'            => $storeId,
                'user_id'             => $userId,
                'after_sale_type'     => (string) $input['after_sale_type'],
                'reason_code'         => (string) ($input['reason_code'] ?? ''),
                'reason_desc'         => (string) $input['reason_desc'],
                'apply_refund_amount' => $applyTotal,
                'status'              => 'PENDING_AUDIT',
                'created_at'          => $now,
                'updated_at'          => $now,
            ]);

            foreach ($asItems as &$ai) {
                $ai['after_sale_id'] = $asId;
            }
            unset($ai);
            Db::name('after_sale_items')->insertAll($asItems);

            // 保存商品问题与快递凭证
            foreach ((array) ($input['evidences'] ?? []) as $ev) {
                if (empty($ev['file_url'])) {
                    continue;
                }
                Db::name('after_sale_evidences')->insert([
                    'after_sale_id'    => $asId,
                    'store_id'         => $storeId,
                    'evidence_type'    => (string) ($ev['evidence_type'] ?? 'GOODS_ISSUE'),
                    'file_type'        => (string) ($ev['file_type'] ?? 'IMAGE'),
                    'file_url'         => (string) $ev['file_url'],
                    'uploaded_by_type' => 'USER',
                    'uploaded_by_id'   => $userId,
                    'created_at'       => $now,
                ]);
            }

            if ($order['status'] !== 'AFTER_SALE') {
                Db::name('orders')->where('id', $orderId)->update([
                    'status_before_after_sale' => (string) $order['status'],
                    'status'                   => 'AFTER_SALE',
                    'updated_at'               => $now,
                ]);
            }

            $this->writeLog($asId, '', 'PENDING_AUDIT', 'STORE_APPLY', 'USER', $userId, '门店提交售后申请');
            return $asId;
        });

        return $this->detail($asId, $storeId);
    }

    /**
     * PC 后台审核售后（责任判定 + 核定原路退款额 + 按配置自动推 ERP）
     */
    public function audit(int $afterSaleId, int $adminId, array $input): array
    {
        $shouldAutoPushErp = false;

        Db::transaction(function () use ($afterSaleId, $adminId, $input, &$shouldAutoPushErp): void {
            $as = Db::name('after_sales')->where('id', $afterSaleId)->lock(true)->find();
            if (!$as) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '售后单不存在');
            }
            if ($as['status'] !== 'PENDING_AUDIT') {
                throw new BusinessException(ErrorCode::BAD_REQUEST, '仅待审核售后单可执行审核');
            }

            $now = date('Y-m-d H:i:s');
            $action = (string) $input['action'];
            $remark = trim((string) ($input['audit_remark'] ?? ''));

            if ($action === 'reject') {
                Db::name('after_sales')->where('id', $afterSaleId)->update([
                    'status'               => 'AUDIT_REJECTED',
                    'responsibility_party' => (string) $input['responsibility_party'],
                    'audited_by'           => $adminId,
                    'audited_at'           => $now,
                    'audit_remark'         => $remark,
                    'updated_at'           => $now,
                ]);
                $this->writeLog($afterSaleId, 'PENDING_AUDIT', 'AUDIT_REJECTED', 'ADMIN_REJECT', 'ADMIN', $adminId, $remark ?: '审核驳回');

                // 先锁主订单再并发校验是否存在其他进行中售后，防止多售后并发错误恢复原状态
                $order = Db::name('orders')->where('id', (int) $as['order_id'])->lock(true)->find();
                $activeOthers = (int) Db::name('after_sales')
                    ->where('order_id', (int) $as['order_id'])
                    ->where('id', '<>', $afterSaleId)
                    ->whereNotIn('status', ['AUDIT_REJECTED', 'REFUNDED', 'CLOSED', 'COMPLETED'])
                    ->lock(true)
                    ->count();
                if ($activeOthers === 0) {
                    if ($order && !empty($order['status_before_after_sale'])) {
                        Db::name('orders')->where('id', (int) $order['id'])->update([
                            'status'     => (string) $order['status_before_after_sale'],
                            'updated_at' => $now,
                        ]);
                    }
                }
                return;
            }

            $approvedAmount = isset($input['approved_refund_amount'])
                ? number_format((float) $input['approved_refund_amount'], 2, '.', '')
                : (string) $as['apply_refund_amount'];

            $nextStatus = $as['after_sale_type'] === 'REFUND_ONLY' ? 'REFUNDING' : 'WAIT_RETURN_GOODS';

            Db::name('after_sales')->where('id', $afterSaleId)->update([
                'status'                 => $nextStatus,
                'responsibility_party'   => (string) $input['responsibility_party'],
                'approved_refund_amount' => $approvedAmount,
                'audited_by'             => $adminId,
                'audited_at'             => $now,
                'audit_remark'           => $remark,
                'updated_at'             => $now,
            ]);
            $this->writeLog($afterSaleId, 'PENDING_AUDIT', $nextStatus, 'ADMIN_APPROVE', 'ADMIN', $adminId, $remark ?: '审核通过');
            $shouldAutoPushErp = true;
        });

        if ($shouldAutoPushErp && (new SystemConfigService())->getBool('erp_after_sale_auto_sync', true)) {
            (new \app\integration\Jushuitan\Service\JushuitanAfterSaleService())->enqueueApprovedAfterSale($afterSaleId, null, 'AUTO', $adminId);
        }

        return $this->detail($afterSaleId);
    }

    public function submitReturnExpress(int $storeId, int $afterSaleId, int $userId, array $input): array
    {
        Db::transaction(function () use ($storeId, $afterSaleId, $userId, $input): void {
            $as = Db::name('after_sales')->where('id', $afterSaleId)->where('store_id', $storeId)->lock(true)->find();
            if (!$as || $as['status'] !== 'WAIT_RETURN_GOODS') {
                throw new BusinessException(ErrorCode::BAD_REQUEST, '当前售后单状态不允许填写退货物流');
            }
            $now = date('Y-m-d H:i:s');
            Db::name('after_sales')->where('id', $afterSaleId)->update([
                'status'                   => 'WAIT_WAREHOUSE_RECEIVE',
                'return_logistics_company' => (string) $input['return_logistics_company'],
                'return_tracking_no'       => (string) $input['return_tracking_no'],
                'return_shipped_at'        => $now,
                'updated_at'               => $now,
            ]);
            $this->writeLog($afterSaleId, 'WAIT_RETURN_GOODS', 'WAIT_WAREHOUSE_RECEIVE', 'STORE_RETURN_SHIP', 'USER', $userId, "寄回单号: {$input['return_tracking_no']}");
        });

        return $this->detail($afterSaleId, $storeId);
    }

    public function warehouseReceive(int $afterSaleId, int $adminId, string $remark = ''): array
    {
        Db::transaction(function () use ($afterSaleId, $adminId, $remark): void {
            $as = Db::name('after_sales')->where('id', $afterSaleId)->lock(true)->find();
            if (!$as || $as['status'] !== 'WAIT_WAREHOUSE_RECEIVE') {
                throw new BusinessException(ErrorCode::BAD_REQUEST, '当前售后单不处于待仓库签收状态');
            }
            $now = date('Y-m-d H:i:s');
            Db::name('after_sales')->where('id', $afterSaleId)->update([
                'status'                => 'REFUNDING',
                'warehouse_received_at' => $now,
                'warehouse_receiver_id' => $adminId,
                'updated_at'            => $now,
            ]);
            $this->writeLog($afterSaleId, 'WAIT_WAREHOUSE_RECEIVE', 'REFUNDING', 'WAREHOUSE_RECEIVE', 'ADMIN', $adminId, $remark ?: '仓库已签收退货');
        });

        return $this->detail($afterSaleId);
    }

    /**
     * 触发微信支付 API v3 原路退款（严禁混入线下运费补偿，严格校验不超原支付实付金额）
     */
    public function triggerWechatRefund(int $afterSaleId, int $adminId): array
    {
        $as = Db::name('after_sales')->where('id', $afterSaleId)->find();
        if (!$as || $as['status'] !== 'REFUNDING') {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '售后单未到达退款中状态');
        }

        $order = Db::name('orders')->where('id', (int) $as['order_id'])->find();
        $payment = Db::name('payment_orders')
            ->where('order_id', (int) $as['order_id'])
            ->where('status', 'SUCCESS')
            ->order('id', 'desc')
            ->find();

        if (!$order || !$payment) {
            throw new BusinessException(ErrorCode::PAYMENT_FAILED, '未找到原成功支付流水');
        }

        $refundYuan = (float) $as['approved_refund_amount'];
        $maxRefundable = (float) $order['paid_amount'] - (float) $order['refunded_amount'];
        if ($refundYuan <= 0 || $refundYuan > ($maxRefundable + 0.001)) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, "退款金额超出可退余额(最多可退 {$maxRefundable} 元)");
        }

        $outRefundNo = 'REF' . date('YmdHis') . strtoupper(bin2hex(random_bytes(4)));
        $refundFen = (int) round($refundYuan * 100);
        $totalFen = (int) round(((float) $payment['paid_amount']) * 100);
        $now = date('Y-m-d H:i:s');

        $refundId = (int) Db::name('refund_orders')->insertGetId([
            'out_refund_no'     => $outRefundNo,
            'order_id'          => (int) $order['id'],
            'store_id'          => (int) $order['store_id'],
            'payment_order_id'  => (int) $payment['id'],
            'after_sale_id'     => $afterSaleId,
            'refund_reason'     => "售后单 {$as['after_sale_no']} 退款",
            'refund_amount'     => number_format($refundYuan, 2, '.', ''),
            'status'            => 'PROCESSING',
            'operator_admin_id' => $adminId,
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);

        $wxResp = (new WechatPayV3Client())->createRefund(
            (string) $payment['out_trade_no'],
            $outRefundNo,
            $refundFen,
            $totalFen,
            "售后退款 {$as['after_sale_no']}",
            (new SystemConfigService())->getString('wxpay_refund_notify_url', '')
        );

        Db::name('refund_orders')->where('id', $refundId)->update([
            'wx_refund_id' => (string) ($wxResp['refund_id'] ?? ''),
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);

        return ['refund_order_id' => $refundId, 'out_refund_no' => $outRefundNo, 'wx_refund_id' => (string) ($wxResp['refund_id'] ?? '')];
    }

    /**
     * 微信支付 API v3 退款结果回调通知处理（验签解密 + 幂等更新）
     */
    public function handleRefundNotify(array $headers, string $rawBody): void
    {
        $verified = (new WechatPayV3Client())->verifyAndDecryptNotify($headers, $rawBody);
        $res = $verified['resource'];
        $outRefundNo = (string) ($res['out_refund_no'] ?? '');
        $refundStatus = (string) ($res['refund_status'] ?? '');

        if ($outRefundNo === '' || $refundStatus !== 'SUCCESS') {
            return;
        }

        Db::transaction(function () use ($outRefundNo, $res): void {
            $refund = Db::name('refund_orders')->where('out_refund_no', $outRefundNo)->lock(true)->find();
            if (!$refund || $refund['status'] === 'SUCCESS') {
                return;
            }

            $now = date('Y-m-d H:i:s');
            Db::name('refund_orders')->where('id', (int) $refund['id'])->update([
                'status'          => 'SUCCESS',
                'wx_refund_id'    => (string) ($res['refund_id'] ?? $refund['wx_refund_id']),
                'notify_raw_json' => json_encode($res, JSON_UNESCAPED_UNICODE),
                'refunded_at'     => $now,
                'updated_at'      => $now,
            ]);

            $asId = (int) $refund['after_sale_id'];
            if ($asId > 0) {
                Db::name('after_sales')->where('id', $asId)->update(['status' => 'REFUNDED', 'updated_at' => $now]);
                $this->writeLog($asId, 'REFUNDING', 'REFUNDED', 'WECHAT_REFUND_SUCCESS', 'SYSTEM', 0, "微信原路退款成功: {$outRefundNo}");

                $asItems = Db::name('after_sale_items')->where('after_sale_id', $asId)->select()->toArray();
                foreach ($asItems as $ai) {
                    Db::name('order_items')->where('id', (int) $ai['order_item_id'])->inc('refunded_qty', (int) $ai['apply_qty'])->update(['updated_at' => $now]);
                }
            }

            $order = Db::name('orders')->where('id', (int) $refund['order_id'])->lock(true)->find();
            if ($order) {
                $newRefunded = number_format((float) $order['refunded_amount'] + (float) $refund['refund_amount'], 2, '.', '');
                $isFull = ((float) $newRefunded) >= ((float) $order['paid_amount'] - 0.001);
                Db::name('orders')->where('id', (int) $order['id'])->update([
                    'refunded_amount' => $newRefunded,
                    'pay_status'      => $isFull ? 'FULL_REFUND' : 'PARTIAL_REFUND',
                    'status'          => $isFull ? 'REFUNDED' : (string) ($order['status_before_after_sale'] ?: 'COMPLETED'),
                    'updated_at'      => $now,
                ]);
            }
        });
    }

    public function list(array $filters, ?int $storeId, int $page, int $pageSize): array
    {
        $q = Db::name('after_sales');
        if ($storeId !== null) {
            $q->where('store_id', $storeId);
        } elseif (!empty($filters['store_id'])) {
            $q->where('store_id', (int) $filters['store_id']);
        }
        if (!empty($filters['status'])) {
            $q->where('status', (string) $filters['status']);
        }
        $total = (int) (clone $q)->count();
        $list = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        return ['list' => $list, 'total' => $total];
    }

    public function detail(int $afterSaleId, ?int $storeId = null): array
    {
        $q = Db::name('after_sales')->where('id', $afterSaleId);
        if ($storeId !== null) {
            $q->where('store_id', $storeId);
        }
        $as = $q->find();
        if (!$as) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '售后单不存在');
        }
        return [
            'after_sale'            => $as,
            'items'                 => Db::name('after_sale_items')->where('after_sale_id', $afterSaleId)->select()->toArray(),
            'evidences'             => Db::name('after_sale_evidences')->where('after_sale_id', $afterSaleId)->select()->toArray(),
            'logs'                  => Db::name('after_sale_logs')->where('after_sale_id', $afterSaleId)->order('id', 'desc')->select()->toArray(),
            'freight_compensations' => Db::name('freight_compensations')->where('after_sale_id', $afterSaleId)->select()->toArray(),
        ];
    }

    private function writeLog(int $asId, string $from, string $to, string $action, string $opType, int $opId, string $remark): void
    {
        Db::name('after_sale_logs')->insert([
            'after_sale_id' => $asId,
            'from_status'   => $from,
            'to_status'     => $to,
            'action'        => $action,
            'operator_type' => $opType,
            'operator_id'   => $opId,
            'remark'        => $remark,
            'created_at'    => date('Y-m-d H:i:s'),
        ]);
    }
}
