<?php

declare(strict_types=1);

namespace app\controller\v1\shared;

use app\common\ApiResponse;
use app\common\Context;
use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use app\service\cart\PickingListService;
use app\service\cart\UnifiedCartService;
use think\facade\Db;
use think\Request;
use think\Response;

/**
 * H5 与小程序统一共享购物车 & 配货清单协作控制器 (/api/v1/shared/*)
 */
class UnifiedCartController
{
    public function index(): Response
    {
        return ApiResponse::success((new UnifiedCartService())->getCart(Context::requireStoreId()));
    }

    public function syncCheck(Request $request): Response
    {
        $clientVersion = max(0, (int) ($request->get('client_version') ?? $request->get('version', 0)));
        return ApiResponse::success((new UnifiedCartService())->syncCheck(Context::requireStoreId(), $clientVersion));
    }

    public function batchAdd(Request $request): Response
    {
        $items = (array) $request->post('items', []);
        $rawVer = $request->post('expected_version') ?? $request->post('version');
        $expectedVersion = $rawVer !== null ? (int) $rawVer : null;
        $res = (new UnifiedCartService())->batchAddItems(Context::requireStoreId(), $items, $expectedVersion);
        return ApiResponse::success($res, '批量加购处理完成');
    }

    public function updateItem(Request $request, int $id): Response
    {
        $qty = (int) $request->put('qty', 0);
        $expectedVersion = (int) ($request->put('expected_version') ?? $request->put('version', 0));
        if ($expectedVersion <= 0) {
            throw new BusinessException(ErrorCode::VALIDATION_FAILED, '并发修改必须传入当前 cart_version(expected_version)');
        }
        $isChecked = $request->put('is_checked') !== null ? (int) $request->put('is_checked') : null;
        $res = (new UnifiedCartService())->updateItemQty(Context::requireStoreId(), $id, $qty, $expectedVersion, $isChecked);
        return ApiResponse::success($res, '数量已更新并实时同步');
    }

    public function removeItem(Request $request, int $id): Response
    {
        $expectedVersion = (int) ($request->param('expected_version') ?? $request->param('version', 0));
        if ($expectedVersion <= 0) {
            throw new BusinessException(ErrorCode::VALIDATION_FAILED, '删除商品必须传入当前 cart_version(expected_version)');
        }
        return ApiResponse::success((new UnifiedCartService())->removeItem(Context::requireStoreId(), $id, $expectedVersion), '商品已移除');
    }

    public function recover(Request $request): Response
    {
        $batchNo = trim((string) $request->post('batch_no', ''));
        if ($batchNo === '') {
            throw new BusinessException(ErrorCode::VALIDATION_FAILED, '缺少过期批次号 batch_no');
        }
        return ApiResponse::success((new UnifiedCartService())->recoverExpiredCart(Context::requireStoreId(), $batchNo), '过期购物车已按最新价格与库存恢复');
    }

    /**
     * 门店确认总部配货清单（标记 store_confirmed_at 并广播给 H5）
     */
    public function confirmPickingList(Request $request, int $id): Response
    {
        if (Context::terminal() !== 'MINIAPP') {
            throw new BusinessException(ErrorCode::FORBIDDEN, '仅门店店长可在小程序端确认配货清单', null, 403);
        }
        $version = (int) $request->post('version', 0);
        $storeId = Context::requireStoreId();
        $pickingSvc = new PickingListService();
        $list = $pickingSvc->assertReadyForCheckout($storeId, $id, $version);

        $now = date('Y-m-d H:i:s');
        Db::name('picking_lists')->where('id', $id)->update([
            'store_confirmed_by_user_id' => Context::actorId(),
            'store_confirmed_at'         => $now,
            'version'                    => (int) $list['version'] + 1,
            'updated_at'                 => $now,
        ]);

        return ApiResponse::success($pickingSvc->detail($storeId, $id), '门店已确认配货清单');
    }

    public function logs(Request $request): Response
    {
        $pickingId = (int) $request->get('picking_list_id', 0);
        $limit = (int) $request->get('limit', 50);
        return ApiResponse::success((new UnifiedCartService())->listLogs(Context::requireStoreId(), $pickingId, $limit));
    }
}
