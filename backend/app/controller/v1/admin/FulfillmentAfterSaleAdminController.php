<?php

declare(strict_types=1);

namespace app\controller\v1\admin;

use app\common\ApiResponse;
use app\common\Context;
use app\service\aftersale\AfterSaleService;
use app\service\aftersale\FreightCompensationService;
use app\service\logistics\LogisticsService;
use app\validate\FulfillmentAfterSaleValidate;
use think\Request;
use think\Response;

class FulfillmentAfterSaleAdminController
{
    public function orderShipments(int $id): Response
    {
        return ApiResponse::success((new LogisticsService())->getOrderShipments($id));
    }

    public function manualShip(Request $request, int $id): Response
    {
        $data = (new FulfillmentAfterSaleValidate())->checkOrFail($request->post(), 'manual_ship');
        return ApiResponse::success((new LogisticsService())->adminManualShip($id, $data, Context::actorId()), '人工拆包发货成功');
    }

    public function listAfterSales(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $res = (new AfterSaleService())->list($request->get(), null, $page, $pageSize);
        return ApiResponse::paginated($res['list'], $res['total'], $page, $pageSize);
    }

    public function afterSaleDetail(int $id): Response
    {
        return ApiResponse::success((new AfterSaleService())->detail($id));
    }

    public function auditAfterSale(Request $request, int $id): Response
    {
        $data = (new FulfillmentAfterSaleValidate())->checkOrFail($request->post(), 'as_audit');
        return ApiResponse::success((new AfterSaleService())->audit($id, Context::actorId(), $data), '售后审核完成');
    }

    public function warehouseReceive(Request $request, int $id): Response
    {
        return ApiResponse::success(
            (new AfterSaleService())->warehouseReceive($id, Context::actorId(), (string) $request->post('remark', '')),
            '仓库退货签收成功'
        );
    }

    public function triggerRefund(int $id): Response
    {
        return ApiResponse::success((new AfterSaleService())->triggerWechatRefund($id, Context::actorId()), '微信原路退款已发起');
    }

    public function listFreightComps(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('page_size', 20)));
        $res = (new FreightCompensationService())->list(null, $request->get(), $page, $pageSize);
        return ApiResponse::paginated($res['list'], $res['total'], $page, $pageSize);
    }

    public function auditFreightComp(Request $request, int $id): Response
    {
        $data = (new FulfillmentAfterSaleValidate())->checkOrFail($request->post(), 'fc_audit');
        return ApiResponse::success((new FreightCompensationService())->audit($id, Context::actorId(), $data), '运费补偿审核完成');
    }

    public function payoutFreightComp(Request $request, int $id): Response
    {
        $data = (new FulfillmentAfterSaleValidate())->checkOrFail($request->post(), 'fc_payout');
        return ApiResponse::success((new FreightCompensationService())->recordFinancePayout($id, Context::actorId(), $data), '财务线下打款凭证登记成功');
    }
}
