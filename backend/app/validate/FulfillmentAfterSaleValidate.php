<?php

declare(strict_types=1);

namespace app\validate;

/**
 * 物流查件、手工拆包发货、售后申请审核与线下运费补偿验证器
 */
class FulfillmentAfterSaleValidate extends BaseValidate
{
    protected $rule = [
        'tracking_no'              => 'require|length:4,64',
        'warehouse_id'             => 'require|integer|gt:0',
        'logistics_code'           => 'max:32',
        'logistics_company'        => 'require|length:2,64',
        'items'                    => 'require|array',
        'order_id'                 => 'require|integer|gt:0',
        'after_sale_type'          => 'require|in:REFUND_ONLY,RETURN_REFUND',
        'reason_code'              => 'max:32',
        'reason_desc'              => 'require|length:2,500',
        'evidences'                => 'array',
        'action'                   => 'require|in:approve,reject',
        'responsibility_party'     => 'require|in:MERCHANT,STORE,LOGISTICS',
        'approved_refund_amount'   => 'float|egt:0',
        'audit_remark'             => 'max:255',
        'return_logistics_company' => 'require|length:2,64',
        'return_tracking_no'       => 'require|length:4,64',
        'after_sale_id'            => 'require|integer|gt:0',
        'compensation_amount'      => 'require|float|gt:0',
        'payee_type'               => 'require|in:BANK_CARD,ALIPAY,WECHAT_QR',
        'payee_account_name'       => 'require|length:2,64',
        'payee_account_no'         => 'require|length:2,128',
        'express_voucher_url'      => 'require|max:512',
        'payout_channel'           => 'require|in:BANK_TRANSFER,ALIPAY,WECHAT_TRANSFER',
        'payout_voucher_url'       => 'require|max:512',
        'payout_transaction_no'    => 'max:128',
    ];

    protected $scene = [
        'scan'            => ['tracking_no'],
        'manual_ship'     => ['warehouse_id', 'logistics_code', 'logistics_company', 'tracking_no', 'items'],
        'as_apply'        => ['order_id', 'after_sale_type', 'reason_code', 'reason_desc', 'items', 'evidences'],
        'as_audit'        => ['action', 'responsibility_party', 'approved_refund_amount', 'audit_remark'],
        'as_return'       => ['return_logistics_company', 'return_tracking_no'],
        'fc_apply'        => ['after_sale_id', 'compensation_amount', 'payee_type', 'payee_account_name', 'payee_account_no', 'express_voucher_url'],
        'fc_audit'        => ['action', 'responsibility_party', 'audit_remark'],
        'fc_payout'       => ['payout_channel', 'payout_voucher_url', 'payout_transaction_no'],
    ];
}
