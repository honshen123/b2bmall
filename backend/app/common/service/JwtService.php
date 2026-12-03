<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use think\facade\Cache;
use think\facade\Config;
use Throwable;

/**
 * JWT 认证签发、校验与黑名单吊销服务
 */
final class JwtService
{
    public function issue(
        string $terminal,
        string $actorType,
        int $actorId,
        int $storeId = 0,
        string $actorName = '',
        bool $isSuperAdmin = false,
        int $dataScope = 2
    ): array {
        $secret = $this->requireSecret();
        $now = time();
        $ttl = (int) Config::get("jwt.ttl.{$terminal}", 28800);
        $jti = bin2hex(random_bytes(16));

        $payload = [
            'iss'        => (string) Config::get('jwt.issuer', 'b2b-mall-api'),
            'iat'        => $now,
            'nbf'        => $now,
            'exp'        => $now + $ttl,
            'jti'        => $jti,
            'terminal'   => $terminal,
            'actor_type' => $actorType,
            'actor_id'   => $actorId,
            'actor_name' => $actorName,
            'store_id'   => $storeId,
            'is_super'   => $isSuperAdmin ? 1 : 0,
            'data_scope' => $dataScope,
        ];

        $token = JWT::encode($payload, $secret, (string) Config::get('jwt.algo', 'HS256'));

        return [
            'access_token' => $token,
            'token_type'   => 'Bearer',
            'expires_in'   => $ttl,
            'expires_at'   => date('Y-m-d H:i:s', $now + $ttl),
        ];
    }

    public function parse(string $token, ?string $expectedTerminal = null): array
    {
        $secret = $this->requireSecret();
        JWT::$leeway = (int) Config::get('jwt.leeway', 30);

        try {
            $decoded = (array) JWT::decode(
                $token,
                new Key($secret, (string) Config::get('jwt.algo', 'HS256'))
            );
        } catch (ExpiredException) {
            throw new BusinessException(ErrorCode::TOKEN_EXPIRED, null, null, 401);
        } catch (Throwable) {
            throw new BusinessException(ErrorCode::TOKEN_INVALID, null, null, 401);
        }

        $jti = (string) ($decoded['jti'] ?? '');
        if ($jti !== '' && $this->isRevoked($jti)) {
            throw new BusinessException(ErrorCode::UNAUTHORIZED, '令牌已注销，请重新登录', null, 401);
        }

        if ($expectedTerminal !== null && ($decoded['terminal'] ?? '') !== $expectedTerminal) {
            throw new BusinessException(ErrorCode::TOKEN_INVALID, '令牌终端类型不匹配', null, 401);
        }

        return $decoded;
    }

    public function revoke(string $token): void
    {
        $decoded = $this->parse($token);
        $jti = (string) ($decoded['jti'] ?? '');
        $exp = (int) ($decoded['exp'] ?? 0);
        $remainTtl = max(1, $exp - time());

        if ($jti !== '') {
            $prefix = (string) Config::get('jwt.blacklist_prefix', 'jwt:blacklist:');
            Cache::store('redis')->set($prefix . $jti, '1', $remainTtl);
        }
    }

    private function isRevoked(string $jti): bool
    {
        $prefix = (string) Config::get('jwt.blacklist_prefix', 'jwt:blacklist:');
        return (bool) Cache::store('redis')->get($prefix . $jti);
    }

    private function requireSecret(): string
    {
        $secret = (string) Config::get('jwt.secret', '');
        if (strlen($secret) < 16) {
            throw new BusinessException(ErrorCode::INTERNAL_ERROR, 'JWT_SECRET 未正确配置', null, 500);
        }
        return $secret;
    }
}
