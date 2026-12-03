<?php

declare(strict_types=1);

namespace app\service\store;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use think\facade\Db;

/**
 * PC 管理后台门店管理与入驻审核服务
 */
final class StoreAdminService
{
    public function listStores(array $filters, int $page, int $pageSize): array
    {
        $query = Db::name('stores')
            ->alias('s')
            ->leftJoin('store_levels sl', 'sl.id = s.level_id')
            ->leftJoin('warehouses w', 'w.id = s.default_warehouse_id')
            ->whereNull('s.deleted_at');

        if (!empty($filters['keyword'])) {
            $kw = '%' . trim((string) $filters['keyword']) . '%';
            $query->where(static function ($q) use ($kw): void {
                $q->whereLike('s.name', $kw)
                    ->whereOrLike('s.store_code', $kw)
                    ->whereOrLike('s.contact_name', $kw)
                    ->whereOrLike('s.contact_mobile', $kw);
            });
        }

        if (isset($filters['audit_status']) && $filters['audit_status'] !== '') {
            $query->where('s.audit_status', (int) $filters['audit_status']);
        }
        if (isset($filters['status']) && $filters['status'] !== '') {
            $query->where('s.status', (int) $filters['status']);
        }
        if (!empty($filters['level_id'])) {
            $query->where('s.level_id', (int) $filters['level_id']);
        }

        $total = (int) (clone $query)->count();
        $items = $query
            ->field('s.*, sl.name AS level_name, w.name AS warehouse_name')
            ->order('s.id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return ['list' => $items, 'total' => $total];
    }

    public function detail(int $storeId): array
    {
        $store = Db::name('stores')->where('id', $storeId)->whereNull('deleted_at')->find();
        if (!$store) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '门店不存在');
        }

        $users = Db::name('users')
            ->field('id,mobile,nickname,real_name,role_type,status,last_login_at,created_at')
            ->where('store_id', $storeId)
            ->whereNull('deleted_at')
            ->select()
            ->toArray();

        $applyLogs = Db::name('store_apply_logs')
            ->where('store_id', $storeId)
            ->order('id', 'desc')
            ->select()
            ->toArray();

        $addresses = Db::name('store_addresses')
            ->where('store_id', $storeId)
            ->where('status', 1)
            ->select()
            ->toArray();

        return [
            'store'      => $store,
            'users'      => $users,
            'apply_logs' => $applyLogs,
            'addresses'  => $addresses,
        ];
    }

    /**
     * 门店入驻审核：
     * - 通过(1): 开启 can_view_wholesale=1，展示批发价并允许采购
     * - 拒绝(2): 强制 can_view_wholesale=0，仅展示零售价，禁止采购
     */
    public function audit(int $storeId, int $adminId, array $input): array
    {
        $auditStatus = (int) $input['audit_status'];
        $auditRemark = trim((string) ($input['audit_remark'] ?? ''));

        if ($auditStatus === 2 && $auditRemark === '') {
            throw new BusinessException(ErrorCode::VALIDATION_FAILED, '审核拒绝时必须填写拒绝原因');
        }

        $now = date('Y-m-d H:i:s');

        return Db::transaction(function () use ($storeId, $adminId, $auditStatus, $auditRemark, $input, $now): array {
            $store = Db::name('stores')->where('id', $storeId)->whereNull('deleted_at')->lock(true)->find();
            if (!$store) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '门店不存在');
            }
            if ((int) $store['audit_status'] === 1 && $auditStatus === 1) {
                throw new BusinessException(ErrorCode::BAD_REQUEST, '该门店已审核通过，无需重复审核');
            }

            $update = [
                'audit_status'       => $auditStatus,
                'audit_remark'       => $auditRemark,
                'audited_by'         => $adminId,
                'audited_at'         => $now,
                'can_view_wholesale' => $auditStatus === 1 ? 1 : 0,
                'updated_at'         => $now,
            ];

            if (!empty($input['level_id'])) {
                $update['level_id'] = (int) $input['level_id'];
            }
            if (!empty($input['default_warehouse_id'])) {
                $update['default_warehouse_id'] = (int) $input['default_warehouse_id'];
            }

            Db::name('stores')->where('id', $storeId)->update($update);

            $latestLog = Db::name('store_apply_logs')
                ->where('store_id', $storeId)
                ->order('id', 'desc')
                ->find();

            if ($latestLog && (int) $latestLog['audit_status'] === 0) {
                Db::name('store_apply_logs')->where('id', (int) $latestLog['id'])->update([
                    'audit_status' => $auditStatus,
                    'audit_remark' => $auditRemark,
                    'audited_by'   => $adminId,
                    'audited_at'   => $now,
                    'updated_at'   => $now,
                ]);
            }

            return (array) Db::name('stores')->where('id', $storeId)->find();
        });
    }

    public function updateStore(int $storeId, array $input): array
    {
        $store = Db::name('stores')->where('id', $storeId)->whereNull('deleted_at')->find();
        if (!$store) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '门店不存在');
        }

        $allowed = [
            'name', 'contact_name', 'contact_mobile', 'province', 'city', 'district', 'address',
            'level_id', 'default_warehouse_id', 'can_view_wholesale', 'status', 'erp_shop_buyer_id',
        ];
        $update = ['updated_at' => date('Y-m-d H:i:s')];
        foreach ($allowed as $field) {
            if (array_key_exists($field, $input)) {
                $update[$field] = $input[$field];
            }
        }

        Db::name('stores')->where('id', $storeId)->update($update);
        return (array) Db::name('stores')->where('id', $storeId)->find();
    }

    public function listLevels(): array
    {
        return Db::name('store_levels')->order('sort', 'asc')->order('id', 'asc')->select()->toArray();
    }

    public function createStore(array $input): array
    {
        $storeName = trim((string) ($input['store_name'] ?? ''));
        $contactName = trim((string) ($input['contact_name'] ?? ''));
        $contactMobile = trim((string) ($input['contact_mobile'] ?? ''));
        if ($storeName === '' || $contactName === '' || $contactMobile === '') {
            throw new \app\common\BusinessException('门店名称、联系人及联系电话不能为空', 40001);
        }
        $storeCode = trim((string) ($input['store_code'] ?? ''));
        if ($storeCode === '') {
            $storeCode = 'ST' . date('ymd') . strtoupper(substr(md5(uniqid('', true)), 0, 4));
        }
        if (Db::name('stores')->where('store_code', $storeCode)->find()) {
            throw new \app\common\BusinessException('门店编码已存在', 40002);
        }
        $now = date('Y-m-d H:i:s');
        $id = (int) Db::name('stores')->insertGetId([
            'store_code'     => $storeCode,
            'store_name'     => $storeName,
            'contact_name'   => $contactName,
            'contact_mobile' => $contactMobile,
            'city'           => trim((string) ($input['city'] ?? '')),
            'address'        => trim((string) ($input['address'] ?? '')),
            'level_id'       => max(1, (int) ($input['level_id'] ?? 1)),
            'warehouse_id'   => max(1, (int) ($input['warehouse_id'] ?? 1)),
            'audit_status'   => in_array((string) ($input['audit_status'] ?? 'APPROVED'), ['PENDING', 'APPROVED', 'REJECTED'], true)
                ? (string) ($input['audit_status'] ?? 'APPROVED')
                : 'APPROVED',
            'status'         => isset($input['status']) ? ((int) $input['status'] === 1 ? 1 : 0) : 1,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);
        return $this->detail($id);
    }

    public function batchUpdateStatus(array $ids, int $status): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($v) => $v > 0)));
        if (empty($cleanIds)) {
            throw new \app\common\BusinessException('请至少选择一家门店', 40001);
        }
        $next = $status === 1 ? 1 : 0;
        $affected = Db::name('stores')->whereIn('id', $cleanIds)->update([
            'status'     => $next,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        return ['affected' => $affected, 'status' => $next];
    }

    public function archiveStore(int $storeId): array
    {
        $store = Db::name('stores')->where('id', $storeId)->find();
        if (!$store) {
            throw new \app\common\BusinessException('门店不存在', 40401);
        }
        $activeOrders = (int) Db::name('orders')
            ->where('store_id', $storeId)
            ->whereIn('order_status', ['PENDING_PAY', 'PAID_PENDING_SHIP', 'PARTIAL_SHIPPED', 'SHIPPED'])
            ->count();
        if ($activeOrders > 0) {
            throw new \app\common\BusinessException('该门店存在未完结订单，禁止停用归档', 40009);
        }
        Db::name('stores')->where('id', $storeId)->update([
            'status'     => 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        return ['id' => $storeId, 'status' => 0, 'archived' => true];
    }
}
