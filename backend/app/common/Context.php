<?php

declare(strict_types=1);

namespace app\common;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;

/**
 * 请求级认证与门店隔离上下文
 * 每次 HTTP 请求结束时需重置，严禁跨请求污染
 */
final class Context
{
    private static string $requestId = '';
    private static string $terminal = '';      // MINIAPP | H5 | ADMIN | CALLBACK
    private static string $actorType = '';     // USER | ADMIN | SYSTEM
    private static int $actorId = 0;
    private static string $actorName = '';
    private static int $storeId = 0;           // 强制数据隔离门店ID
    private static bool $isSuperAdmin = false;
    private static int $dataScope = 2;         // 1全部门店 2指定授权门店

    public static function reset(): void
    {
        self::$requestId = '';
        self::$terminal = '';
        self::$actorType = '';
        self::$actorId = 0;
        self::$actorName = '';
        self::$storeId = 0;
        self::$isSuperAdmin = false;
        self::$dataScope = 2;
    }

    public static function setRequestId(string $requestId): void
    {
        self::$requestId = $requestId;
    }

    public static function requestId(): string
    {
        return self::$requestId;
    }

    public static function setIdentity(
        string $terminal,
        string $actorType,
        int $actorId,
        string $actorName = '',
        int $storeId = 0,
        bool $isSuperAdmin = false,
        int $dataScope = 2
    ): void {
        self::$terminal = $terminal;
        self::$actorType = $actorType;
        self::$actorId = $actorId;
        self::$actorName = $actorName;
        self::$storeId = $storeId;
        self::$isSuperAdmin = $isSuperAdmin;
        self::$dataScope = $dataScope;
    }

    public static function setStoreId(int $storeId): void
    {
        self::$storeId = $storeId;
    }

    public static function terminal(): string
    {
        return self::$terminal;
    }

    public static function actorType(): string
    {
        return self::$actorType;
    }

    public static function actorId(): int
    {
        return self::$actorId;
    }

    public static function actorName(): string
    {
        return self::$actorName;
    }

    public static function storeId(): int
    {
        return self::$storeId;
    }

    public static function requireStoreId(): int
    {
        if (self::$storeId <= 0) {
            throw new BusinessException(ErrorCode::STORE_ISOLATION_DENIED, '缺少有效的门店隔离上下文');
        }
        return self::$storeId;
    }

    public static function isSuperAdmin(): bool
    {
        return self::$isSuperAdmin;
    }

    public static function dataScope(): int
    {
        return self::$dataScope;
    }
}
