<?php

declare(strict_types=1);

namespace app\validate;

/**
 * 共享购物车与总部配货清单参数验证器
 */
class CartPickingValidate extends BaseValidate
{
    protected $rule = [
        'sku_id'         => 'require|integer|gt:0',
        'qty'            => 'require|integer|gt:0',
        'is_checked'     => 'in:0,1',
        'cart_item_ids'  => 'array',
        'picking_date'   => 'date',
        'remark'         => 'max:255',
        'version'        => 'require|integer|gt:0',
        'new_sku_id'     => 'require|integer|gt:0',
        'new_qty'        => 'require|integer|gt:0',
        'replace_reason' => 'require|length:2,255',
    ];

    protected $message = [
        'sku_id.require'         => '请选择商品SKU',
        'qty.gt'                 => '采购数量必须大于0',
        'version.require'        => '缺少配货清单版本号(version)',
        'new_sku_id.require'     => '请选择替代商品SKU',
        'replace_reason.require' => '请填写总部替换商品说明',
    ];

    protected $scene = [
        'cart_add'       => ['sku_id', 'qty'],
        'cart_update'    => ['qty', 'is_checked'],
        'picking_submit' => ['cart_item_ids', 'picking_date', 'remark'],
        'store_adjust'   => ['qty', 'version'],
        'store_remove'   => ['version'],
        'hq_replace'     => ['new_sku_id', 'new_qty', 'replace_reason', 'version'],
        'store_reconfirm'=> ['version'],
    ];
}
