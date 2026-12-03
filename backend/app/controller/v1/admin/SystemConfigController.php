<?php

declare(strict_types=1);

namespace app\controller\v1\admin;

use app\common\Context;
use app\common\exception\BusinessException;
use app\common\ApiResponse;
use app\enum\ErrorCode;
use app\service\system\SystemConfigService;
use think\Request;
use think\Response;

/**
 * 后台全局动态配置中心控制器
 * 统一管理：微信小程序、短信、订单/库存/截单/购物车规则、聚水潭ERP参数、OSS存储、微信服务通知模板
 */
final class SystemConfigController
{
    /**
     * GET /api/v1/admin/configs/groups
     * 返回所有动态配置分组清单
     */
    public function groups(): Response
    {
        $list = [];
        foreach (SystemConfigService::GROUP_META as $code => $meta) {
            $list[] = [
                'group' => $code,
                'label' => $meta['label'],
                'menu'  => $meta['menu'],
            ];
        }
        return ApiResponse::success($list);
    }

    /**
     * GET /api/v1/admin/configs?group=JUSHUITAN
     * 按分组或全量查询后台动态配置（敏感字段自动脱敏）
     */
    public function index(Request $request): Response
    {
        $group = trim((string) $request->get('group', ''));
        $rows = (new SystemConfigService())->listByGroup($group !== '' ? $group : null);
        return ApiResponse::success($rows);
    }

    /**
     * PUT /api/v1/admin/configs/batch
     * 按分组批量保存动态配置，提交即写入数据库并即时失效 Redis 缓存
     * Body: { "group": "ORDER", "items": { "order_pay_timeout_minutes": 15, ... } }
     */
    public function batchUpdate(Request $request): Response
    {
        $group = strtoupper(trim((string) $request->post('group', '')));
        $items = $request->post('items');

        if ($group === '' || !isset(SystemConfigService::GROUP_META[$group])) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '无效的配置分组 group');
        }
        if (!is_array($items) || empty($items)) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, 'items 配置集合不能为空');
        }

        $updatedKeys = (new SystemConfigService())->batchSave($group, $items, Context::actorId());

        return ApiResponse::success([
            'group'        => $group,
            'updated_keys' => $updatedKeys,
        ], '系统配置已保存并热更新生效');
    }

    /**
     * POST /api/v1/admin/configs/cache/clear
     * 手动强制刷新全量动态配置 Redis 缓存
     */
    public function clearCache(): Response
    {
        $count = (new SystemConfigService())->clearAllCache();
        return ApiResponse::success(['cleared_count' => $count], '系统配置缓存已刷新');
    }
}
