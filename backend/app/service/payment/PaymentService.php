<?php

declare(strict_types=1);

namespace app\service\payment;

use app\common\exception\BusinessException;
use app\common\service\RedisDistributedLock;
use app\enum\ErrorCode;
use app\integration\wechat\WechatMiniappClient;
use app\integration\wechat\WechatPayV3Client;
use app\service\order\DispatchBatchService;
use app\service\stock\StockService;
use app\service\system\SystemConfigService;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;
use think\facade\Queue;

/**
 * 支付单调度与微信支付回调验签入账服务
 */
final class PaymentService
{
    public const PAY_ORDER_STATUS_INIT      = 'INIT';
    public const PAY_ORDER_STATUS_SUCCESS   = 'SUCCESS';
    public const PAY_ORDER_STATUS_DUPLICATE = 'DUPLICATE_PAID';
    public const PAY_ORDER_STATUS_CLOSED       = 'CLOSED';
    public const PAY_ORDER_STATUS_MANUAL_CHECK = 'MANUAL_CHECK';
    public const PAYMENT_LOCK_TTL_SECONDS      = 30;

    private RedisDistributedLock $lock;
    private ?WechatPayV3Client $wxClient;
    private int $paymentLockTtlSeconds;

    public function __construct(
        ?RedisDistributedLock $lock = null,
        ?WechatPayV3Client $wxClient = null,
        int $paymentLockTtlSeconds = self::PAYMENT_LOCK_TTL_SECONDS
    ) {
        $this->lock = $lock ?? new RedisDistributedLock();
        $this->wxClient = $wxClient;
        $this->paymentLockTtlSeconds = max(1, $paymentLockTtlSeconds);
    }

    /**
     * 门店店长本人发起微信小程序支付
     */
    /**
     * 统一解析微信 AppID 配置来源（发起支付与回调/查单校验共用，优先 wx_miniapp_appid）
     */
    public static function resolveExpectedAppid(?SystemConfigService $cfg = null): string
    {
        $cfg = $cfg ?? new SystemConfigService();
        $mini = trim($cfg->getString('wx_miniapp_appid', ''));
        if ($mini !== '') {
            return $mini;
        }
        return trim($cfg->getString('wxpay_appid', ''));
    }

    public function createSelfMiniappPay(int $storeId, int $userId, int $orderId, string $wxCode): array
    {
        $session = (new WechatMiniappClient())->code2Session($wxCode);
        return $this->initiateWechatJsapiPayment(
            orderId: $orderId,
            expectedStoreId: $storeId,
            payMode: 'SELF_MINIAPP',
            payerUserId: $userId,
            payerOpenid: $session['openid'],
            payerUnionid: $session['unionid'],
            proxyTokenId: 0
        );
    }

    /**
     * 统一发起微信 JSAPI/小程序支付（自付 & 外部小程序代付复用）
     */
    public function initiateWechatJsapiPayment(
        int $orderId,
        ?int $expectedStoreId,
        string $payMode,
        int $payerUserId,
        string $payerOpenid,
        string $payerUnionid,
        int $proxyTokenId
    ): array {
        // V14.7 安全锁：随机唯一 Token + NX/EX + Lua 原子续租/释放 + Redis 故障 fail-closed
        $lockKey = "pay:order_lock:{$orderId}";
        $lockToken = $this->lock->acquire($lockKey, $this->paymentLockTtlSeconds);
        if ($lockToken === null) {
            throw new BusinessException(ErrorCode::DUPLICATE_REQUEST, '订单正在发起支付，请稍候重试');
        }

        try {
            $query = Db::name('orders')->where('id', $orderId);
            if ($expectedStoreId !== null) {
                $query->where('store_id', $expectedStoreId);
            }
            $order = $query->find();
            if (!$order) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '订单不存在');
            }
            if ($order['status'] !== 'PENDING_PAY' || $order['pay_status'] !== 'UNPAID') {
                throw new BusinessException(ErrorCode::ORDER_STATE_INVALID, '该订单已支付或已关闭，无需重复付款');
            }
            if (strtotime((string) $order['pay_expire_at']) <= time()) {
                throw new BusinessException(ErrorCode::ORDER_STATE_INVALID, '订单支付已超时，请重新下单');
            }

            $outTradeNo = 'PAY' . date('YmdHis') . strtoupper(bin2hex(random_bytes(5)));
            $sysCfg = new SystemConfigService();
            $appid = self::resolveExpectedAppid($sysCfg);
            $mchid = trim($sysCfg->getString('wxpay_mchid', ''));
            $notifyUrl = trim($sysCfg->getString('wxpay_pay_notify_url', ''));
            $amountStr = number_format((float) $order['payable_amount'], 2, '.', '');
            $totalFen = (int) round(((float) $amountStr) * 100);
            $timeExpireIso = date('c', strtotime((string) $order['pay_expire_at']));
            $now = date('Y-m-d H:i:s');

            $paymentId = (int) Db::name('payment_orders')->insertGetId([
                'out_trade_no'   => $outTradeNo,
                'order_id'       => $orderId,
                'order_no'       => (string) $order['order_no'],
                'store_id'       => (int) $order['store_id'],
                'pay_channel'    => 'WECHAT_V3',
                'pay_mode'       => $payMode,
                'proxy_token_id' => $proxyTokenId,
                'appid'          => $appid,
                'mchid'          => $mchid,
                'payer_user_id'  => $payerUserId,
                'payer_openid'   => $payerOpenid,
                'payer_unionid'  => $payerUnionid,
                'amount'         => $amountStr,
                'status'         => 'INIT',
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);

            // 调用微信下单前续租锁，若锁已失效立即中止防止并发重复下单
            if (!$this->lock->renew($lockKey, $lockToken, $this->paymentLockTtlSeconds)) {
                throw new BusinessException(ErrorCode::DUPLICATE_REQUEST, '支付并发锁已失效，请稍候重试');
            }

            $wxClient = $this->wxClient ?? new WechatPayV3Client();
            $prepay = $wxClient->jsapiPrepay(
                $appid,
                $outTradeNo,
                $totalFen,
                "B2B门店采购单 {$order['order_no']}",
                $payerOpenid,
                $notifyUrl,
                $timeExpireIso
            );

            Db::name('payment_orders')->where('id', $paymentId)->update([
                'prepay_id'  => $prepay['prepay_id'],
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            return [
                'payment_order_id' => $paymentId,
                'out_trade_no'     => $outTradeNo,
                'amount'           => $amountStr,
                'pay_params'       => $prepay['pay_params'],
            ];
        } finally {
            try {
                // Lua 原子比对 lock_token 释放，锁超时后旧 Worker 绝不误删新 Worker 的锁
                $this->lock->release($lockKey, $lockToken);
            } catch (\Throwable) {
            }
        }
    }

    /**
     * 处理微信支付 API v3 异步回调（验签解密后委托统一幂等入账引擎）
     */
    public function handlePayNotify(array $headers, string $rawBody): void
    {
        $verified = (new WechatPayV3Client())->verifyAndDecryptNotify($headers, $rawBody);
        $resource = (array) ($verified['resource'] ?? []);
        $this->settleVerifiedWechatTransaction($resource, 'WECHAT_NOTIFY');
    }

    /**
     * 统一支付成功幂等入账核心引擎（正常异步回调 + 主动查单对账补偿共用）
     * 严格遵循：
     * 1. 全局统一支付单成功状态为 SUCCESS（绝不混用 PAID）；
     * 2. 严格校验 trade_state、mchid、appid、out_trade_no 与应付金额（分）；
     * 3. 已 SUCCESS 的支付单重复回调/重复查单幂等直出，绝不改写状态；
     * 4. 仅当订单已由另一笔不同交易支付成功时才标记 DUPLICATE_PAID；
     * 5. 库存预占确认与订单状态日志仅在 PENDING_PAY -> PENDING_SHIP 有效跃迁时执行一次；
     * 6. ERP 推单入队失败时捕获异常不影响已落库的支付成功状态（保留 erp_order_syncs=PENDING 供重试）。
     */
    public function settleVerifiedWechatTransaction(array $resource, string $source = 'ACTIVE_QUERY'): array
    {
        if ((string) ($resource['trade_state'] ?? '') !== 'SUCCESS') {
            return ['settled' => false, 'reason' => 'TRADE_NOT_SUCCESS'];
        }

        $outTradeNo = trim((string) ($resource['out_trade_no'] ?? ''));
        $transactionId = trim((string) ($resource['transaction_id'] ?? ''));
        $payerTotalFen = (int) ($resource['amount']['total'] ?? $resource['amount']['payer_total'] ?? 0);
        if ($outTradeNo === '' || $payerTotalFen <= 0) {
            throw new BusinessException(ErrorCode::PAYMENT_FAILED, '微信交易报文缺少有效单号或支付金额');
        }

        // 统一校验商户号 mchid 与应用 appid（绝不允许在关键身份字段缺失时静默跳过）
        $cfg = new SystemConfigService();
        $expectedMchid = trim($cfg->getString('wxpay_mchid', ''));
        $expectedAppid = self::resolveExpectedAppid($cfg);
        $incomingMchid = trim((string) ($resource['mchid'] ?? ''));
        $incomingAppid = trim((string) ($resource['appid'] ?? ''));
        if ($expectedMchid === '' || $expectedAppid === '' || $incomingMchid === '' || $incomingAppid === '') {
            throw new BusinessException(ErrorCode::PAYMENT_FAILED, '微信支付关键身份字段(mchid/appid)缺失，拒绝入账');
        }
        if ($incomingMchid !== $expectedMchid) {
            throw new BusinessException(ErrorCode::PAYMENT_FAILED, '微信商户号 mchid 校验不匹配');
        }
        if ($incomingAppid !== $expectedAppid) {
            throw new BusinessException(ErrorCode::PAYMENT_FAILED, '微信应用 appid 校验不匹配');
        }

        $successTime = !empty($resource['success_time'])
            ? date('Y-m-d H:i:s', strtotime((string) $resource['success_time']) ?: time())
            : date('Y-m-d H:i:s');

        $result = ['settled' => false, 'idempotent' => false, 'duplicate' => false, 'status' => ''];
        $shouldPushErp = false;
        $erpOrderIdForQueue = 0;

        Db::transaction(function () use (
            $incomingMchid,
            $incomingAppid,
            $outTradeNo,
            $transactionId,
            $payerTotalFen,
            $successTime,
            $resource,
            $source,
            &$result,
            &$shouldPushErp,
            &$erpOrderIdForQueue
        ): void {
            $payment = Db::name('payment_orders')->where('out_trade_no', $outTradeNo)->lock(true)->find();
            if (!$payment) {
                Log::channel('payment')->error('PaymentOrderNotFound', ['out_trade_no' => $outTradeNo, 'source' => $source]);
                $result['reason'] = 'PAYMENT_ORDER_NOT_FOUND';
                return;
            }

            // 1. 已成功支付单幂等返回，绝不重复修改状态或误判为 DUPLICATE_PAID
            if ((string) $payment['status'] === self::PAY_ORDER_STATUS_SUCCESS) {
                $result = ['settled' => false, 'idempotent' => true, 'duplicate' => false, 'status' => self::PAY_ORDER_STATUS_SUCCESS];
                return;
            }

            // 2. 严格比对微信支付金额（分）与本地应付金额（分）
            $expectedFen = (int) round(((float) $payment['amount']) * 100);
            if ($payerTotalFen !== $expectedFen) {
                Log::channel('payment')->error('PaymentAmountMismatch', [
                    'out_trade_no' => $outTradeNo,
                    'expected_fen' => $expectedFen,
                    'actual_fen'   => $payerTotalFen,
                    'source'       => $source,
                ]);
                throw new BusinessException(ErrorCode::PAYMENT_FAILED, '微信支付金额与本地应付金额不一致');
            }

            $order = Db::name('orders')->where('id', (int) $payment['order_id'])->lock(true)->find();
            $now = date('Y-m-d H:i:s');
            $paidAmount = number_format($payerTotalFen / 100, 2, '.', '');

            // 2.1 校验支付单创建时落库的 appid/mchid 与当前回调/查单报文严格一致
            if (
                (!empty($payment['mchid']) && (string) $payment['mchid'] !== $incomingMchid)
                || (!empty($payment['appid']) && (string) $payment['appid'] !== $incomingAppid)
            ) {
                throw new BusinessException(ErrorCode::PAYMENT_FAILED, '支付单身份字段(appid/mchid)与微信交易报文不一致');
            }

            // 3. 订单不存在时严禁标记为 DUPLICATE_PAID，记录数据完整性异常并进入人工核查
            if (!$order) {
                Db::name('payment_orders')->where('id', (int) $payment['id'])->update([
                    'paid_amount'     => $paidAmount,
                    'transaction_id'  => $transactionId,
                    'status'          => self::PAY_ORDER_STATUS_MANUAL_CHECK,
                    'notify_verified' => 1,
                    'notify_raw_json' => json_encode($resource, JSON_UNESCAPED_UNICODE),
                    'paid_at'         => $successTime,
                    'updated_at'      => $now,
                ]);
                Db::name('erp_alert_records')->insert([
                    'alert_type'  => 'PAYMENT_ORDER_INTEGRITY',
                    'alert_level' => 'CRITICAL',
                    'biz_no'      => $outTradeNo,
                    'title'       => '支付入账异常：关联订单不存在，已转人工核查',
                    'detail'      => json_encode(['out_trade_no' => $outTradeNo, 'order_id' => $payment['order_id'], 'transaction_id' => $transactionId], JSON_UNESCAPED_UNICODE),
                    'status'      => 'OPEN',
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ]);
                $result = ['settled' => false, 'idempotent' => false, 'duplicate' => false, 'manual_check' => true, 'status' => self::PAY_ORDER_STATUS_MANUAL_CHECK];
                return;
            }

            // 3.1 若订单已取消（如超时释放库存后迟到回调），严禁复活订单或确认已释放库存，转人工核查/退款
            $ordStatus = (string) ($order['status'] ?? '');
            $ordStatusAlt = (string) ($order['order_status'] ?? '');
            if (in_array($ordStatus, ['CANCELLED', 'REFUNDED', 'CLOSED'], true) || in_array($ordStatusAlt, ['CANCELLED', 'REFUNDED', 'CLOSED'], true)) {
                Db::name('payment_orders')->where('id', (int) $payment['id'])->update([
                    'paid_amount'     => $paidAmount,
                    'transaction_id'  => $transactionId,
                    'status'          => self::PAY_ORDER_STATUS_MANUAL_CHECK,
                    'notify_verified' => 1,
                    'notify_raw_json' => json_encode($resource, JSON_UNESCAPED_UNICODE),
                    'paid_at'         => $successTime,
                    'updated_at'      => $now,
                ]);
                Db::name('erp_alert_records')->insert([
                    'alert_type'  => 'PAYMENT_LATE_ON_CANCELLED_ORDER',
                    'alert_level' => 'CRITICAL',
                    'biz_no'      => $outTradeNo,
                    'title'       => '已取消订单收到微信迟到支付成功通知，禁止复活订单，请人工核查退回',
                    'detail'      => json_encode(['order_id' => $order['id'], 'order_status' => $order['status'], 'transaction_id' => $transactionId], JSON_UNESCAPED_UNICODE),
                    'status'      => 'OPEN',
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ]);
                $result = ['settled' => false, 'idempotent' => false, 'duplicate' => false, 'manual_check' => true, 'late_on_terminal_order' => true, 'status' => self::PAY_ORDER_STATUS_MANUAL_CHECK];
                return;
            }

            // 4. 真实第二笔交易检测：仅当订单已支付且存在另一笔不同交易时才进入 DUPLICATE_PAID
            if ((string) ($order['pay_status'] ?? '') === 'PAID') {
                $alreadyPaidSameTx = $transactionId !== '' && (bool) Db::name('payment_orders')
                    ->where('order_id', (int) $payment['order_id'])
                    ->where('status', self::PAY_ORDER_STATUS_SUCCESS)
                    ->where('transaction_id', $transactionId)
                    ->find();
                if ($alreadyPaidSameTx) {
                    $result = ['settled' => false, 'idempotent' => true, 'duplicate' => false, 'status' => self::PAY_ORDER_STATUS_SUCCESS];
                    return;
                }
                Db::name('payment_orders')->where('id', (int) $payment['id'])->update([
                    'paid_amount'     => $paidAmount,
                    'transaction_id'  => $transactionId,
                    'status'          => self::PAY_ORDER_STATUS_DUPLICATE,
                    'notify_verified' => 1,
                    'notify_raw_json' => json_encode($resource, JSON_UNESCAPED_UNICODE),
                    'paid_at'         => $successTime,
                    'updated_at'      => $now,
                ]);
                Log::channel('payment')->warning('DuplicatePaymentDetected', [
                    'out_trade_no'   => $outTradeNo,
                    'transaction_id' => $transactionId,
                    'order_id'       => $payment['order_id'],
                    'source'         => $source,
                ]);
                $result = ['settled' => false, 'idempotent' => false, 'duplicate' => true, 'status' => self::PAY_ORDER_STATUS_DUPLICATE];
                return;
            }

            // 4. 更新支付单为全局唯一成功状态 SUCCESS
            Db::name('payment_orders')->where('id', (int) $payment['id'])->update([
                'paid_amount'     => $paidAmount,
                'transaction_id'  => $transactionId,
                'status'          => self::PAY_ORDER_STATUS_SUCCESS,
                'notify_verified' => 1,
                'notify_raw_json' => json_encode($resource, JSON_UNESCAPED_UNICODE),
                'paid_at'         => $successTime,
                'updated_at'      => $now,
            ]);

            // 5. 若为小程序代付，更新代付令牌状态并撤销其他活跃令牌
            if ((int) ($payment['proxy_token_id'] ?? 0) > 0) {
                Db::name('proxy_pay_tokens')->where('id', (int) $payment['proxy_token_id'])->update([
                    'status'                => 'PAID',
                    'payer_openid'          => (string) ($payment['payer_openid'] ?? ''),
                    'paid_payment_order_id' => (int) $payment['id'],
                    'updated_at'            => $now,
                ]);
            }
            Db::name('proxy_pay_tokens')
                ->where('order_id', (int) $order['id'])
                ->where('status', 'ACTIVE')
                ->update(['status' => 'REVOKED', 'updated_at' => $now]);

            // 6. 预占库存转为已确认占用（仅随本次有效跃迁执行一次）
            (new StockService())->confirmReservation((int) $order['id'], (string) $order['order_no']);

            // 7. 计算配送截单批次并更新主订单状态 -> PENDING_SHIP
            $batchInfo = (new DispatchBatchService())->resolveBatch((int) $order['primary_warehouse_id'], $successTime);
            $prevStatus = (string) ($order['status'] ?? 'PENDING_PAY');
            Db::name('orders')->where('id', (int) $order['id'])->update([
                'status'               => 'PENDING_SHIP',
                'order_status'         => 'PENDING_SHIP',
                'pay_status'           => 'PAID',
                'pay_mode'             => (string) ($payment['pay_mode'] ?? 'SELF'),
                'paid_amount'          => $paidAmount,
                'paid_at'              => $successTime,
                'cutoff_time_snapshot' => $batchInfo['cutoff_time'],
                'is_after_cutoff'      => $batchInfo['is_after_cutoff'],
                'dispatch_batch_date'  => $batchInfo['dispatch_batch_date'],
                'erp_push_status'      => 'NOT_PUSHED',
                'updated_at'           => $now,
            ]);

            if ($prevStatus !== 'PENDING_SHIP') {
                Db::name('order_status_logs')->insert([
                    'order_id'      => (int) $order['id'],
                    'store_id'      => (int) $order['store_id'],
                    'from_status'   => $prevStatus,
                    'to_status'     => 'PENDING_SHIP',
                    'action'        => $source === 'ACTIVE_QUERY' ? 'WECHAT_RECONCILE_SUCCESS' : 'WECHAT_PAY_SUCCESS',
                    'operator_type' => 'WECHAT',
                    'operator_id'   => 0,
                    'remark'        => sprintf(
                        '支付成功(%s/%s, 批次:%s, %s)',
                        (string) ($payment['pay_mode'] ?? 'SELF'),
                        $source,
                        $batchInfo['dispatch_batch_date'],
                        $batchInfo['is_after_cutoff'] === 1 ? '截单后顺延' : '截单前当日'
                    ),
                    'created_at'    => $now,
                ]);
            }

            // 8. 幂等写入 ERP 推单任务记录
            $existsSync = Db::name('erp_order_syncs')->where('order_id', (int) $order['id'])->find();
            if (!$existsSync) {
                Db::name('erp_order_syncs')->insert([
                    'order_id'        => (int) $order['id'],
                    'order_no'        => (string) $order['order_no'],
                    'store_id'        => (int) $order['store_id'],
                    'erp_platform'    => 'JUSHUITAN',
                    'sync_status'     => 'PENDING',
                    'retry_count'     => 0,
                    'max_retry_count' => 5,
                    'created_at'      => $now,
                    'updated_at'      => $now,
                ]);
            }

            $shouldPushErp = true;
            $erpOrderIdForQueue = (int) $order['id'];
            $result = ['settled' => true, 'idempotent' => false, 'duplicate' => false, 'status' => self::PAY_ORDER_STATUS_SUCCESS];
        });

        // 9. 事务提交后投递聚水潭异步推单队列（队列瞬时不可用不回滚已入账支付，留待定时补偿）
        if ($shouldPushErp && (new SystemConfigService())->getBool('erp_auto_push_order_on_paid', true)) {
            try {
                (new \app\integration\Jushuitan\Service\JushuitanOrderService())->enqueuePaidOrder($erpOrderIdForQueue);
            } catch (\Throwable $e) {
                Log::channel('erp')->error('EnqueueErpOrderAfterPayFailed', [
                    'order_id' => $erpOrderIdForQueue,
                    'source'   => $source,
                    'error'    => $e->getMessage(),
                ]);
                $result['erp_enqueue_error'] = $e->getMessage();
            }
        }

        return $result;
    }
}
