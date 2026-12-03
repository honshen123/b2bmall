<?php

declare(strict_types=1);

namespace app\common\exception;

use app\enum\ErrorCode;
use RuntimeException;

/**
 * 业务领域异常
 */
class BusinessException extends RuntimeException
{
    private ErrorCode $errorCode;
    private mixed $payload;
    private int $httpStatus;

    public function __construct(
        ErrorCode $errorCode,
        ?string $message = null,
        mixed $payload = null,
        int $httpStatus = 200
    ) {
        parent::__construct($message ?: $errorCode->defaultMessage(), $errorCode->value);
        $this->errorCode = $errorCode;
        $this->payload = $payload;
        $this->httpStatus = $httpStatus;
    }

    public function getErrorCode(): ErrorCode
    {
        return $this->errorCode;
    }

    public function getPayload(): mixed
    {
        return $this->payload;
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }
}
