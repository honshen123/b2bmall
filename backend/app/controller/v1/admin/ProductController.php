<?php

declare(strict_types=1);

namespace app\controller\v1\admin;

use app\common\ApiResponse;
use app\service\product\ProductAdminService;
use app\validate\ProductValidate;
use think\Request;
use think\Response;

class ProductController
{
    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $res = (new ProductAdminService())->list($request->get(), $page, $pageSize);
        return ApiResponse::paginated($res['list'], $res['total'], $page, $pageSize);
    }

    public function detail(int $id): Response
    {
        return ApiResponse::success((new ProductAdminService())->detail($id));
    }

    public function create(Request $request): Response
    {
        $data = (new ProductValidate())->checkOrFail($request->post(), 'product_save');
        return ApiResponse::success((new ProductAdminService())->saveProductWithSkus($data), '创建商品成功');
    }

    public function update(Request $request, int $id): Response
    {
        $data = (new ProductValidate())->checkOrFail($request->put(), 'product_save');
        return ApiResponse::success((new ProductAdminService())->saveProductWithSkus($data, $id), '更新商品成功');
    }

    public function toggleStatus(Request $request, int $id): Response
    {
        $status = (int) $request->post('status', 0);
        (new ProductAdminService())->toggleStatus($id, $status);
        return ApiResponse::success(null, $status === 1 ? '商品已上架' : '商品已下架');
    }

    public function bindErpMapping(Request $request): Response
    {
        $data = (new ProductValidate())->checkOrFail($request->post(), 'erp_mapping');
        return ApiResponse::success((new ProductAdminService())->bindErpSkuMapping($data), 'ERP SKU 映射保存成功');
    }
}
