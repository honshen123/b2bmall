<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Qimen\Dto;

/**
 * 奇门接口统一响应传输对象
 */
final class QimenResponseDTO
{
    public function __construct(
        public readonly bool $success,
        public readonly int $httpStatus,
        public readonly string $errorCode = '',
        public readonly string $errorMessage = '',
        public readonly bool $retryable = false,
        public readonly string $erpOrderNo = '',
        public readonly array $normalizedData = [],
        public readonly string $rawRequest = '',
        public readonly string $rawResponse = '',
        public readonly int $costMs = 0
    ) {
    }
}
