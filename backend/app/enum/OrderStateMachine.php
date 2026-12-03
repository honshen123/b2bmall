<?php

declare(strict_types=1);

namespace app\enum;

use app\common\exception\BusinessException;

/**
 * 订单 9 态严格状态机（任何非法状态跳跃均在后端直接阻断）
 */
final class OrderStateMachine
{
    public const PENDING_PAY     = 'PENDING_PAY';     // 待付款
    public const PAID            = 'PAID';            // 已付款
    public const PENDING_SHIP    = 'PENDING_SHIP';    // 待发货
    public const SHIPPED         = 'SHIPPED';         // 已发货
    public const PENDING_RECEIVE = 'PENDING_RECEIVE'; // 待收货
    public const COMPLETED       = 'COMPLETED';       // 已完成
    public const CANCELLED       = 'CANCELLED';       // 已取消
    public const AFTER_SALE      = 'AFTER_SALE';      // 售后处理中
    public const REFUNDED        = 'REFUNDED';        // 已退款

    /** @var array<string, string[]> 允许的状态转换有向图 */
    private const TRANSITIONS = [
        self::PENDING_PAY     => [self::PAID, self::PENDING_SHIP, self::CANCELLED],
        self::PAID            => [self::PENDING_SHIP, self::AFTER_SALE],
        self::PENDING_SHIP    => [self::SHIPPED, self::PENDING_RECEIVE, self::AFTER_SALE, self::REFUNDED],
        self::SHIPPED         => [self::PENDING_RECEIVE, self::AFTER_SALE],
        self::PENDING_RECEIVE => [self::COMPLETED, self::AFTER_SALE],
        self::COMPLETED       => [self::AFTER_SALE],
        self::AFTER_SALE      => [self::REFUNDED, self::PENDING_SHIP, self::PENDING_RECEIVE, self::COMPLETED],
        self::CANCELLED       => [],
        self::REFUNDED        => [],
    ];

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    public static function assertTransition(string $from, string $to): void
    {
        if (!self::canTransition($from, $to)) {
            throw new BusinessException(
                ErrorCode::ORDER_STATE_INVALID,
                "订单状态非法流转: {$from} -> {$to}"
            );
        }
    }
}
