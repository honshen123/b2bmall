<?php

declare(strict_types=1);

namespace app\common\service;

use think\facade\Cache;
use Throwable;

/**
 * 高并发无碰撞单号生成器（前缀 + YmdHis + Redis日内原子序列 + 随机防猜尾数）
 */
final class OrderNoGenerator
{
    public static function generate(string $prefix = 'B2B'): string
    {
        $day = date('Ymd');
        $ts = date('YmdHis');
        $seqStr = '';

        try {
            /** @var \Redis $redis */
            $redis = Cache::store('redis')->handler();
            $key = "seq:no:{$prefix}:{$day}";
            $seq = (int) $redis->incr($key);
            if ($seq === 1) {
                $redis->expire($key, 90000);
            }
            $seqStr = str_pad((string) ($seq % 1000000), 6, '0', STR_PAD_LEFT);
        } catch (Throwable) {
            $seqStr = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        }

        $rand = str_pad((string) random_int(0, 99), 2, '0', STR_PAD_LEFT);
        return "{$prefix}{$ts}{$seqStr}{$rand}";
    }
}
