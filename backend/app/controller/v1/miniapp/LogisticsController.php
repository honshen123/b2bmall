<?php

declare(strict_types=1);

namespace app\controller\v1\miniapp;

use app\common\ApiResponse;
use app\common\Context;
use app\service\logistics\LogisticsService;
use app\validate\FulfillmentAfterSaleValidate;
use think\Request;
use think\Response;

class LogisticsController
{
    public function scan(Request $request): Response
    {
        $data = (new FulfillmentAfterSaleValidate())->checkOrFail($request->get(), 'scan');
        return ApiResponse::success((new LogisticsService())->scanTrackingForStore(Context::requireStoreId(), (string) $data['tracking_no']));
    }

    public function orderShipments(int $id): Response
    {
        return ApiResponse::success((new LogisticsService())->getOrderShipments($id, Context::requireStoreId()));
    }

    public function packageTraces(int $packageId): Response
    {
        return ApiResponse::success((new LogisticsService())->getPackageTraces($packageId, Context::requireStoreId()));
    }

    public function confirmPackageReceive(int $packageId): Response
    {
        return ApiResponse::success(
            (new LogisticsService())->confirmPackageReceive(Context::requireStoreId(), $packageId, Context::actorId()),
            '包裹签收成功'
        );
    }
}
