<?php

declare(strict_types=1);

namespace app\controller\v1\callback;

use app\service\aftersale\AfterSaleService;
use app\service\payment\PaymentService;
use think\facade\Log;
use think\Request;
use think\Response;
use Throwable;

/**
 * 微信支付 API v3 支付成功与退款成功回调入口
 */
class WechatPayCallbackController
{
    public function payNotify(Request $request): Response
    {
        try {
            (new PaymentService())->handlePayNotify($request->header(), $request->getInput());
            return json(['code' => 'SUCCESS', 'message' => '成功'], 200);
        } catch (Throwable $e) {
            Log::channel('payment')->error('WechatPayNotifyFailed', ['error' => $e->getMessage()]);
            return json(['code' => 'FAIL', 'message' => $e->getMessage()], 500);
        }
    }

    public function refundNotify(Request $request): Response
    {
        try {
            (new AfterSaleService())->handleRefundNotify($request->header(), $request->getInput());
            return json(['code' => 'SUCCESS', 'message' => '成功'], 200);
        } catch (Throwable $e) {
            Log::channel('payment')->error('WechatRefundNotifyFailed', ['error' => $e->getMessage()]);
            return json(['code' => 'FAIL', 'message' => $e->getMessage()], 500);
        }
    }
}
