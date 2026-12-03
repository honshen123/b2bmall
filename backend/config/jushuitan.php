<?php

declare(strict_types=1);

return [
    'env'                  => env('JUSHUITAN.ENV', 'prod'), // prod | sandbox
    'prod_base_url'        => 'https://openapi.jushuitan.com',
    'sandbox_base_url'     => 'https://dev-api.jushuitan.com',
    'connect_timeout'      => 5,
    'read_timeout'         => 15,
    'api_version'          => '2',
    'charset'              => 'utf-8',
    'rate_limit_per_sec'   => 5,
    'rate_limit_per_min'   => 100,
    // 库存可售口径配置（严禁直接用 qty 作为可售库存）
    'inventory'            => [
        'deduct_pick_lock'     => (bool) env('JUSHUITAN.DEDUCT_PICK_LOCK', false),
        'include_virtual_qty'  => (bool) env('JUSHUITAN.INCLUDE_VIRTUAL_QTY', false),
        'page_size'            => 30,
        'max_window_days'      => 7,
    ],
    // 售后默认退货仓类型（2=销退仓，需在ERP启用）
    'after_sale'           => [
        'default_warehouse_type' => (int) env('JUSHUITAN.AS_WAREHOUSE_TYPE', 2),
    ],
    // 消息推送安全配置
    'webhook'              => [
        'allowed_ips'          => array_filter(explode(',', (string) env('JUSHUITAN.WEBHOOK_IPS', ''))),
        'verify_legacy_sign'   => (bool) env('JUSHUITAN.VERIFY_LEGACY_SIGN', true),
    ],
];
