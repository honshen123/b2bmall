<?php

declare(strict_types=1);

namespace app\validate;

/**
 * 订单结算、支付、小程序代付与截单日历验证器
 */
class OrderPayValidate extends BaseValidate
{
    protected $rule = [
        'order_source'    => 'require|in:PICKING_LIST,STORE_CART',
        'picking_list_id' => 'integer|egt:0',
        'picking_version' => 'integer|egt:0',
        'cart_item_ids'   => 'array',
        'address_id'      => 'require|integer|gt:0',
        'settlement_type' => 'in:FULL_PAY,BALANCE,MONTHLY_CREDIT',
        'store_remark'    => 'max:255',
        'cancel_reason'   => 'max:128',
        'order_id'        => 'require|integer|gt:0',
        'wx_code'         => 'require|max:128',
        'share_message'   => 'max:128',
        'payer_nickname'  => 'max:64',
        'warehouse_id'    => 'require|integer|egt:0',
        'cutoff_time'     => 'require|regex:/^\d{2}:\d{2}:\d{2}$/',
        'calendar_date'   => 'require|date',
        'day_type'        => 'require|in:WORKDAY,HOLIDAY,SPECIAL_CUTOFF',
        'is_dispatch_day' => 'require|in:0,1',
    ];

    protected $scene = [
        'order_preview' => ['order_source', 'picking_list_id', 'picking_version', 'cart_item_ids'],
        'order_create'  => ['order_source', 'picking_list_id', 'picking_version', 'cart_item_ids', 'address_id', 'settlement_type', 'store_remark'],
        'order_cancel'  => ['cancel_reason'],
        'self_pay'      => ['order_id', 'wx_code'],
        'proxy_create'  => ['order_id', 'share_message'],
        'proxy_pay'     => ['wx_code', 'payer_nickname'],
        'dispatch_rule' => ['warehouse_id', 'cutoff_time'],
        'calendar_save' => ['warehouse_id', 'calendar_date', 'day_type', 'is_dispatch_day'],
    ];
}
