<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Exception;

use RuntimeException;

/**
 * 聚水潭新版 OpenAPI 授权与 Token 管理异常（熔断、需重新授权、分布式锁超时等）
 */
final class JushuitanTokenException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $reasonCode = 'TOKEN_ERROR',
        public readonly bool $reauthRequired = false
    ) {
        parent::__construct($message);
    }
}
