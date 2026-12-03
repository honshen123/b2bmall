<?php

declare(strict_types=1);

namespace app\service\payment;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use app\integration\wechat\WechatMiniappClient;
use app\service\system\SystemConfigService;
use think\facade\Db;

/**
 * 微信小程序代付服务（规则4：一期小程序代付，付款人无需门店会员身份，与门店账号完全解耦）
 */
final class ProxyPayService
{
    public function createToken(int $storeId, int $userId, int $orderId, string $shareMessage = ''): array
    {
        if (!(new SystemConfigService())->getBool('proxy_pay_miniapp_enabled', true)) {
            throw new BusinessException(ErrorCode::FORBIDDEN, '微信小程序代付功能未开启');
        }

        $order = Db::name('orders')
            ->where('id', $orderId)
            ->where('store_id', $storeId)
            ->find();

        if (!$order) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '订单不存在');
        }
        if ($order['status'] !== 'PENDING_PAY' || $order['pay_status'] !== 'UNPAID') {
            throw new BusinessException(ErrorCode::ORDER_STATE_INVALID, '仅待付款订单可发起找人代付');
        }

        $orderExpireTs = strtotime((string) $order['pay_expire_at']);
        if ($orderExpireTs <= time()) {
            throw new BusinessException(ErrorCode::ORDER_STATE_INVALID, '订单已超过支付有效期');
        }

        $ttlMinutes = max(1, (new SystemConfigService())->getInt('proxy_pay_expire_minutes', 15));
        $expireTs = min($orderExpireTs, time() + $ttlMinutes * 60);
        $token = bin2hex(random_bytes(24));
        $now = date('Y-m-d H:i:s');

        Db::name('proxy_pay_tokens')->insert([
            'token'             => $token,
            'order_id'          => $orderId,
            'order_no'          => (string) $order['order_no'],
            'store_id'          => $storeId,
            'initiator_user_id' => $userId,
            'channel_type'      => 'MINIAPP',
            'share_message'     => $shareMessage ?: '请帮忙支付本店采购货款',
            'status'            => 'ACTIVE',
            'expire_at'         => date('Y-m-d H:i:s', $expireTs),
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);

        return [
            'token'         => $token,
            'miniapp_path'  => "/pages/payment/proxy-pay?token={$token}",
            'share_path'    => "/pages/payment/proxy-pay?token={$token}",
            'expire_at'     => date('Y-m-d H:i:s', $expireTs),
            'order_no'      => (string) $order['order_no'],
            'payable_amount'=> (string) $order['payable_amount'],
        ];
    }

    /**
     * 外部代付人查看脱敏订单摘要（不要求门店会员登录，不泄露门店隐私）
     */
    public function inspectToken(string $token): array
    {
        $row = Db::name('proxy_pay_tokens')->where('token', $token)->find();
        if (!$row) {
            throw new BusinessException(ErrorCode::PROXY_PAY_INVALID);
        }

        Db::name('proxy_pay_tokens')->where('id', (int) $row['id'])->inc('view_count')->update();

        $order = Db::name('orders')
            ->field('id,order_no,store_id,status,pay_status,total_qty,payable_amount,pay_expire_at')
            ->where('id', (int) $row['order_id'])
            ->find();

        $storeName = (string) Db::name('stores')->where('id', (int) $row['store_id'])->value('name', '合作门店');
        $isExpired = strtotime((string) $row['expire_at']) <= time();

        return [
            'token'          => $token,
            'status'         => ($row['status'] === 'ACTIVE' && $isExpired) ? 'EXPIRED' : (string) $row['status'],
            'expire_at'      => (string) $row['expire_at'],
            'share_message'  => (string) $row['share_message'],
            'store_name'     => $storeName,
            'order_no'       => (string) ($order['order_no'] ?? $row['order_no']),
            'total_qty'      => (int) ($order['total_qty'] ?? 0),
            'payable_amount' => (string) ($order['payable_amount'] ?? '0.00'),
            'can_pay'        => ($row['status'] === 'ACTIVE' && !$isExpired && $order && $order['status'] === 'PENDING_PAY') ? 1 : 0,
        ];
    }

    /**
     * 外部代付人完成微信身份授权并发起小程序代付
     */
    public function payByToken(string $token, string $wxCode, string $payerNickname = ''): array
    {
        $row = Db::name('proxy_pay_tokens')->where('token', $token)->find();
        if (!$row || $row['status'] !== 'ACTIVE' || strtotime((string) $row['expire_at']) <= time()) {
            throw new BusinessException(ErrorCode::PROXY_PAY_INVALID, '代付链接已失效或已完成支付');
        }

        $session = (new WechatMiniappClient())->code2Session($wxCode);
        if ($payerNickname !== '') {
            Db::name('proxy_pay_tokens')->where('id', (int) $row['id'])->update([
                'payer_nickname' => mb_substr($payerNickname, 0, 64),
                'updated_at'     => date('Y-m-d H:i:s'),
            ]);
        }

        return (new PaymentService())->initiateWechatJsapiPayment(
            orderId: (int) $row['order_id'],
            expectedStoreId: (int) $row['store_id'],
            payMode: 'PROXY_MINIAPP',
            payerUserId: 0, // 外部代付人非门店会员，身份严格解耦
            payerOpenid: $session['openid'],
            payerUnionid: $session['unionid'],
            proxyTokenId: (int) $row['id']
        );
    }
}
