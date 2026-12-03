<?php

declare(strict_types=1);

namespace app\validate;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use think\Validate;

/**
 * 统一请求参数验证基类
 */
abstract class BaseValidate extends Validate
{
    public function checkOrFail(array $data, ?string $scene = null): array
    {
        if ($scene !== null) {
            $this->scene($scene);
        }

        if (!$this->check($data)) {
            $error = $this->getError();
            $message = is_array($error) ? implode('; ', $error) : (string) $error;
            throw new BusinessException(ErrorCode::VALIDATION_FAILED, $message, null, 422);
        }

        return $data;
    }
}
