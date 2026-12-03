<?php

declare(strict_types=1);

namespace app\controller\v1\miniapp;

use app\common\ApiResponse;
use app\service\store\StoreAddressService;
use app\validate\StoreValidate;
use think\Request;
use think\Response;

class AddressController
{
    public function index(): Response
    {
        return ApiResponse::success((new StoreAddressService())->list());
    }

    public function create(Request $request): Response
    {
        $data = (new StoreValidate())->checkOrFail($request->post(), 'address');
        return ApiResponse::success((new StoreAddressService())->create($data), '新增地址成功');
    }

    public function update(Request $request, int $id): Response
    {
        $data = (new StoreValidate())->checkOrFail($request->put(), 'address');
        return ApiResponse::success((new StoreAddressService())->update($id, $data), '修改地址成功');
    }

    public function delete(int $id): Response
    {
        (new StoreAddressService())->delete($id);
        return ApiResponse::success(null, '删除地址成功');
    }
}
