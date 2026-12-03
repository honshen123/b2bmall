<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Qimen\Dto;

/**
 * 奇门出站请求标准传输对象（协议无关封装）
 */
final class QimenRequestDTO
{
    public function __construct(
        public readonly string $operation,       // 内部操作标识: order_push | order_status | outbound_query | logistics_query
        public readonly string $bizType,         // 审计业务类型: ORDER | LOGISTICS | OUTBOUND | ITEM
        public readonly string $bizNo,           // 商城业务单号
        public readonly string $idempotencyKey,  // 全局幂等键
        public readonly array $internalPayload,  // 本商城标准领域数据结构（经 Mapper 转为官方奇门格式）
        public readonly array $meta = []         // 透传扩展元数据
    ) {
    }
}
