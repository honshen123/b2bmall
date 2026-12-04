<?php

declare(strict_types=1);

namespace app\controller\v1\miniapp;

use app\common\ApiResponse;
use app\common\Context;
use app\service\payment\PaymentExceptionService;
use app\service\payment\PaymentService;
use app\service\payment\WechatPayCapabilityService;
use app\validate\OrderPayValidate;
use think\facade\Db;
use think\Request;
use think\Response;

class PaymentController
{
    public function wxMiniappPay(Request $request): Response
    {
        (new WechatPayCapabilityService())->assertMiniappPayReady();
        $data = (new OrderPayValidate())->checkOrFail($request->post(), 'self_pay');
        $res = (new PaymentService())->createSelfMiniappPay(
            Context::requireStoreId(),
            Context::actorId(),
            (int) $data['order_id'],
            (string) $data['wx_code']
        );
        return ApiResponse::success($res, '预下单成功');
    }

    /**
     * 前端 wx.requestPayment 返回后安全轮询后端真实支付状态（绝不凭前端回调改状态）
     */
    public function queryStatus(string $outTradeNo): Response
    {
        return ApiResponse::success(
            (new PaymentExceptionService())->pollPaymentStatus(Context::requireStoreId(), $outTradeNo, true)
        );
    }

    /**
     * 当前门店支付与代付流水查询（严格 store_id 隔离）
     */
    public function listStorePayments(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(50, max(1, (int) $request->get('page_size', 20)));
        $q = Db::name('payment_orders')
            ->where('store_id', Context::requireStoreId())
            ->field('id,out_trade_no,order_id,order_no,pay_mode,amount,paid_amount,transaction_id,status,paid_at,created_at');

        $total = (int) (clone $q)->count();
        $list = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        return ApiResponse::paginated($list, $total, $page, $pageSize);
    }
}
