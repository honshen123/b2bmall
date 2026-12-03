<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Qimen\Gateway;

use app\integration\Jushuitan\Qimen\Contracts\JushuitanQimenGatewayInterface;
use app\integration\Jushuitan\Qimen\Dto\InternalOutboundSyncDTO;
use app\integration\Jushuitan\Qimen\Dto\QimenRequestDTO;
use app\integration\Jushuitan\Qimen\Dto\QimenResponseDTO;

/**
 * 聚水潭奇门全链路联调 Mock 网关（仅用于测试环境与 PHPUnit 自动化验证）
 * 支持通过订单备注或测试指令触发：正常推单成功、模拟网络超时重试、模拟业务拒单死信、模拟出库回传。
 */
final class MockQimenGateway implements JushuitanQimenGatewayInterface
{
    public int $callCount = 0;

    /** @var callable|null 可由测试用例注入自定义响应模拟器 */
    private $handler;

    public function __construct(?callable $handler = null)
    {
        $this->handler = $handler;
    }

    public function send(QimenRequestDTO $request): QimenResponseDTO
    {
        $this->callCount++;
        $started = microtime(true);

        if ($this->handler !== null) {
            return ($this->handler)($request, $this->callCount);
        }

        $remark = (string) ($request->internalPayload['buyer_remark'] ?? '');
        $rawReq = (string) json_encode($request->internalPayload, JSON_UNESCAPED_UNICODE);

        // 支持联调测试通过订单备注触发失败重试演练
        if (str_contains($remark, '[MOCK_TIMEOUT]')) {
            return new QimenResponseDTO(
                success: false,
                httpStatus: 504,
                errorCode: 'MOCK_GATEWAY_TIMEOUT',
                errorMessage: '模拟奇门网关超时（可自动重试）',
                retryable: true,
                rawRequest: $rawReq,
                rawResponse: '{"mock":"timeout"}',
                costMs: (int) round((microtime(true) - $started) * 1000)
            );
        }

        if (str_contains($remark, '[MOCK_REJECT]')) {
            return new QimenResponseDTO(
                success: false,
                httpStatus: 200,
                errorCode: 'MOCK_BIZ_REJECT',
                errorMessage: '模拟ERP业务校验失败（须人工介入）',
                retryable: false,
                rawRequest: $rawReq,
                rawResponse: '{"mock":"biz_reject"}',
                costMs: (int) round((microtime(true) - $started) * 1000)
            );
        }

        $erpOrderNo = 'MOCK_ERP_' . strtoupper(substr(md5($request->bizNo), 0, 10));
        $mockResp = [
            'mock_mode'    => true,
            'operation'    => $request->operation,
            'biz_no'       => $request->bizNo,
            'erp_order_no' => $erpOrderNo,
            'erp_status'   => 'WAIT_SHIP',
        ];

        return new QimenResponseDTO(
            success: true,
            httpStatus: 200,
            erpOrderNo: $erpOrderNo,
            normalizedData: $mockResp,
            rawRequest: $rawReq,
            rawResponse: (string) json_encode($mockResp, JSON_UNESCAPED_UNICODE),
            costMs: max(1, (int) round((microtime(true) - $started) * 1000))
        );
    }

    public function verifyCallbackSignature(array $headers, array $queryParams, string $rawBody): bool
    {
        // Mock 模式校验测试头 X-Mock-Qimen-Sign，防止无校验裸跑
        $sig = (string) ($headers['x-mock-qimen-sign'] ?? $headers['X-Mock-Qimen-Sign'] ?? '');
        return $sig !== '' && hash_equals(hash('sha256', $rawBody), $sig);
    }

    public function parseInboundOutbound(string $rawBody): InternalOutboundSyncDTO
    {
        $data = json_decode($rawBody, true) ?: [];
        return new InternalOutboundSyncDTO(
            eventId: (string) ($data['event_id'] ?? ('MOCK_EVT_' . md5($rawBody))),
            orderNo: (string) ($data['order_no'] ?? ''),
            erpOrderNo: (string) ($data['erp_order_no'] ?? ''),
            erpOutboundNo: (string) ($data['erp_outbound_no'] ?? ''),
            erpWarehouseCode: (string) ($data['erp_warehouse_code'] ?? 'WH_DEFAULT'),
            erpLogisticsCode: (string) ($data['erp_logistics_code'] ?? 'SF'),
            erpLogisticsCompany: (string) ($data['erp_logistics_company'] ?? '顺丰速运'),
            trackingNo: (string) ($data['tracking_no'] ?? ''),
            subTrackingNos: (array) ($data['sub_tracking_nos'] ?? []),
            isAllShipped: (bool) ($data['is_all_shipped'] ?? true),
            shippedAt: (string) ($data['shipped_at'] ?? date('Y-m-d H:i:s')),
            shippedItems: (array) ($data['shipped_items'] ?? []),
            traces: (array) ($data['traces'] ?? [])
        );
    }

    public function buildCallbackAck(bool $success, string $message = 'OK'): array
    {
        return [
            'mock_ack' => true,
            'success'  => $success,
            'message'  => $message,
        ];
    }
}
