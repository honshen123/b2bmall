<?php

declare(strict_types=1);

namespace app\service\auth;

use app\service\system\SystemConfigService;
use app\common\exception\BusinessException;
use app\common\service\JwtService;
use app\enum\ErrorCode;
use app\integration\wechat\WechatMiniappClient;
use think\facade\Cache;
use think\facade\Db;

/**
 * 微信小程序端认证服务（手机号登录、微信授权登录与手机号绑定）
 */
final class MiniappAuthService
{
    public function sendSmsCode(string $mobile): array
    {
        $limitKey = "sms:limit:{$mobile}";
        if (Cache::store('redis')->get($limitKey)) {
            throw new BusinessException(ErrorCode::TOO_MANY_REQUESTS, '验证码发送过于频繁，请60秒后再试', null, 429);
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $sysCfg = new SystemConfigService();
        $ttl = $sysCfg->getInt('sms_code_ttl_seconds', 300);
        $interval = $sysCfg->getInt('sms_send_interval_seconds', 60);

        Cache::store('redis')->set("sms:code:{$mobile}", $code, $ttl);
        Cache::store('redis')->set($limitKey, '1', $interval);

        // 生产环境对接阿里云/腾讯云短信服务商 SDK 发送
        $result = ['expires_in' => $ttl];
        if ($sysCfg->getBool('sms_debug_echo', false)) {
            $result['debug_code'] = $code;
        }
        return $result;
    }

    public function mobileLogin(string $mobile, string $smsCode, string $ip, string $ua): array
    {
        $this->verifySmsCode($mobile, $smsCode);

        $user = Db::name('users')
            ->where('mobile', $mobile)
            ->whereNull('deleted_at')
            ->find();

        $now = date('Y-m-d H:i:s');
        if (!$user) {
            $userId = (int) Db::name('users')->insertGetId([
                'store_id'      => 0,
                'mobile'        => $mobile,
                'nickname'      => '门店用户' . substr($mobile, -4),
                'role_type'     => 1,
                'status'        => 1,
                'last_login_at' => $now,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);
            $user = (array) Db::name('users')->where('id', $userId)->find();
        } else {
            if ((int) $user['status'] !== 1) {
                LoginLogService::record('MINIAPP', 'USER', (int) $user['id'], $mobile, false, '账号已禁用', $ip, $ua);
                throw new BusinessException(ErrorCode::FORBIDDEN, '该门店账号已被禁用', null, 403);
            }
            Db::name('users')->where('id', (int) $user['id'])->update(['last_login_at' => $now]);
        }

        LoginLogService::record('MINIAPP', 'USER', (int) $user['id'], $mobile, true, '', $ip, $ua);
        return $this->buildUserAuthPayload((array) $user);
    }

    public function wxLogin(string $wxCode, string $ip, string $ua): array
    {
        $session = (new WechatMiniappClient())->code2Session($wxCode);
        $bind = Db::name('user_wechat_binds')
            ->where('appid', $session['appid'])
            ->where('openid', $session['openid'])
            ->find();

        if ($bind) {
            $user = Db::name('users')
                ->where('id', (int) $bind['user_id'])
                ->whereNull('deleted_at')
                ->find();

            if ($user) {
                if ((int) $user['status'] !== 1) {
                    LoginLogService::record('MINIAPP', 'USER', (int) $user['id'], (string) $user['mobile'], false, '账号已禁用', $ip, $ua);
                    throw new BusinessException(ErrorCode::FORBIDDEN, '该门店账号已被禁用', null, 403);
                }
                Db::name('users')->where('id', (int) $user['id'])->update(['last_login_at' => date('Y-m-d H:i:s')]);
                LoginLogService::record('MINIAPP', 'USER', (int) $user['id'], (string) $user['mobile'], true, '', $ip, $ua);

                return array_merge(['need_bind_mobile' => false], $this->buildUserAuthPayload((array) $user));
            }
        }

        // 未绑定手机号，签发 10 分钟有效的临时绑定票据
        $bindTicket = bin2hex(random_bytes(24));
        Cache::store('redis')->set("wx:bind_ticket:{$bindTicket}", [
            'appid'   => $session['appid'],
            'openid'  => $session['openid'],
            'unionid' => $session['unionid'],
        ], 600);

        return [
            'need_bind_mobile' => true,
            'bind_ticket'      => $bindTicket,
            'expires_in'       => 600,
        ];
    }

    /**
     * 微信授权后绑定手机号（支持微信一键手机号 phone_code 或 手机号+短信验证码）
     */
    public function wxBindMobile(
        string $bindTicket,
        ?string $phoneCode,
        ?string $mobile,
        ?string $smsCode,
        string $ip,
        string $ua
    ): array {
        $ticketData = Cache::store('redis')->get("wx:bind_ticket:{$bindTicket}");
        if (!is_array($ticketData) || empty($ticketData['openid'])) {
            throw new BusinessException(ErrorCode::UNAUTHORIZED, '微信绑定凭证已过期，请重新授权', null, 401);
        }

        if (!empty($phoneCode)) {
            $resolvedMobile = (new WechatMiniappClient())->getPhoneNumber($phoneCode);
        } elseif (!empty($mobile) && !empty($smsCode)) {
            $this->verifySmsCode($mobile, $smsCode);
            $resolvedMobile = $mobile;
        } else {
            throw new BusinessException(ErrorCode::VALIDATION_FAILED, '请提供微信手机号授权码或手机号验证码');
        }

        $now = date('Y-m-d H:i:s');
        $user = Db::transaction(function () use ($resolvedMobile, $ticketData, $now): array {
            $user = Db::name('users')
                ->where('mobile', $resolvedMobile)
                ->whereNull('deleted_at')
                ->lock(true)
                ->find();

            if (!$user) {
                $userId = (int) Db::name('users')->insertGetId([
                    'store_id'      => 0,
                    'mobile'        => $resolvedMobile,
                    'nickname'      => '门店用户' . substr($resolvedMobile, -4),
                    'role_type'     => 1,
                    'status'        => 1,
                    'last_login_at' => $now,
                    'created_at'    => $now,
                    'updated_at'    => $now,
                ]);
                $user = (array) Db::name('users')->where('id', $userId)->find();
            } elseif ((int) $user['status'] !== 1) {
                throw new BusinessException(ErrorCode::FORBIDDEN, '该手机号对应账号已被禁用', null, 403);
            } else {
                Db::name('users')->where('id', (int) $user['id'])->update(['last_login_at' => $now]);
            }

            $existingBind = Db::name('user_wechat_binds')
                ->where('appid', (string) $ticketData['appid'])
                ->where('openid', (string) $ticketData['openid'])
                ->find();

            if ($existingBind) {
                Db::name('user_wechat_binds')->where('id', (int) $existingBind['id'])->update([
                    'user_id'    => (int) $user['id'],
                    'unionid'    => (string) ($ticketData['unionid'] ?? ''),
                    'updated_at' => $now,
                ]);
            } else {
                Db::name('user_wechat_binds')->insert([
                    'user_id'    => (int) $user['id'],
                    'app_type'   => 'MINIAPP',
                    'appid'      => (string) $ticketData['appid'],
                    'openid'     => (string) $ticketData['openid'],
                    'unionid'    => (string) ($ticketData['unionid'] ?? ''),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            return (array) $user;
        });

        Cache::store('redis')->delete("wx:bind_ticket:{$bindTicket}");
        LoginLogService::record('MINIAPP', 'USER', (int) $user['id'], $resolvedMobile, true, '', $ip, $ua);

        return array_merge(['need_bind_mobile' => false], $this->buildUserAuthPayload($user));
    }

    public function buildUserAuthPayload(array $user): array
    {
        $storeId = (int) ($user['store_id'] ?? 0);
        $store = null;
        if ($storeId > 0) {
            $store = Db::name('stores')
                ->field('id,store_code,name,audit_status,audit_remark,can_view_wholesale,status,level_id,default_warehouse_id')
                ->where('id', $storeId)
                ->whereNull('deleted_at')
                ->find();
        }

        $token = (new JwtService())->issue(
            terminal: 'MINIAPP',
            actorType: 'USER',
            actorId: (int) $user['id'],
            storeId: $storeId,
            actorName: (string) ($user['real_name'] ?: $user['nickname'])
        );

        $accessToken = is_array($token) ? (string) ($token['access_token'] ?? '') : (string) $token;

        return [
            'token'        => $accessToken,
            'access_token' => $accessToken,
            'expires_in'   => is_array($token) ? (int) ($token['expires_in'] ?? 7200) : 7200,
            'token_type'   => 'Bearer',
            'user'         => [
                'id'        => (int) $user['id'],
                'mobile'    => (string) $user['mobile'],
                'nickname'  => (string) $user['nickname'],
                'real_name' => (string) $user['real_name'],
                'avatar'    => (string) $user['avatar'],
                'role_type' => (int) $user['role_type'],
                'store_id'  => $storeId,
            ],
            'store' => $store ? [
                'id'                   => (int) $store['id'],
                'store_code'           => (string) $store['store_code'],
                'name'                 => (string) $store['name'],
                'audit_status'         => (int) $store['audit_status'],
                'audit_remark'         => (string) $store['audit_remark'],
                'can_view_wholesale'   => (int) $store['can_view_wholesale'],
                'status'               => (int) $store['status'],
                'level_id'             => (int) $store['level_id'],
                'default_warehouse_id' => (int) $store['default_warehouse_id'],
            ] : null,
        ];
    }

    private function verifySmsCode(string $mobile, string $smsCode): void
    {
        $cacheKey = "sms:code:{$mobile}";
        $cached = Cache::store('redis')->get($cacheKey);
        if (!is_string($cached) || !hash_equals($cached, $smsCode)) {
            throw new BusinessException(ErrorCode::VALIDATION_FAILED, '短信验证码错误或已过期');
        }
        Cache::store('redis')->delete($cacheKey);
    }
}
