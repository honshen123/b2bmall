<?php

declare(strict_types=1);

namespace app\controller\v1\common;

use app\common\ApiResponse;
use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use app\integration\storage\StorageService;
use think\Request;
use think\Response;

/**
 * 统一安全文件上传控制器（供小程序/H5/PC后台上传营业执照、商品图、售后凭证与财务打款回单）
 */
class UploadController
{
    public function upload(Request $request): Response
    {
        $file = $request->file('file');
        if ($file === null) {
            throw new BusinessException(ErrorCode::FILE_UPLOAD_INVALID, '请选择需要上传的文件(字段名: file)');
        }

        $bizDir = (string) $request->post('biz_dir', 'common');
        $mediaType = strtoupper((string) $request->post('media_type', 'IMAGE'));

        $result = (new StorageService())->upload($file, $bizDir, $mediaType);
        return ApiResponse::success($result, '上传成功');
    }
}
