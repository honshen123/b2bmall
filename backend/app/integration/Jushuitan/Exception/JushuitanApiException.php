<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Exception;

use RuntimeException;
use Throwable;

/**
 * 聚水潭新版 OpenAPI 通信与业务异常
 * 显式区分 HTTP 状态码、业务响应 code、网络超时与 Token 失效，便于上层做超时核实与熔断
 */
final class JushuitanApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $apiPath = '',
        public readonly int $httpStatus = 0,
        public readonly string $bizCode = '',
        public readonly bool $isTimeout = false,
        public readonly bool $isTokenError = false,
        public readonly string $rawBody = '',
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $httpStatus, $previous);
    }
}
