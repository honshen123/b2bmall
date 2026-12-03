<?php

declare(strict_types=1);

namespace app;

use app\common\ApiResponse;
use app\common\Context;
use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use think\exception\Handle;
use think\exception\HttpException;
use think\exception\ValidateException;
use think\facade\Log;
use think\Response;
use Throwable;

/**
 * 全局统一异常处理器
 */
class ExceptionHandle extends Handle
{
    protected $ignoreReport = [
        BusinessException::class,
        ValidateException::class,
    ];

    public function report(Throwable $exception): void
    {
        if ($this->isIgnoreReport($exception)) {
            return;
        }

        Log::error('UnhandledException', [
            'request_id' => Context::requestId(),
            'terminal'   => Context::terminal(),
            'actor_id'   => Context::actorId(),
            'store_id'   => Context::storeId(),
            'class'      => $exception::class,
            'message'    => $exception->getMessage(),
            'file'       => $exception->getFile(),
            'line'       => $exception->getLine(),
        ]);
    }

    public function render($request, Throwable $e): Response
    {
        if ($e instanceof BusinessException) {
            return ApiResponse::error(
                $e->getErrorCode(),
                $e->getMessage(),
                $e->getPayload(),
                $e->getHttpStatus()
            );
        }

        if ($e instanceof ValidateException) {
            return ApiResponse::error(
                ErrorCode::VALIDATION_FAILED,
                is_array($e->getError()) ? implode('; ', $e->getError()) : (string) $e->getError(),
                null,
                422
            );
        }

        if ($e instanceof HttpException) {
            $status = $e->getStatusCode();
            $code = $status === 404 ? ErrorCode::NOT_FOUND : ErrorCode::BAD_REQUEST;
            return ApiResponse::error($code, $e->getMessage() ?: $code->defaultMessage(), null, $status);
        }

        $debugData = $this->app->isDebug() ? [
            'exception' => $e::class,
            'message'   => $e->getMessage(),
            'file'      => $e->getFile() . ':' . $e->getLine(),
        ] : null;

        return ApiResponse::error(ErrorCode::INTERNAL_ERROR, null, $debugData, 500);
    }
}
