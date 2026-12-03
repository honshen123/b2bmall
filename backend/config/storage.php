<?php

declare(strict_types=1);

return [
    'driver'           => env('STORAGE.DRIVER', 'local'), // local | s3 (兼容 MinIO / 阿里云OSS)
    'local_root'       => root_path() . env('STORAGE.LOCAL_ROOT', 'runtime/storage/uploads'),
    'local_url_prefix' => rtrim((string) env('STORAGE.LOCAL_URL_PREFIX', '/uploads'), '/'),
    'max_image_bytes'  => (int) env('STORAGE.MAX_IMAGE_MB', 10) * 1024 * 1024,
    'max_video_bytes'  => (int) env('STORAGE.MAX_VIDEO_MB', 50) * 1024 * 1024,
    'allowed_image_mimes' => [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ],
    'allowed_video_mimes' => [
        'video/mp4'       => 'mp4',
        'video/quicktime' => 'mov',
    ],
    's3' => [
        'endpoint'   => env('STORAGE.OSS_ENDPOINT', ''),
        'bucket'     => env('STORAGE.OSS_BUCKET', ''),
        'region'     => env('STORAGE.OSS_REGION', 'cn-hangzhou'),
        'access_key' => env('STORAGE.OSS_ACCESS_KEY', ''),
        'secret_key' => env('STORAGE.OSS_SECRET_KEY', ''),
        'cdn_domain' => rtrim((string) env('STORAGE.OSS_CDN_DOMAIN', ''), '/'),
    ],
];
