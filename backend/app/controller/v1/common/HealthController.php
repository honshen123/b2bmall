<?php

declare(strict_types=1);

namespace app\controller\v1\common;

use app\common\ApiResponse;
use think\facade\Cache;
use think\facade\Db;
use think\Response;
use Throwable;

/**
 * 系统健康检查接口（验证 PHP 8.3、MySQL 8 与 Redis 7 连通性）
 */
class HealthController
{
    public function check(): Response
    {
        $mysqlOk = false;
        $redisOk = false;

        try {
            Db::query('SELECT 1');
            $mysqlOk = true;
        } catch (Throwable) {
            $mysqlOk = false;
        }

        try {
            $pong = Cache::store('redis')->handler()->ping();
            $redisOk = ($pong === true || $pong === '+PONG' || $pong === 'PONG');
        } catch (Throwable) {
            $redisOk = false;
        }

        return ApiResponse::success([
            'service'     => 'b2b-mall-backend',
            'api_version' => 'v1',
            'php_version' => PHP_VERSION,
            'mysql'       => $mysqlOk ? 'up' : 'down',
            'redis'       => $redisOk ? 'up' : 'down',
            'server_time' => date('Y-m-d H:i:s'),
        ]);
    }
}
