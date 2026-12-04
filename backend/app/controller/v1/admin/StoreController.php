<?php

declare(strict_types=1);

namespace app\controller\v1\admin;

use app\common\ApiResponse;
use app\common\Context;
use app\service\store\StoreAdminService;
use app\validate\StoreValidate;
use think\Request;
use think\Response;

class StoreController
{
    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $res = (new StoreAdminService())->listStores($request->get(), $page, $pageSize);
        return ApiResponse::paginated($res['list'], $res['total'], $page, $pageSize);
    }

    public function detail(int $id): Response
    {
        return ApiResponse::success((new StoreAdminService())->detail($id));
    }

    public function audit(Request $request, int $id): Response
    {
        $data = (new StoreValidate())->checkOrFail($request->post(), 'audit');
        $res = (new StoreAdminService())->audit($id, Context::actorId(), $data);
        return ApiResponse::success($res, '门店审核处理完成');
    }

    public function update(Request $request, int $id): Response
    {
        $data = (new StoreValidate())->checkOrFail($request->put(), 'update');
        $res = (new StoreAdminService())->updateStore($id, $data);
        return ApiResponse::success($res, '门店资料更新成功');
    }

    public function levels(): Response
    {
        return ApiResponse::success((new StoreAdminService())->listLevels());
    }

    public function create(Request $request): Response
    {
        $res = (new StoreAdminService())->createStore($request->post());
        return ApiResponse::success($res, '门店创建成功');
    }

    public function batchStatus(Request $request): Response
    {
        $ids = (array) $request->post('ids', []);
        $status = (int) $request->post('status', 1);
        $res = (new StoreAdminService())->batchUpdateStatus($ids, $status);
        return ApiResponse::success($res, '批量状态更新成功');
    }

    public function archive(int $id): Response
    {
        $res = (new StoreAdminService())->archiveStore($id);
        return ApiResponse::success($res, '门店已安全停用归档');
    }
}
