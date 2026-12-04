<?php

declare(strict_types=1);

namespace app\service\finance;

use think\facade\Db;

/**
 * 财务对账、日报月报、经营排行与 ERP 同步成功率统计服务
 */
final class FinanceStatsService
{
    public function overview(): array
    {
        $storeCount = (int) Db::name('stores')->whereNull('deleted_at')->where('audit_status', 1)->count();
        $productCount = (int) Db::name('products')->whereNull('deleted_at')->where('status', 1)->count();
        $todayStart = date('Y-m-d 00:00:00');
        $monthStart = date('Y-m-01 00:00:00');

        $todaySales = (string) Db::name('orders')->where('pay_status', 'IN', ['PAID', 'PARTIAL_REFUND'])->where('paid_at', '>=', $todayStart)->sum('paid_amount');
        $monthSales = (string) Db::name('orders')->where('pay_status', 'IN', ['PAID', 'PARTIAL_REFUND'])->where('paid_at', '>=', $monthStart)->sum('paid_amount');
        $orderCount = (int) Db::name('orders')->where('pay_status', '<>', 'UNPAID')->count();
        $refundTotal = (string) Db::name('refund_orders')->where('status', 'SUCCESS')->sum('refund_amount');
        $freightCompTotal = (string) Db::name('freight_compensations')->where('status', 'PAID')->sum('compensation_amount');

        $erpTotal = (int) Db::name('erp_order_syncs')->count();
        $erpSuccess = (int) Db::name('erp_order_syncs')->where('sync_status', 'SUCCESS')->count();
        $erpRate = $erpTotal > 0 ? round(($erpSuccess / $erpTotal) * 100, 2) : 100.0;

        $lowStockCount = (int) Db::name('sku_stocks')
            ->alias('st')
            ->join('product_skus sku', 'sku.id = st.sku_id')
            ->whereRaw('st.available_qty <= sku.stock_warn_qty')
            ->count();

        $topStores = Db::name('orders')
            ->alias('o')
            ->join('stores s', 's.id = o.store_id')
            ->where('o.pay_status', '<>', 'UNPAID')
            ->group('o.store_id, s.name')
            ->field('o.store_id, s.name AS store_name, COUNT(o.id) AS order_count, SUM(o.paid_amount) AS total_amount')
            ->order('total_amount', 'desc')
            ->limit(10)
            ->select()
            ->toArray();

        $topProducts = Db::name('order_items')
            ->alias('oi')
            ->join('orders o', 'o.id = oi.order_id AND o.pay_status <> "UNPAID"')
            ->group('oi.product_id, oi.product_name')
            ->field('oi.product_id, oi.product_name, SUM(oi.qty) AS total_qty, SUM(oi.subtotal_amount) AS total_amount')
            ->order('total_amount', 'desc')
            ->limit(10)
            ->select()
            ->toArray();

        return [
            'store_count'           => $storeCount,
            'product_count'         => $productCount,
            'today_purchase_amount' => number_format((float) $todaySales, 2, '.', ''),
            'month_purchase_amount' => number_format((float) $monthSales, 2, '.', ''),
            'paid_order_count'      => $orderCount,
            'refund_total_amount'   => number_format((float) $refundTotal, 2, '.', ''),
            'freight_comp_paid'     => number_format((float) $freightCompTotal, 2, '.', ''),
            'low_stock_sku_count'   => $lowStockCount,
            'erp_sync_success_rate' => $erpRate,
            'top_stores'            => $topStores,
            'top_products'          => $topProducts,
        ];
    }

    public function financialReport(string $granularity = 'daily', ?string $startDate = null, ?string $endDate = null): array
    {
        $start = ($startDate ?: date('Y-m-01')) . ' 00:00:00';
        $end = ($endDate ?: date('Y-m-d')) . ' 23:59:59';
        $fmt = $granularity === 'monthly' ? '%Y-%m' : '%Y-%m-%d';

        $rows = Db::name('payment_orders')
            ->where('status', 'SUCCESS')
            ->whereBetweenTime('paid_at', $start, $end)
            ->field("DATE_FORMAT(paid_at, '{$fmt}') AS period, COUNT(id) AS pay_count, SUM(paid_amount) AS total_paid, SUM(CASE WHEN pay_mode='PROXY_MINIAPP' THEN paid_amount ELSE 0 END) AS proxy_paid")
            ->group('period')
            ->order('period', 'asc')
            ->select()
            ->toArray();

        return ['granularity' => $granularity, 'start' => $start, 'end' => $end, 'rows' => $rows];
    }

    public function storePurchaseStats(int $storeId): array
    {
        $totalOrders = (int) Db::name('orders')->where('store_id', $storeId)->where('pay_status', '<>', 'UNPAID')->count();
        $totalPaid = (string) Db::name('orders')->where('store_id', $storeId)->where('pay_status', '<>', 'UNPAID')->sum('paid_amount');
        $monthPaid = (string) Db::name('orders')
            ->where('store_id', $storeId)
            ->where('pay_status', '<>', 'UNPAID')
            ->where('paid_at', '>=', date('Y-m-01 00:00:00'))
            ->sum('paid_amount');
        $afterSaleCount = (int) Db::name('after_sales')->where('store_id', $storeId)->count();

        return [
            'store_id'              => $storeId,
            'total_paid_orders'     => $totalOrders,
            'total_purchase_amount' => number_format((float) $totalPaid, 2, '.', ''),
            'month_purchase_amount' => number_format((float) $monthPaid, 2, '.', ''),
            'after_sale_count'      => $afterSaleCount,
        ];
    }
}
