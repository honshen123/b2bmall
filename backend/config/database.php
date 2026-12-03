<?php

declare(strict_types=1);

return [
    'default' => env('DATABASE.DRIVER', 'mysql'),
    'time_query_rule' => [],
    'auto_timestamp' => 'datetime',
    'datetime_format' => 'Y-m-d H:i:s',
    'connections' => [
        'mysql' => [
            'type'            => env('DATABASE.TYPE', 'mysql'),
            'hostname'        => env('DATABASE.HOSTNAME', '127.0.0.1'),
            'database'        => env('DATABASE.DATABASE', 'b2b_mall'),
            'username'        => env('DATABASE.USERNAME', 'root'),
            'password'        => env('DATABASE.PASSWORD', ''),
            'hostport'        => env('DATABASE.HOSTPORT', '3306'),
            'params'          => [
                \PDO::ATTR_EMULATE_PREPARES => false,
                \PDO::ATTR_STRINGIFY_FETCHES => false,
            ],
            'charset'         => env('DATABASE.CHARSET', 'utf8mb4'),
            'prefix'          => env('DATABASE.PREFIX', ''),
            'deploy'          => 0,
            'rw_separate'     => false,
            'master_num'      => 1,
            'fields_strict'   => true,
            'break_reconnect' => true,
            'trigger_sql'     => env('APP_DEBUG', false),
            'fields_cache'    => !env('APP_DEBUG', false),
        ],
    ],
];
