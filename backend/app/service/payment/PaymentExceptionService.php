<?php

declare(strict_types=1);

namespace app\service\payment;

use app\service\system\SystemConfigService;
use app\common\service\OrderNoGenerator;
use app\integration\wechat\WechatPayV3Client;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 支付异常处理中心：
 * 1. 主动查单补单：解决微信回调丢包/延迟导致的支付成功未入账
 * 2. 超时未付支付单关闭：防止已过期订单继续被旧 prepay_id 扣款
 * 3. 重复支付自动原路退款：对并发触发的 DUPLICATE_PAID 支付单自动发起微信原路退款
 */
final class PaymentExceptionService
{
    /**
     * 查询单笔支付单真实状态（前端轮询专用，绝不依赖前端支付成功回调！）
     */
    public function pollPaymentStatus(int $storeId, string $outTradeNo, bool $allowActiveQuery = true): array
    {
        $payment = Db::name('payment_orders')
            ->where('out_trade_no', $outTradeNo)
            ->where('store_id', $storeId)
            ->find();

        if (!$payment) {
            return ['found' => false, 'status' => 'NOT_FOUND'];
        }

        // 若本地仍为 INIT 且距发起超过 10 秒，允许安全触发一次微信支付服务端主动查单核验
        if ($allowActiveQuery && $payment['status'] === 'INIT' && (time() - strtotime((string) $payment['created_at'])) >= 10) {
            $this->reconcileSinglePayment((array) $payment);
            $payment = (array) Db::name('payment_orders')->where('id', (int) $payment['id'])->find();
        }

        $order = Db::name('orders')
            ->field('id,order_no,status,pay_status,paid_at,dispatch_batch_date,is_after_cutoff')
            ->where('id', (int) $payment['order_id'])
            ->find();

        return [
            'found'         => true,
            'out_trade_no'  => (string) $payment['out_trade_no'],
            'pay_mode'      => (string) $payment['pay_mode'],
            'pay_status'    => (string) $payment['status'],
            'paid_amount'   => (string) $payment['paid_amount'],
            'paid_at'       => $payment['paid_at'],
            'order'         => $order,
        ];
    }

    /**
     * 定时任务：批量核验超 2 分钟仍处于 INIT 状态的支付单（主动查单补单）
     */
    public function reconcilePendingPayments(int $limit = 50): array
    {
        $cutoff = date('Y-m-d H:i:s', time() - 120);
        $rows = Db::name('payment_orders')
            ->where('status', 'INIT')
            ->where('created_at', '<=', $cutoff)
            ->order('id', 'asc')
            ->limit($limit)
            ->select()
            ->toArray();

        $syncedSuccess = 0;
        $closed = 0;
        foreach ($rows as $row) {
            $res = $this->reconcileSinglePayment($row);
            if ($res === 'SUCCESS') {
                $syncedSuccess++;
            } elseif ($res === 'CLOSED') {
                $closed++;
            }
        }

        return ['checked' => count($rows), 'synced_success' => $syncedSuccess, 'closed' => $closed];
    }

    /**
     * 针对并发重复支付 (DUPLICATE_PAID) 自动发起微信原路退款，防止重复扣款纠纷
     */
    public function refundDuplicatePayment(int $paymentOrderId, int $adminId = 0): array
    {
        $refundId = 0;
        $outRefundNo = '';
        $outTradeNo = '';
        $fen = 0;
        $skippedResult = null;

        // 事务内对 payment_orders 与 refund_orders 加悲观锁，防止并发创建两笔重复支付退款单
        Db::transaction(function () use ($paymentOrderId, $adminId, &$refundId, &$outRefundNo, &$outTradeNo, &$fen, &$skippedResult): void {
            $payment = Db::name('payment_orders')->where('id', $paymentOrderId)->lock(true)->find();
            if (!$payment || (string) $payment['status'] !== PaymentService::PAY_ORDER_STATUS_DUPLICATE) {
                $skippedResult = ['skipped' => true, 'reason' => '该支付单并非重复支付异常单'];
                return;
            }

            $existingRefund = Db::name('refund_orders')
                ->where('payment_order_id', $paymentOrderId)
                ->where('after_sale_id', 0)
                ->lock(true)
                ->find();
            if ($existingRefund) {
                $skippedResult = ['skipped' => true, 'out_refund_no' => $existingRefund['out_refund_no']];
                return;
            }

            $outRefundNo = OrderNoGenerator::generate('DUP');
            $outTradeNo = (string) $payment['out_trade_no'];
            $fen = (int) round(((float) $payment['paid_amount']) * 100);
            $now = date('Y-m-d H:i:s');

            $refundId = (int) Db::name('refund_orders')->insertGetId([
                'out_refund_no'     => $outRefundNo,
                'order_id'          => (int) $payment['order_id'],
                'store_id'          => (int) $payment['store_id'],
                'payment_order_id'  => $paymentOrderId,
                'after_sale_id'     => 0,
                'refund_reason'     => '并发重复支付系统自动原路退回',
                'refund_amount'     => (string) $payment['paid_amount'],
                'status'            => 'PROCESSING',
                'operator_admin_id' => $adminId,
                'created_at'        => $now,
                'updated_at'        => $now,
            ]);
        });

        if ($skippedResult !== null) {
            return $skippedResult;
        }

        try {
            $wxResp = (new WechatPayV3Client())->createRefund(
                $outTradeNo,
                $outRefundNo,
                $fen,
                $fen,
                '重复支付原路退回',
                (new SystemConfigService())->getString('wxpay_refund_notify_url', '')
            );

            Db::name('refund_orders')->where('id', $refundId)->update([
                'wx_refund_id' => (string) ($wxResp['refund_id'] ?? ''),
                'updated_at'   => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            // 微信退款请求超时或异常时保留 PROCESSING 退款单，供 reconcileProcessingRefunds 主动查单补偿
            Log::channel('payment')->error('DuplicateRefundRequestError', [
                'refund_order_id' => $refundId,
                'out_refund_no'   => $outRefundNo,
                'error'           => $e->getMessage(),
            ]);
        }

        return ['refund_order_id' => $refundId, 'out_refund_no' => $outRefundNo];
    }

    /**
     * 主动查询超时未收到退款回调的 PROCESSING 退款单，完成状态补偿闭环
     */
    public function reconcileProcessingRefunds(int $limit = 50): array
    {
        $cutoff = date('Y-m-d H:i:s', time() - 120);
        $rows = Db::name('refund_orders')
            ->where('status', 'PROCESSING')
            ->where('created_at', '<=', $cutoff)
            ->order('id', 'asc')
            ->limit($limit)
            ->select()
            ->toArray();

        $succeeded = 0;
        $failed = 0;
        $client = new WechatPayV3Client();
        foreach ($rows as $refund) {
            try {
                $wx = $client->queryRefundByOutRefundNo((string) $refund['out_refund_no']);
                $st = strtoupper((string) ($wx['status'] ?? ''));
                $now = date('Y-m-d H:i:s');
                if ($st === 'SUCCESS') {
                    Db::name('refund_orders')->where('id', (int) $refund['id'])->where('status', 'PROCESSING')->update([
                        'status'          => 'SUCCESS',
                        'wx_refund_id'    => (string) ($wx['refund_id'] ?? $refund['wx_refund_id'] ?? ''),
                        'notify_raw_json' => json_encode($wx, JSON_UNESCAPED_UNICODE),
                        'refunded_at'     => $now,
                        'updated_at'      => $now,
                    ]);
                    $succeeded++;
                } elseif (in_array($st, ['CLOSED', 'ABNORMAL'], true)) {
                    Db::name('refund_orders')->where('id', (int) $refund['id'])->where('status', 'PROCESSING')->update([
                        'status'          => 'FAILED',
                        'notify_raw_json' => json_encode($wx, JSON_UNESCAPED_UNICODE),
                        'updated_at'      => $now,
                    ]);
                    $failed++;
                }
            } catch (Throwable $e) {
                Log::channel('payment')->warning('ReconcileRefundQueryFailed', [
                    'out_refund_no' => $refund['out_refund_no'],
                    'error'         => $e->getMessage(),
                ]);
            }
        }
        return ['checked' => count($rows), 'succeeded' => $succeeded, 'failed' => $failed];
    }

    private function reconcileSinglePayment(array $payment): string
    {
        try {
            $wx = (new WechatPayV3Client())->queryByOutTradeNo((string) $payment['out_trade_no']);
            $state = (string) ($wx['trade_state'] ?? '');

            if ($state === 'SUCCESS') {
                // 走与回调完全一致的幂等事务入账闭环（真实更新 payment_orders、orders、库存锁定并推送 ERP）
                $settleRes = (new PaymentService())->settleVerifiedWechatTransaction($wx, 'ACTIVE_QUERY');
                Log::channel('payment')->info('ActiveQueryFoundSuccess', [
                    'out_trade_no' => $payment['out_trade_no'],
                    'settle_res'   => $settleRes,
                ]);
                return 'SUCCESS';
            }

            if (in_array($state, ['CLOSED', 'REVOKED', 'PAYERROR'], true)) {
                Db::name('payment_orders')->where('id', (int) $payment['id'])->update([
                    'status'     => 'CLOSED',
                    'closed_at'  => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
                return 'CLOSED';
            }
        } catch (Throwable $e) {
            Log::channel('payment')->warning('ReconcileQueryFailed', [
                'out_trade_no' => $payment['out_trade_no'],
                'error'        => $e->getMessage(),
            ]);
        }

        return 'PENDING';
    }
}
