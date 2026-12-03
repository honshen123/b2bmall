<?php

declare(strict_types=1);

namespace app\service\store;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use app\service\auth\MiniappAuthService;
use think\facade\Db;

/**
 * 小程序门店入驻申请与资料查询服务
 */
final class StoreApplyService
{
    public function apply(int $userId, array $input): array
    {
        $now = date('Y-m-d H:i:s');

        $user = Db::transaction(function () use ($userId, $input, $now): array {
            $user = Db::name('users')->where('id', $userId)->whereNull('deleted_at')->lock(true)->find();
            if (!$user) {
                throw new BusinessException(ErrorCode::UNAUTHORIZED, '用户不存在', null, 401);
            }

            $storeId = (int) $user['store_id'];
            $storeData = [
                'name'                 => (string) $input['name'],
                'contact_name'         => (string) $input['contact_name'],
                'contact_mobile'       => (string) $input['contact_mobile'],
                'province'             => (string) $input['province'],
                'city'                 => (string) $input['city'],
                'district'             => (string) $input['district'],
                'address'              => (string) $input['address'],
                'business_license_url' => (string) ($input['business_license_url'] ?? ''),
                'store_front_url'      => (string) ($input['store_front_url'] ?? ''),
                'audit_status'         => 0,
                'audit_remark'         => '',
                'can_view_wholesale'   => 0,
                'updated_at'           => $now,
            ];

            if ($storeId > 0) {
                $existing = Db::name('stores')->where('id', $storeId)->lock(true)->find();
                if ($existing && (int) $existing['audit_status'] === 1) {
                    throw new BusinessException(ErrorCode::BAD_REQUEST, '您的门店已审核通过，如需修改资料请联系总部运营');
                }
                Db::name('stores')->where('id', $storeId)->update($storeData);
            } else {
                $storeData['store_code'] = 'ST-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
                $storeData['level_id'] = 1;
                $storeData['default_warehouse_id'] = 1;
                $storeData['settlement_mode'] = 'FULL_PAY';
                $storeData['status'] = 1;
                $storeData['created_at'] = $now;
                $storeId = (int) Db::name('stores')->insertGetId($storeData);

                Db::name('users')->where('id', $userId)->update([
                    'store_id'   => $storeId,
                    'real_name'  => (string) $input['contact_name'],
                    'updated_at' => $now,
                ]);
                $user['store_id'] = $storeId;
                $user['real_name'] = (string) $input['contact_name'];
            }

            Db::name('store_apply_logs')->insert([
                'store_id'            => $storeId,
                'user_id'             => $userId,
                'apply_snapshot_json' => json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'audit_status'        => 0,
                'audit_remark'        => '',
                'audited_by'          => 0,
                'created_at'          => $now,
                'updated_at'          => $now,
            ]);

            return (array) $user;
        });

        // 重新签发携带最新 store_id 的 JWT，前端可直接刷新登录态
        return (new MiniappAuthService())->buildUserAuthPayload($user);
    }

    public function profile(int $userId, int $storeId): array
    {
        if ($storeId <= 0) {
            return ['applied' => false, 'store' => null, 'audit_logs' => []];
        }

        $store = Db::name('stores')
            ->where('id', $storeId)
            ->whereNull('deleted_at')
            ->find();

        $logs = Db::name('store_apply_logs')
            ->field('id,audit_status,audit_remark,audited_at,created_at')
            ->where('store_id', $storeId)
            ->order('id', 'desc')
            ->limit(10)
            ->select()
            ->toArray();

        return [
            'applied'    => (bool) $store,
            'store'      => $store ?: null,
            'audit_logs' => $logs,
        ];
    }
}
