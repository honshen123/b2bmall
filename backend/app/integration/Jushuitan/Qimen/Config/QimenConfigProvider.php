<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Qimen\Config;

use app\service\system\SystemConfigService;

/**
 * 聚水潭奇门对接动态配置提供器
 * 优先级：后台动态配置中心 (system_configs AES-256-GCM + Redis) > 服务端环境变量 (.env 兜底)
 * 约束：代码仓库中不包含任何硬编码密钥、奇门网关 URL 或未经确认的 method 名称。
 */
final class QimenConfigProvider
{
    public function __construct(
        private readonly ?SystemConfigService $configService = null
    ) {
    }

    public function getConfig(): array
    {
        $cfg = $this->configService ?? new SystemConfigService();

        return [
            'enabled'        => $cfg->getBool('jst_qimen_enabled', false),
            'driver'         => strtolower(trim($cfg->getString('jst_qimen_driver', (string) env('JST_QIMEN.DRIVER', 'pending')))),
            'env'            => strtolower(trim($cfg->getString('jst_qimen_env', (string) env('JST_QIMEN.ENV', 'sandbox')))),
            'gateway_url'    => trim($cfg->getString('jst_qimen_gateway_url', (string) env('JST_QIMEN.GATEWAY_URL', ''))),
            'app_key'        => trim($cfg->getString('jst_qimen_app_key', (string) env('JST_QIMEN.APP_KEY', ''))),
            'app_secret'     => trim($cfg->getString('jst_qimen_app_secret', (string) env('JST_QIMEN.APP_SECRET', ''))),
            'target_app_key' => trim($cfg->getString('jst_qimen_target_app_key', (string) env('JST_QIMEN.TARGET_APP_KEY', ''))),
            'customer_id'    => trim($cfg->getString('jst_qimen_customer_id', (string) env('JST_QIMEN.CUSTOMER_ID', ''))),
            'shop_id'        => trim($cfg->getString('jst_qimen_shop_id', (string) env('JST_QIMEN.SHOP_ID', ''))),
            'format'         => strtolower(trim($cfg->getString('jst_qimen_format', 'json'))),
            'timeout'        => max(3, $cfg->getInt('jst_qimen_timeout_seconds', 15)),
            'max_retry'      => max(1, $cfg->getInt('jst_qimen_max_retry', 5)),
            'methods'        => [
                'order_push'   => trim($cfg->getString('jst_qimen_method_order_push', '')),
                'order_status' => trim($cfg->getString('jst_qimen_method_order_status', '')),
                'outbound'     => trim($cfg->getString('jst_qimen_method_outbound', '')),
                'logistics'    => trim($cfg->getString('jst_qimen_method_logistics', '')),
            ],
            'alert_error_rate' => max(1, $cfg->getInt('jst_qimen_alert_error_rate', 20)),
        ];
    }

    /**
     * 检查正式奇门调用所需的最小配置是否已完备
     */
    public function inspectReadiness(): array
    {
        $c = $this->getConfig();
        $missing = [];
        if ($c['gateway_url'] === '') {
            $missing[] = 'jst_qimen_gateway_url (奇门官方网关URL)';
        }
        if ($c['app_key'] === '') {
            $missing[] = 'jst_qimen_app_key (奇门AppKey)';
        }
        if ($c['app_secret'] === '') {
            $missing[] = 'jst_qimen_app_secret (奇门AppSecret)';
        }
        if ($c['methods']['order_push'] === '') {
            $missing[] = 'jst_qimen_method_order_push (订单推送method名)';
        }

        return [
            'ready'   => empty($missing) && $c['driver'] !== 'pending',
            'driver'  => $c['driver'],
            'env'     => $c['env'],
            'missing' => $missing,
        ];
    }
}
