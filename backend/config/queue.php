<?php

declare(strict_types=1);

return [
    'default'     => 'redis',
    'connections' => [
        'sync'  => [
            'type' => 'sync',
        ],
        'redis' => [
            'type'       => 'redis',
            'queue'      => 'default',
            'host'       => env('REDIS.HOST', '127.0.0.1'),
            'port'       => (int) env('REDIS.PORT', 6379),
            'password'   => env('REDIS.PASSWORD', ''),
            'select'     => (int) env('REDIS.QUEUE_SELECT', 1),
            'timeout'    => 5,
            'persistent' => false,
        ],
    ],
    'failed' => [
        'type'  => 'none',
        'table' => 'failed_jobs',
    ],
    // 业务专用队列命名约定
    'channels' => [
        'erp_push'      => 'b2b_erp_push',
        'stock_release' => 'b2b_stock_release',
        'notify'        => 'b2b_notify',
    ],
];
