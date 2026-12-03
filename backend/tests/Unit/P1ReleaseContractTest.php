<?php

declare(strict_types=1);

namespace tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * V11 上线前 P1 阻断项回归契约测试
 */
class P1ReleaseContractTest extends TestCase
{
    public function testJstOpenApiQueuesMatchSupervisorConfig(): void
    {
        $doc = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/DEPLOYMENT_LINUX_NGINX.md');
        $this->assertStringContainsString('jst_openapi_order_push', $doc);
        $this->assertStringContainsString('jst_openapi_aftersale_push', $doc);
        $this->assertStringContainsString('jst_openapi_outbound', $doc);
    }

    public function testMigrationRunnerAvoidsFetchKeyPairAndChecksChecksum(): void
    {
        $mig = (string) file_get_contents(dirname(__DIR__, 2) . '/database/migrate.php');
        $this->assertStringNotContainsString('FETCH_KEY_PAIR', $mig);
        $this->assertStringContainsString('FETCH_ASSOC', $mig);
        $this->assertStringContainsString('CHECKSUM_MISMATCH', $mig);
    }

    public function testWechatPayCallbackUrlsMatchRegisteredRoutes(): void
    {
        $routes = (string) file_get_contents(dirname(__DIR__, 2) . '/route/v1.php');
        $envExample = (string) file_get_contents(dirname(__DIR__, 2) . '/.env.example');
        $wxDoc = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/WECHAT_PAY_CONFIG.md');

        $this->assertStringContainsString("wechat/pay-notify", $routes);
        $this->assertStringContainsString("wechat/refund-notify", $routes);
        $this->assertStringContainsString('/api/v1/callback/wechat/pay-notify', $envExample);
        $this->assertStringContainsString('/api/v1/callback/wechat/refund-notify', $envExample);
        $this->assertStringContainsString('/api/v1/callback/wechat/pay-notify', $wxDoc);
        $this->assertStringContainsString('/api/v1/callback/wechat/refund-notify', $wxDoc);
    }

    public function testRoleLifecycleRoutesAreRegistered(): void
    {
        $routes = (string) file_get_contents(dirname(__DIR__, 2) . '/route/v1.php');
        $this->assertStringContainsString("RbacController/updateRole", $routes);
        $this->assertStringContainsString("RbacController/copyRole", $routes);
        $this->assertStringContainsString("RbacController/deleteRole", $routes);
    }

    public function testWebSocketProtocolConsistency(): void
    {
        $srv = (string) file_get_contents(dirname(__DIR__, 2) . '/app/websocket/CartSyncServer.php');
        $h5Ws = (string) file_get_contents(dirname(__DIR__, 3) . '/h5-hq-picking/src/utils/wsClient.ts');
        $miniWs = (string) file_get_contents(dirname(__DIR__, 3) . '/miniapp-store/src/utils/wsClient.ts');

        $this->assertStringContainsString("'data'      => \$payload", $srv);
        $this->assertStringContainsString("str_replace('.', '_', \$event)", $srv);
        $this->assertStringContainsString("type: 'switch_store'", $h5Ws);
        $this->assertStringNotContainsString('your-b2b-mall.com', $h5Ws);
        $this->assertStringNotContainsString('your-b2b-mall.com', $miniWs);
    }

    public function testJushuitanCallbackUrlConsistency(): void
    {
        $routes = (string) file_get_contents(dirname(__DIR__, 2) . '/route/v1.php');
        $doc = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/JUSHUITAN_INTEGRATION.md');
        $ctrl = (string) file_get_contents(dirname(__DIR__, 2) . '/app/integration/Jushuitan/Webhook/JushuitanMessagePushController.php');

        $this->assertStringContainsString("jushuitan/message-push", $routes);
        $this->assertStringContainsString('/api/v1/callback/jushuitan/message-push', $doc);
        $this->assertStringNotContainsString('/api/v1/webhooks/jushuitan/', $doc);
        $this->assertStringContainsString('/api/v1/callback/jushuitan/message-push', $ctrl);
        $this->assertStringNotContainsString('/api/v1/callbacks/', $ctrl);
    }

    public function testJushuitanAfterSaleStatusAndPreShipInterceptConsistency(): void
    {
        $srv = (string) file_get_contents(dirname(__DIR__, 2) . '/app/integration/Jushuitan/Service/JushuitanAfterSaleService.php');
        $map = (string) file_get_contents(dirname(__DIR__, 2) . '/app/integration/Jushuitan/Mapper/JushuitanAfterSaleMapper.php');

        $this->assertStringContainsString("'WAIT_RETURN_GOODS'", $srv);
        $this->assertStringContainsString("'WAIT_WAREHOUSE_RECEIVE'", $srv);
        $this->assertStringContainsString("\$order['order_status']", $srv);
        $this->assertStringContainsString("\$afterSale['status']", $map);
        $this->assertStringContainsString("'WAIT_RETURN_GOODS'", $map);
        $this->assertStringContainsString("'WAIT_WAREHOUSE_RECEIVE'", $map);
    }
}
