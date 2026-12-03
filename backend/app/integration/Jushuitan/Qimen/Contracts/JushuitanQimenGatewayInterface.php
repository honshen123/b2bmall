<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Qimen\Contracts;

use app\integration\Jushuitan\Qimen\Dto\InternalOutboundSyncDTO;
use app\integration\Jushuitan\Qimen\Dto\QimenRequestDTO;
use app\integration\Jushuitan\Qimen\Dto\QimenResponseDTO;

/**
 * 聚水潭奇门网关统一适配接口
 * 支持三种实现无缝切换（后台动态配置 jst_qimen_driver）：
 * 1. pending  -> PendingDocQimenGateway（默认安全阻断，等待官方奇门文档确认）
 * 2. mock     -> MockQimenGateway（全链路联调与 PHPUnit 自动化测试）
 * 3. official -> OfficialQimenGateway（收到官方奇门文档后落地真实协议与签名）
 */
interface JushuitanQimenGatewayInterface
{
    /** 发送出站请求（推单、查状态、查出库、查物流） */
    public function send(QimenRequestDTO $request): QimenResponseDTO;

    /** 校验入站奇门回调签名 */
    public function verifyCallbackSignature(array $headers, array $queryParams, string $rawBody): bool;

    /** 解析入站奇门出库/物流回调为标准内部 DTO */
    public function parseInboundOutbound(string $rawBody): InternalOutboundSyncDTO;

    /** 生成符合奇门规范的回调成功/失败回执体 */
    public function buildCallbackAck(bool $success, string $message = 'OK'): array;
}
