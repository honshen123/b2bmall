<?php

declare(strict_types=1);

namespace app\validate;

/**
 * 商品分类、SPU/SKU、门店协议价与库存调账验证器
 */
class ProductValidate extends BaseValidate
{
    protected $rule = [
        'parent_id'         => 'integer|egt:0',
        'name'              => 'require|length:1,200',
        'category_id'       => 'require|integer|gt:0',
        'spu_code'          => 'require|alphaDash|length:2,64',
        'unit'              => 'max:16',
        'sort'              => 'integer',
        'status'            => 'in:0,1',
        'skus'              => 'require|array',
        'store_id'          => 'require|integer|gt:0',
        'sku_id'            => 'require|integer|gt:0',
        'agreement_price'   => 'require|float|gt:0',
        'agreement_no'      => 'max:64',
        'warehouse_id'      => 'require|integer|gt:0',
        'delta_qty'         => 'require|integer',
        'remark'            => 'max:255',
        'erp_sku_id'        => 'require|max:64',
        'erp_item_id'       => 'max:64',
        'erp_shop_id'       => 'max:64',
    ];

    protected $message = [
        'name.require'            => '名称不能为空',
        'spu_code.require'        => '请输入商品SPU编码',
        'skus.require'            => '至少需要配置一个SKU规格',
        'agreement_price.gt'      => '门店独立协议价必须大于0',
        'delta_qty.require'       => '请输入库存调整数量',
    ];

    protected $scene = [
        'category_save'   => ['parent_id', 'name', 'sort', 'status'],
        'product_save'    => ['category_id', 'spu_code', 'name', 'unit', 'sort', 'status', 'skus'],
        'agreement_price' => ['store_id', 'sku_id', 'agreement_price', 'agreement_no', 'status', 'remark'],
        'stock_adjust'    => ['warehouse_id', 'sku_id', 'delta_qty', 'remark'],
        'erp_mapping'     => ['sku_id', 'erp_sku_id', 'erp_item_id', 'erp_shop_id'],
    ];
}
