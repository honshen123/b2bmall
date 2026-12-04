<?php

declare(strict_types=1);

namespace app\controller\v1\admin;

use app\common\ApiResponse;
use app\service\product\CategoryService;
use app\validate\ProductValidate;
use think\Request;
use think\Response;

class CategoryController
{
    public function tree(): Response
    {
        return ApiResponse::success((new CategoryService())->tree(false));
    }

    public function create(Request $request): Response
    {
        $data = (new ProductValidate())->checkOrFail($request->post(), 'category_save');
        return ApiResponse::success((new CategoryService())->save($data), '新增分类成功');
    }

    public function update(Request $request, int $id): Response
    {
        $data = (new ProductValidate())->checkOrFail($request->put(), 'category_save');
        return ApiResponse::success((new CategoryService())->save($data, $id), '更新分类成功');
    }

    public function toggleStatus(Request $request, int $id): Response
    {
        $status = (int) $request->post('status', 0);
        $res = (new CategoryService())->toggleStatus($id, $status);
        return ApiResponse::success($res, $status === 1 ? '分类已启用' : '分类已停用');
    }

    public function delete(int $id): Response
    {
        (new CategoryService())->deleteSafe($id);
        return ApiResponse::success(null, '分类已安全删除');
    }
}
