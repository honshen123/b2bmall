<?php

declare(strict_types=1);

return [
    'default'      => 'file',
    'channels'     => [
        'file' => [
            'type'           => 'File',
            'path'           => runtime_path('log'),
            'single'         => false,
            'apart_level'    => ['error', 'warning', 'payment', 'erp', 'websocket'],
            'max_files'      => 30,
            'json'           => true,
            'realtime_write' => false,
        ],
        'payment' => [
            'type'           => 'File',
            'path'           => runtime_path('log/payment'),
            'max_files'      => 90,
            'json'           => true,
            'realtime_write' => true,
        ],
        'erp' => [
            'type'           => 'File',
            'path'           => runtime_path('log/erp'),
            'max_files'      => 90,
            'json'           => true,
            'realtime_write' => true,
        ],
        'websocket' => [
            'type'           => 'File',
            'path'           => runtime_path('log/websocket'),
            'max_files'      => 30,
            'json'           => true,
            'realtime_write' => true,
        ],
    ],
];
