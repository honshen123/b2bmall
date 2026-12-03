<?php

declare(strict_types=1);

namespace app\repository;

use app\common\Context;
use think\db\BaseQuery;
use think\facade\Db;

/**
 * 门店数据隔离仓储基类
 * 所有门店业务表查询必须继承此类并调用 scopedQuery()，从代码层根除跨店越权风险
 */
abstract class BaseStoreRepository
{
    abstract protected function table(): string;

    protected function scopedQuery(?int $storeId = null): BaseQuery
    {
        $resolvedStoreId = $storeId ?? Context::requireStoreId();
        return Db::name($this->table())->where('store_id', $resolvedStoreId);
    }
}
