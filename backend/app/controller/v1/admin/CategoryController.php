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
}
