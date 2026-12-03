<?php

declare(strict_types=1);

return [
    'default' => 'redis',
    'stores'  => [
        'redis' => [
            'type'       => 'redis',
            'host'       => env('REDIS.HOST', '127.0.0.1'),
            'port'       => (int) env('REDIS.PORT', 6379),
            'password'   => env('REDIS.PASSWORD', ''),
            'select'     => (int) env('REDIS.SELECT', 0),
            'timeout'    => 3.0,
            'expire'     => 0,
            'persistent' => false,
            'prefix'     => 'b2b_mall:',
        ],
        'file' => [
            'type'   => 'File',
            'path'   => runtime_path('cache'),
            'prefix' => '',
            'expire' => 0,
        ],
    ],
];
