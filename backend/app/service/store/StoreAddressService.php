<?php

declare(strict_types=1);

namespace app\service\store;

use app\common\Context;
use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use app\repository\StoreAddressRepository;

/**
 * 门店收货地址业务服务（强门店隔离）
 */
final class StoreAddressService
{
    private StoreAddressRepository $repo;

    public function __construct()
    {
        $this->repo = new StoreAddressRepository();
    }

    public function list(): array
    {
        return $this->repo->listActive();
    }

    public function create(array $input): array
    {
        $now = date('Y-m-d H:i:s');
        $id = $this->repo->create([
            'store_id'        => Context::requireStoreId(),
            'receiver_name'   => (string) $input['receiver_name'],
            'receiver_mobile' => (string) $input['receiver_mobile'],
            'province'        => (string) $input['province'],
            'city'            => (string) $input['city'],
            'district'        => (string) $input['district'],
            'detail_address'  => (string) $input['detail_address'],
            'is_default'      => (int) ($input['is_default'] ?? 0),
            'status'          => 1,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);

        return (array) $this->repo->findById($id);
    }

    public function update(int $id, array $input): array
    {
        if (!$this->repo->findById($id)) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '收货地址不存在');
        }

        $this->repo->updateById($id, [
            'receiver_name'   => (string) $input['receiver_name'],
            'receiver_mobile' => (string) $input['receiver_mobile'],
            'province'        => (string) $input['province'],
            'city'            => (string) $input['city'],
            'district'        => (string) $input['district'],
            'detail_address'  => (string) $input['detail_address'],
            'is_default'      => (int) ($input['is_default'] ?? 0),
            'updated_at'      => date('Y-m-d H:i:s'),
        ]);

        return (array) $this->repo->findById($id);
    }

    public function delete(int $id): void
    {
        if (!$this->repo->findById($id)) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '收货地址不存在');
        }
        $this->repo->softDeleteById($id);
    }
}
