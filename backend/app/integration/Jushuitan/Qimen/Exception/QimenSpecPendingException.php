<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Qimen\Exception;

use RuntimeException;

/**
 * 奇门官方接口规范待确认异常
 * 安全兜底：在用户提供聚水潭官方奇门 API 文档、签名规则与真实字段前，
 * 严禁发起未经验证的生产请求，统一由此异常阻断并记录提示。
 */
final class QimenSpecPendingException extends RuntimeException
{
}
