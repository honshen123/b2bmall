<?php

declare(strict_types=1);

return [
    'host'              => env('WEBSOCKET.HOST', '0.0.0.0'),
    'port'              => (int) env('WEBSOCKET.PORT', 2346),
    'worker_count'      => (int) env('WEBSOCKET.WORKER_COUNT', 2),
    'heartbeat_seconds' => (int) env('WEBSOCKET.HEARTBEAT_SECONDS', 55),
    'pubsub_channel'    => env('REDIS.WS_PUBSUB_CHANNEL', 'b2b_mall:ws:broadcast'),
];
