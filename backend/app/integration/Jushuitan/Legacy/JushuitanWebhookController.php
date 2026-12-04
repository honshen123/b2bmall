<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Legacy;

use app\service\system\SystemConfigService;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;
use think\Request;
use think\Response;
use Throwable;

/**
 * 聚水潭消息推送统一接收控制器（sync_shipped 物流推送 / inventory.upload 库存推送 / trade_after_sale 售后推送）
 * 严格按聚水潭官方要求响应 {"code":"0","msg":"执行成功"}
 */
class JushuitanWebhookController
{
    public function handle(Request $request): Response
    {
        $rawBody = $request->getInput();
        $query = $request->get();
        $ip = $request->ip();

        // 1. IP 白名单校验（配置后生效）
        $cfg = new SystemConfigService();
        $allowedIps = $cfg->getJsonArray('jst_webhook_allowed_ips', []);
        if (!empty($allowedIps) && !in_array($ip, $allowedIps, true)) {
            return json(['code' => '403', 'msg' => 'IP不在白名单内'], 403);
        }

        // 2. 签名校验（旧版店铺推送开启时强校验）
        if ($cfg->getBool('jst_webhook_verify_legacy_sign', true) && !empty($query['sign'])) {
            try {
                $creds = (new JushuitanAuthService())->getActiveCredentials();
                $valid = (new JushuitanSignService())->verifyPushRequest($creds['app_secret'], $query, $rawBody);
                if (!$valid) {
                    return json(['code' => '120', 'msg' => '签名校验失败'], 401);
                }
            } catch (Throwable $e) {
                Log::channel('erp')->warning('WebhookSignCheckError: ' . $e->getMessage());
            }
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            $payload = $request->post();
        }

        $method = (string) ($query['method'] ?? $payload['event_type'] ?? $this->inferEventType($payload));
        $bizNo = (string) ($payload['so_id'] ?? $payload['outer_as_id'] ?? '');

        // 3. 落库原始报文日志
        Db::name('erp_api_logs')->insert([
            'direction'          => 'INBOUND',
            'api_name'           => $method ?: 'webhook',
            'biz_type'           => $this->resolveBizType($method),
            'biz_no'             => $bizNo,
            'request_body'       => mb_substr($rawBody, 0, 60000),
            'response_http_code' => 200,
            'response_body'      => '{"code":"0","msg":"执行成功"}',
            'is_success'         => 1,
            'created_at'         => date('Y-m-d H:i:s'),
        ]);

        // 4. Redis 幂等防重消费
        $dedupKey = 'erp:jst:webhook:' . md5($method . '|' . $rawBody);
        /** @var \Redis $redis */
        $redis = Cache::store('redis')->handler();
        if (!$redis->set($dedupKey, '1', ['nx', 'ex' => 300])) {
            return json(['code' => '0', 'msg' => '执行成功'], 200);
        }

        try {
            if ($method === 'sync_shipped' || isset($payload['l_id'], $payload['so_id'])) {
                (new JushuitanLogisticsService())->ingestShipment($payload, 'ERP_PUSH');
            } elseif ($method === 'inventory.upload' || isset($payload['datas'][0]['sku_id'])) {
                (new JushuitanInventoryService())->handleInventoryPush($payload);
            }
            return json(['code' => '0', 'msg' => '执行成功'], 200);
        } catch (Throwable $e) {
            Log::channel('erp')->error('WebhookProcessFailed', ['method' => $method, 'error' => $e->getMessage()]);
            // 释放幂等锁允许聚水潭或定时兜底补偿
            $redis->del($dedupKey);
            return json(['code' => '500', 'msg' => $e->getMessage()], 500);
        }
    }

    private function inferEventType(array $payload): string
    {
        if (isset($payload['l_id'], $payload['so_id'])) {
            return 'sync_shipped';
        }
        if (isset($payload['datas'])) {
            return 'inventory.upload';
        }
        return 'unknown';
    }

    private function resolveBizType(string $method): string
    {
        return match ($method) {
            'sync_shipped'     => 'LOGISTICS',
            'inventory.upload' => 'STOCK',
            'trade_after_sale' => 'AFTERSALE',
            default            => 'ORDER',
        };
    }
}
