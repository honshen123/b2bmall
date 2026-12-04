<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

$app = new \think\App(dirname(__DIR__));
$app->initialize();

if (strlen((string) $app->env->get('CRYPTO.APP_KEY', '')) < 16) {
    $app->env->set([
        'CRYPTO_APP_KEY' => getenv('CRYPTO_APP_KEY') ?: 'unit_test_aes256_gcm_key_32bytes',
    ]);
}
if (strlen((string) $app->env->get('JWT.SECRET', '')) < 32) {
    $app->env->set([
        'JWT_SECRET' => getenv('JWT_SECRET') ?: 'unit_test_jwt_secret_key_must_be_32_bytes_long',
    ]);
}
