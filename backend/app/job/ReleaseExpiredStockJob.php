<?php

declare(strict_types=1);

namespace app\job;

use think\facade\Db;
use think\facade\Log;

/**
 * 超时未付款订单库存预占自动释放任务（默认下单15分钟后触发）
 */
class ReleaseExpiredStockJob extends BaseQueueJob
{
    protected int $maxAttempts = 3;

    protected function execute(array $data): void
    {
        $orderId = (int) ($data['order_id'] ?? 0);
        if ($orderId <= 0) {
            return;
        }

        Db::transaction(static function () use ($orderId): void {
            $order = Db::name('orders')->where('id', $orderId)->lock(true)->find();
            if (!$order || $order['status'] !== 'PENDING_PAY') {
                return;
            }

            if (strtotime((string) $order['pay_expire_at']) > time()) {
                return;
            }

            $reservations = Db::name('stock_reservations')
                ->where('order_id', $orderId)
                ->where('status', 'RESERVED')
                ->lock(true)
                ->select()
                ->toArray();

            $now = date('Y-m-d H:i:s');

            foreach ($reservations as $res) {
                $stock = Db::name('sku_stocks')
                    ->where('warehouse_id', (int) $res['warehouse_id'])
                    ->where('sku_id', (int) $res['sku_id'])
                    ->lock(true)
                    ->find();

                if ($stock) {
                    $qty = (int) $res['qty'];
                    $beforeAvail = (int) $stock['available_qty'];
                    $beforeReserved = (int) $stock['reserved_qty'];
                    $afterAvail = $beforeAvail + $qty;
                    $afterReserved = max(0, $beforeReserved - $qty);

                    Db::name('sku_stocks')->where('id', (int) $stock['id'])->update([
                        'available_qty' => $afterAvail,
                        'reserved_qty'  => $afterReserved,
                        'version'       => (int) $stock['version'] + 1,
                        'updated_at'    => $now,
                    ]);

                    Db::name('stock_logs')->insert([
                        'warehouse_id'         => (int) $res['warehouse_id'],
                        'sku_id'               => (int) $res['sku_id'],
                        'biz_type'             => 'EXPIRE_RELEASE',
                        'biz_no'               => (string) $order['order_no'],
                        'change_qty'           => $qty,
                        'before_available_qty' => $beforeAvail,
                        'after_available_qty'  => $afterAvail,
                        'before_reserved_qty'  => $beforeReserved,
                        'after_reserved_qty'   => $afterReserved,
                        'before_confirmed_qty' => (int) $stock['confirmed_qty'],
                        'after_confirmed_qty'  => (int) $stock['confirmed_qty'],
                        'operator_type'        => 'SYSTEM',
                        'operator_id'          => 0,
                        'remark'               => '待付款订单超时自动释放预占库存',
                        'created_at'           => $now,
                    ]);
                }

                Db::name('stock_reservations')->where('id', (int) $res['id'])->update([
                    'status'         => 'EXPIRED',
                    'released_at'    => $now,
                    'release_reason' => '支付超时自动释放',
                    'updated_at'     => $now,
                ]);
            }

            Db::name('orders')->where('id', $orderId)->update([
                'status'        => 'CANCELLED',
                'cancelled_at'  => $now,
                'cancel_reason' => '超时未支付系统自动取消',
                'updated_at'    => $now,
            ]);

            Db::name('proxy_pay_tokens')
                ->where('order_id', $orderId)
                ->where('status', 'ACTIVE')
                ->update(['status' => 'EXPIRED', 'updated_at' => $now]);

            Db::name('order_status_logs')->insert([
                'order_id'      => $orderId,
                'store_id'      => (int) $order['store_id'],
                'from_status'   => 'PENDING_PAY',
                'to_status'     => 'CANCELLED',
                'action'        => 'AUTO_CANCEL_EXPIRED',
                'operator_type' => 'SYSTEM',
                'operator_id'   => 0,
                'remark'        => '超时未支付自动关闭并释放库存预占',
                'created_at'    => $now,
            ]);

            Log::info("Order {$order['order_no']} expired and stock released.");
        });
    }
}
