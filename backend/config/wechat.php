<?php

declare(strict_types=1);

return [
    'miniapp' => [
        'appid'      => env('WECHAT.MINIAPP_APPID', ''),
        'app_secret' => env('WECHAT.MINIAPP_SECRET', ''),
        'api_base'   => 'https://api.weixin.qq.com',
        'timeout'    => 10,
    ],
    'sms' => [
        'code_ttl'       => 300, // 验证码有效期5分钟
        'send_interval'  => 60,  // 同手机号发送间隔60秒
        'debug_echo'     => (bool) env('APP_DEBUG', false),
    ],
];
