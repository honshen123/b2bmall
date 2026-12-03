<?php

declare(strict_types=1);

namespace app\controller\v1\callback;

use app\integration\Jushuitan\Legacy\JushuitanService;
use app\integration\Jushuitan\Qimen\Service\ErpApiLogService;
use app\integration\Jushuitan\Qimen\Service\ErpMonitorService;
use think\Request;
use think\Response;
use Throwable;

/**
 * 聚水潭奇门入站回调接收控制器（出库通知 / 物流单号回传 / 状态变更）
 */
final class JushuitanQimenCallbackController
{
    /**
     * POST /api/v1/callbacks/jushuitan/qimen/outbound
     */
    public function outboundNotify(Request $request): Response
    {
        $started = microtime(true);
        $rawBody = (string) $request->getContent();
        $headers = $request->header();
        $query = $request->get();

        $service = new JushuitanService();
        $gateway = $service->getGateway();
        $logger = new ErpApiLogService();

        try {
            if (!$gateway->verifyCallbackSignature($headers, $query, $rawBody)) {
                (new ErpMonitorService())->raiseAlert(
                    'CRITICAL',
                    'CALLBACK_SIGN_FAIL',
                    date('YmdHis'),
                    '聚水潭奇门出库回调验签失败',
                    '来源IP: ' . $request->ip()
                );
                $ack = $gateway->buildCallbackAck(false, 'SIGNATURE_INVALID');
                $logger->record('INBOUND', 'qimen:outbound_notify', 'OUTBOUND', '', $headers, $rawBody, 401, (string) json_encode($ack), false, 'SIGNATURE_INVALID', '验签失败', (int) round((microtime(true) - $started) * 1000));
                return json($ack, 401);
            }

            $dto = $gateway->parseInboundOutbound($rawBody);
            $result = $service->syncOutboundAndLogistics($dto, $rawBody);
            $ack = $gateway->buildCallbackAck(true, 'OK');

            $logger->record(
                'INBOUND',
                'qimen:outbound_notify',
                'OUTBOUND',
                $dto->orderNo,
                $headers,
                $rawBody,
                200,
                (string) json_encode($ack, JSON_UNESCAPED_UNICODE),
                true,
                '',
                '',
                (int) round((microtime(true) - $started) * 1000)
            );

            return json($ack, 200);
        } catch (Throwable $e) {
            $ack = $gateway->buildCallbackAck(false, $e->getMessage());
            $logger->record(
                'INBOUND',
                'qimen:outbound_notify',
                'OUTBOUND',
                '',
                $headers,
                $rawBody,
                500,
                (string) json_encode($ack, JSON_UNESCAPED_UNICODE),
                false,
                'CALLBACK_ERROR',
                $e->getMessage(),
                (int) round((microtime(true) - $started) * 1000)
            );
            return json($ack, 500);
        }
    }
}
