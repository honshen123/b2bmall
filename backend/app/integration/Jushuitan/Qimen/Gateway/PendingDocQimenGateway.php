<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Qimen\Gateway;

use app\integration\Jushuitan\Qimen\Contracts\JushuitanQimenGatewayInterface;
use app\integration\Jushuitan\Qimen\Dto\InternalOutboundSyncDTO;
use app\integration\Jushuitan\Qimen\Dto\QimenRequestDTO;
use app\integration\Jushuitan\Qimen\Dto\QimenResponseDTO;
use app\integration\Jushuitan\Qimen\Exception\QimenSpecPendingException;

/**
 * 奇门官方文档待确认安全占位网关
 * 在官方奇门 API 文档、签名规则及字段清单确认前，明确阻断一切未验证的外部请求。
 */
final class PendingDocQimenGateway implements JushuitanQimenGatewayInterface
{
    public function send(QimenRequestDTO $request): QimenResponseDTO
    {
        throw new QimenSpecPendingException(
            sprintf(
                '聚水潭奇门接口 [%s] 尚未接入官方协议实现：请先提供聚水潭官方奇门API文档、签名规范与测试环境参数，或将后台驱动切换为 mock 进行全链路演练。',
                $request->operation
            )
        );
    }

    public function verifyCallbackSignature(array $headers, array $queryParams, string $rawBody): bool
    {
        throw new QimenSpecPendingException('奇门入站回调验签算法待官方奇门文档确认后启用。');
    }

    public function parseInboundOutbound(string $rawBody): InternalOutboundSyncDTO
    {
        throw new QimenSpecPendingException('奇门入站出库报文字段映射待官方奇门文档确认后启用。');
    }

    public function buildCallbackAck(bool $success, string $message = 'OK'): array
    {
        return [
            'flag'    => $success ? 'success' : 'failure',
            'code'    => $success ? '0' : 'SPEC_PENDING',
            'message' => $message,
        ];
    }
}
