<?php

declare(strict_types=1);

return [
    'mchid'              => env('WECHAT_PAY.MCHID', ''),
    'serial_no'          => env('WECHAT_PAY.SERIAL_NO', ''),
    'private_key_path'   => env('WECHAT_PAY.PRIVATE_KEY_PATH', ''),
    'api_v3_key'         => env('WECHAT_PAY.API_V3_KEY', ''),
    'platform_cert_path' => env('WECHAT_PAY.PLATFORM_CERT_PATH', ''),
    'pay_notify_url'     => env('WECHAT_PAY.PAY_NOTIFY_URL', ''),
    'refund_notify_url'  => env('WECHAT_PAY.REFUND_NOTIFY_URL', ''),
    'api_base'           => 'https://api.mch.weixin.qq.com',
    'timeout'            => 15,
];
