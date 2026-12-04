<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Client;

/**
 * 聚水潭新版 OpenAPI 统一响应值对象
 */
final class OpenApiResponse
{
    /** 聚水潭常见 Token 失效或未授权业务码（具体以官方实际返回为准，匹配后触发熔断/重授权核查） */
    private const TOKEN_ERROR_KEYWORDS = ['access_token', 'token', '授权已过期', '无效的token', '重新授权'];

    public function __construct(
        public readonly int $httpStatus,
        public readonly int $bizCode,
        public readonly string $bizMessage,
        public readonly mixed $data,
        public readonly string $rawBody,
        public readonly int $costMs
    ) {
    }

    public function isSuccess(): bool
    {
        return $this->httpStatus >= 200 && $this->httpStatus < 300 && $this->bizCode === 0;
    }

    public function isTokenInvalid(): bool
    {
        if ($this->bizCode === 0) {
            return false;
        }
        $lower = mb_strtolower($this->bizMessage);
        foreach (self::TOKEN_ERROR_KEYWORDS as $kw) {
            if (str_contains($lower, $kw)) {
                return true;
            }
        }
        return in_array($this->bizCode, [100, 101, 102, 401], true);
    }
}
