<?php

declare(strict_types=1);

return [
    'commands' => [
        'ws:cart-sync'  => \app\command\WebsocketServerCommand::class,
        'ws:serve'      => \app\command\WebsocketServerCommand::class,
        'pay:reconcile' => \app\command\ReconcilePaymentsCommand::class,
        'cart:expire'   => \app\command\ExpireStaleCartsCommand::class,
    ],
];
