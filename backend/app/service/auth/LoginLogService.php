<?php

declare(strict_types=1);

namespace app\service\auth;

use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 三端登录安全审计日志服务
 */
final class LoginLogService
{
    public static function record(
        string $terminal,
        string $accountType,
        int $accountId,
        string $accountName,
        bool $success,
        string $failReason = '',
        string $ip = '',
        string $userAgent = ''
    ): void {
        try {
            Db::name('login_logs')->insert([
                'terminal'     => $terminal,
                'account_type' => $accountType,
                'account_id'   => $accountId,
                'account_name' => $accountName,
                'login_status' => $success ? 1 : 0,
                'fail_reason'  => substr($failReason, 0, 128),
                'ip'           => substr($ip, 0, 45),
                'user_agent'   => substr($userAgent, 0, 255),
                'created_at'   => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            Log::warning('WriteLoginLogFailed: ' . $e->getMessage());
        }
    }
}
