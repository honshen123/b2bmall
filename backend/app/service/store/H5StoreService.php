<?php

declare(strict_types=1);

namespace app\service\store;

use app\common\Context;
use think\facade\Db;

/**
 * H5 总部配货端授权门店查询服务（严格按 admin_store_scopes 过滤）
 */
final class H5StoreService
{
    public function listAuthorizedStores(string $keyword, int $page, int $pageSize): array
    {
        $query = Db::name('stores')
            ->alias('s')
            ->whereNull('s.deleted_at')
            ->where('s.status', 1)
            ->where('s.audit_status', 1);

        if (!Context::isSuperAdmin() && Context::dataScope() !== 1) {
            $query->join('admin_store_scopes sc', 'sc.store_id = s.id AND sc.can_picking = 1')
                ->where('sc.admin_id', Context::actorId());
        }

        if ($keyword !== '') {
            $kw = '%' . trim($keyword) . '%';
            $query->where(static function ($q) use ($kw): void {
                $q->whereLike('s.name', $kw)
                    ->whereOrLike('s.store_code', $kw)
                    ->whereOrLike('s.contact_name', $kw)
                    ->whereOrLike('s.contact_mobile', $kw);
            });
        }

        $total = (int) (clone $query)->count();
        $list = $query
            ->field('s.id,s.store_code,s.name,s.contact_name,s.contact_mobile,s.city,s.district,s.level_id,s.default_warehouse_id')
            ->order('s.id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return ['list' => $list, 'total' => $total];
    }
}
