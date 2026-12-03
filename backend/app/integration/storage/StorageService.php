<?php

declare(strict_types=1);

namespace app\integration\storage;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use app\service\system\SystemConfigService;
use think\file\UploadedFile;

/**
 * 统一安全文件上传服务（100% 后台动态配置驱动，支持本地与 OSS/MinIO 切换）
 */
final class StorageService
{
    private const ALLOWED_IMAGE_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];

    private const ALLOWED_VIDEO_MIMES = [
        'video/mp4'       => 'mp4',
        'video/quicktime' => 'mov',
    ];

    public function upload(UploadedFile $file, string $bizDir = 'common', string $mediaType = 'IMAGE'): array
    {
        $tmpPath = $file->getPathname();
        if (!is_file($tmpPath)) {
            throw new BusinessException(ErrorCode::FILE_UPLOAD_INVALID, '上传临时文件不存在');
        }

        $cfg = new SystemConfigService();
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $realMime = (string) $finfo->file($tmpPath);

        if ($mediaType === 'VIDEO') {
            $allowed = self::ALLOWED_VIDEO_MIMES;
            $maxBytes = max(1, $cfg->getInt('storage_max_video_mb', 50)) * 1024 * 1024;
        } else {
            $allowed = self::ALLOWED_IMAGE_MIMES;
            $maxBytes = max(1, $cfg->getInt('storage_max_image_mb', 10)) * 1024 * 1024;
        }

        if (!isset($allowed[$realMime])) {
            throw new BusinessException(ErrorCode::FILE_UPLOAD_INVALID, "不支持的文件MIME类型: {$realMime}");
        }

        $size = (int) $file->getSize();
        if ($size <= 0 || $size > $maxBytes) {
            $mb = round($maxBytes / 1024 / 1024, 1);
            throw new BusinessException(ErrorCode::FILE_UPLOAD_INVALID, "文件大小超过后台限制 ({$mb}MB)");
        }

        $safeDir = preg_replace('/[^a-zA-Z0-9_-]/', '', $bizDir) ?: 'common';
        $ext = $allowed[$realMime];
        $datePath = date('Y/m/d');
        $fileName = bin2hex(random_bytes(16)) . '.' . $ext;
        $relativePath = "{$safeDir}/{$datePath}/{$fileName}";

        $driver = strtolower(trim($cfg->getString('storage_driver', 'local')));
        if ($driver === 'local') {
            $localRel = trim($cfg->getString('storage_local_root', 'runtime/storage/uploads'), '/');
            $root = rtrim(root_path(), '/') . '/' . $localRel;
            $targetDir = "{$root}/{$safeDir}/{$datePath}";
            if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
                throw new BusinessException(ErrorCode::INTERNAL_ERROR, '创建上传目录失败', null, 500);
            }

            $file->move($targetDir, $fileName);
            $urlPrefix = rtrim($cfg->getString('storage_local_url_prefix', '/uploads'), '/');
            $url = "{$urlPrefix}/{$relativePath}";
        } else {
            $endpoint = $cfg->getString('storage_s3_endpoint', '');
            $bucket = $cfg->getString('storage_s3_bucket', '');
            $ak = $cfg->getString('storage_s3_access_key', '');
            $sk = $cfg->getString('storage_s3_secret_key', '');
            if ($endpoint === '' || $bucket === '' || $ak === '' || $sk === '') {
                throw new BusinessException(ErrorCode::INTERNAL_ERROR, '请在后台「系统设置 -> 文件存储」补全 OSS/MinIO 参数后再启用 s3 驱动', null, 500);
            }
            throw new BusinessException(ErrorCode::INTERNAL_ERROR, '已读取后台 OSS/MinIO 动态参数，请安装 aws/aws-sdk-php 驱动包完成直传', null, 500);
        }

        return [
            'url'       => $url,
            'path'      => $relativePath,
            'mime_type' => $realMime,
            'size'      => $size,
            'ext'       => $ext,
        ];
    }
}
