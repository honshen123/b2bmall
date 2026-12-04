<?php

declare(strict_types=1);

namespace app\common;

use app\enum\ErrorCode;
use think\Response;

/**
 * 全局统一 RESTful API 响应封装
 */
final class ApiResponse
{
    public static function success(mixed $data = null, string $message = 'ok', int $httpStatus = 200): Response
    {
        return json([
            'code'       => ErrorCode::SUCCESS->value,
            'message'    => $message,
            'data'       => $data,
            'request_id' => Context::requestId(),
            'timestamp'  => time(),
        ], $httpStatus);
    }

    public static function paginated(array $items, int $total, int $page, int $pageSize): Response
    {
        return self::success([
            'list'      => $items,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
            'has_more'  => ($page * $pageSize) < $total,
        ]);
    }

    public static function error(
        ErrorCode $code,
        ?string $message = null,
        mixed $data = null,
        int $httpStatus = 200
    ): Response {
        return json([
            'code'       => $code->value,
            'message'    => $message ?: $code->defaultMessage(),
            'data'       => $data,
            'request_id' => Context::requestId(),
            'timestamp'  => time(),
        ], $httpStatus);
    }
}
