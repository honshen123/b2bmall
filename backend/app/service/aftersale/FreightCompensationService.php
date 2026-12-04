<?php

declare(strict_types=1);

namespace app\service\aftersale;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use think\facade\Db;

/**
 * 独立线下运费补偿服务（规则6：售后审核通过 -> 财务线下打款 -> 系统登记付款渠道/流水/回单凭证，不并入微信原路退款）
 */
final class FreightCompensationService
{
    public function apply(int $storeId, array $input): array
    {
        $as = Db::name('after_sales')
            ->where('id', (int) $input['after_sale_id'])
            ->where('store_id', $storeId)
            ->find();

        if (!$as) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '关联售后单不存在');
        }

        $now = date('Y-m-d H:i:s');
        $compNo = 'FC' . date('YmdHis') . strtoupper(bin2hex(random_bytes(3)));
        $id = (int) Db::name('freight_compensations')->insertGetId([
            'compensation_no'     => $compNo,
            'after_sale_id'       => (int) $as['id'],
            'order_id'            => (int) $as['order_id'],
            'store_id'            => $storeId,
            'compensation_amount' => number_format((float) $input['compensation_amount'], 2, '.', ''),
            'responsibility_party'=> (string) ($as['responsibility_party'] !== 'PENDING' ? $as['responsibility_party'] : 'MERCHANT'),
            'payee_type'          => (string) $input['payee_type'],
            'payee_account_name'  => (string) $input['payee_account_name'],
            'payee_account_no'    => (string) $input['payee_account_no'],
            'payee_bank_name'     => (string) ($input['payee_bank_name'] ?? ''),
            'payee_qr_url'        => (string) ($input['payee_qr_url'] ?? ''),
            'express_voucher_url' => (string) $input['express_voucher_url'],
            'status'              => 'PENDING_AUDIT',
            'created_at'          => $now,
            'updated_at'          => $now,
        ]);

        return (array) Db::name('freight_compensations')->where('id', $id)->find();
    }

    public function audit(int $id, int $adminId, array $input): array
    {
        $row = Db::name('freight_compensations')->where('id', $id)->find();
        if (!$row || $row['status'] !== 'PENDING_AUDIT') {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '运费补偿单不处于待审核状态');
        }

        $nextStatus = $input['action'] === 'approve' ? 'PENDING_PAYOUT' : 'AUDIT_REJECTED';
        Db::name('freight_compensations')->where('id', $id)->update([
            'status'               => $nextStatus,
            'responsibility_party' => (string) $input['responsibility_party'],
            'audit_admin_id'       => $adminId,
            'audited_at'           => date('Y-m-d H:i:s'),
            'audit_remark'         => (string) ($input['audit_remark'] ?? ''),
            'updated_at'           => date('Y-m-d H:i:s'),
        ]);

        return (array) Db::name('freight_compensations')->where('id', $id)->find();
    }

    /**
     * 财务线下打款登记付款渠道、流水号、打款回单凭证与财务操作人
     */
    public function recordFinancePayout(int $id, int $financeAdminId, array $input): array
    {
        $row = Db::name('freight_compensations')->where('id', $id)->find();
        if (!$row || $row['status'] !== 'PENDING_PAYOUT') {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '该运费补偿单未处于待财务打款状态');
        }

        $now = date('Y-m-d H:i:s');
        Db::name('freight_compensations')->where('id', $id)->update([
            'status'                => 'PAID',
            'payout_channel'        => (string) $input['payout_channel'],
            'payout_voucher_url'    => (string) $input['payout_voucher_url'],
            'payout_transaction_no' => (string) ($input['payout_transaction_no'] ?? ''),
            'finance_admin_id'      => $financeAdminId,
            'paid_at'               => $now,
            'finance_remark'        => (string) ($input['finance_remark'] ?? ''),
            'updated_at'            => $now,
        ]);

        return (array) Db::name('freight_compensations')->where('id', $id)->find();
    }

    public function list(?int $storeId, array $filters, int $page, int $pageSize): array
    {
        $q = Db::name('freight_compensations');
        if ($storeId !== null) {
            $q->where('store_id', $storeId);
        } elseif (!empty($filters['store_id'])) {
            $q->where('store_id', (int) $filters['store_id']);
        }
        if (!empty($filters['status'])) {
            $q->where('status', (string) $filters['status']);
        }
        $total = (int) (clone $q)->count();
        $list = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        return ['list' => $list, 'total' => $total];
    }
}
