<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Qimen\Contracts;

use app\integration\Jushuitan\Qimen\Dto\InternalOrderPushDTO;
use app\integration\Jushuitan\Qimen\Dto\InternalOutboundSyncDTO;

/**
 * 商城内部 DTO <-> 聚水潭奇门官方报文双向映射契约
 * 严格约束：具体奇门 XML/JSON 字段名待官方奇门 API 文档提供后，在 OfficialQimenPayloadMapper 中逐一落地。
 */
interface QimenPayloadMapperInterface
{
    /** 将商城标准订单 DTO 映射为奇门订单推送请求体 */
    public function mapOrderPushPayload(InternalOrderPushDTO $order): array;

    /** 将奇门订单推送响应解析为标准化结果 ['success'=>bool, 'erp_order_no'=>string, 'error_code'=>string, 'error_msg'=>string] */
    public function parseOrderPushResponse(string $rawBody): array;

    /** 将奇门订单状态查询响应解析为标准化状态 ['erp_status'=>string, 'local_target_status'=>string, 'erp_order_no'=>string] */
    public function parseOrderStatusResponse(string $rawBody): array;

    /** 将奇门出库/物流回调或查询报文解析为 InternalOutboundSyncDTO */
    public function parseOutboundPayload(string $rawBody): InternalOutboundSyncDTO;
}
