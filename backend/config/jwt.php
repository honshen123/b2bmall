<?php

declare(strict_types=1);

return [
    'secret'            => env('JWT.SECRET', ''),
    'issuer'            => env('JWT.ISSUER', 'b2b-mall-api'),
    'algo'              => 'HS256',
    'leeway'            => 30,
    'blacklist_prefix'  => 'jwt:blacklist:',
    'ttl'               => [
        'MINIAPP' => (int) env('JWT.MINIAPP_TTL', 604800),
        'H5'      => (int) env('JWT.H5_TTL', 43200),
        'ADMIN'   => (int) env('JWT.ADMIN_TTL', 28800),
    ],
];
