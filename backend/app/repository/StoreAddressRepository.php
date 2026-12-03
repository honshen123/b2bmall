<?php

declare(strict_types=1);

namespace app\repository;

use think\facade\Db;

/**
 * 门店收货地址仓储（强制按当前 store_id 隔离）
 */
class StoreAddressRepository extends BaseStoreRepository
{
    protected function table(): string
    {
        return 'store_addresses';
    }

    public function listActive(): array
    {
        return $this->scopedQuery()
            ->where('status', 1)
            ->order('is_default', 'desc')
            ->order('id', 'desc')
            ->select()
            ->toArray();
    }

    public function findById(int $id): ?array
    {
        $row = $this->scopedQuery()
            ->where('id', $id)
            ->where('status', 1)
            ->find();

        return $row ? (array) $row : null;
    }

    public function create(array $data): int
    {
        return (int) Db::transaction(function () use ($data): int {
            if ((int) ($data['is_default'] ?? 0) === 1) {
                $this->scopedQuery()->update(['is_default' => 0]);
            }
            return (int) Db::name($this->table())->insertGetId($data);
        });
    }

    public function updateById(int $id, array $data): void
    {
        Db::transaction(function () use ($id, $data): void {
            if ((int) ($data['is_default'] ?? 0) === 1) {
                $this->scopedQuery()->where('id', '<>', $id)->update(['is_default' => 0]);
            }
            $this->scopedQuery()->where('id', $id)->update($data);
        });
    }

    public function softDeleteById(int $id): void
    {
        $this->scopedQuery()->where('id', $id)->update([
            'status'     => 0,
            'is_default' => 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }
}
