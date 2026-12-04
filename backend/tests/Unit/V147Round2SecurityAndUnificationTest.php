<?php

declare(strict_types=1);

namespace tests\Unit;

use app\common\service\RedisDistributedLock;
use app\integration\Jushuitan\Auth\JushuitanTokenManager;
use app\integration\Jushuitan\Webhook\JushuitanMessagePushVerifier;
use app\middleware\RbacPermissionMiddleware;
use app\service\payment\PaymentService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * V14.7 第二轮源码整改单元测试
 * 覆盖：
 * 1. 生产路由/控制器/队列彻底切断 Legacy/奇门旧服务调用；
 * 2. JushuitanTokenManager 与 PaymentService 彻底移除 PID/固定 '1' 与无条件 del()；
 * 3. Webhook 独立签名计算、重放窗口与路由限流契约；
 * 4. 前后端 RBAC 权限别名(erp:config <-> system:configs, inventory:sync <-> stock:reconcile)一致性。
 */
final class V147Round2SecurityAndUnificationTest extends TestCase
{
    public function testNoProductionEntryCallsLegacyJushuitanServices(): void
    {
        $root = dirname(__DIR__, 2);
        $files = [
            $root . '/app/controller/v1/admin/ErpAdminController.php',
            $root . '/app/controller/v1/admin/ErpOpenApiAdminController.php',
            $root . '/app/job/ErpPushOrderJob.php',
            $root . '/app/job/ErpPushAfterSaleJob.php',
            $root . '/app/job/PushOrderToErpQimenJob.php',
            $root . '/app/service/payment/PaymentService.php',
        ];

        foreach ($files as $f) {
            $code = (string) file_get_contents($f);
            $this->assertStringNotContainsString('Jushuitan\\Legacy\\', $code, "生产入口文件不得再引用 Legacy 服务: {$f}");
        }

        // route/v1.php 中旧版 jushuitan/message 必须已禁用，且新版 message-push 必须挂载限流
        $routeCode = (string) file_get_contents($root . '/route/v1.php');
        $this->assertMatchesRegularExpression('/\/\/\s*\[DISABLED_V14_7_LEGACY_BLOCKED\].*jushuitan\/message/', $routeCode);
        $this->assertStringContainsString("Route::post('jushuitan/message-push'", $routeCode);
        $this->assertStringContainsString('RateLimitMiddleware::class, 120, 60', $routeCode);
    }

    public function testTokenManagerAndPaymentServiceUseRedisDistributedLockWithoutUnsafeDelete(): void
    {
        $root = dirname(__DIR__, 2);

        $tmCode = (string) file_get_contents($root . '/app/integration/Jushuitan/Auth/JushuitanTokenManager.php');
        $this->assertStringContainsString('RedisDistributedLock', $tmCode);
        $this->assertStringNotContainsString('getmypid()', $tmCode, 'Token刷新锁严禁使用 PID 作为锁标识');
        $this->assertStringNotContainsString("Cache::store('redis')->delete(\$lockKey)", $tmCode, 'Token刷新锁严禁无条件删除锁键');

        $payCode = (string) file_get_contents($root . '/app/service/payment/PaymentService.php');
        $this->assertStringContainsString('RedisDistributedLock', $payCode);
        $this->assertStringNotContainsString("set(\$lockKey, '1'", $payCode, '微信支付锁严禁使用固定字符串 1');
        $this->assertStringNotContainsString("\$redis->del(\$lockKey)", $payCode, '微信支付锁严禁无条件删除锁键');
    }

    public function testRbacAliasesUnifiedBetweenBackendAndFrontend(): void
    {
        $mw = new RbacPermissionMiddleware();
        $ref = new ReflectionMethod($mw, 'matchesPermission');
        $ref->setAccessible(true);

        // R3 单向兼容边界：拥有 system:configs 可访问 erp:config，但仅有 erp:config 严禁访问全局 system:configs
        $this->assertTrue($ref->invoke($mw, 'erp:config', ['system:configs']));
        $this->assertFalse($ref->invoke($mw, 'system:configs', ['erp:config']));
        // 拥有 stock:reconcile 可兼容访问 inventory:sync，但仅有 inventory:sync 严禁反向扩大至 stock:reconcile
        $this->assertTrue($ref->invoke($mw, 'inventory:sync', ['stock:reconcile']));
        $this->assertFalse($ref->invoke($mw, 'stock:reconcile', ['inventory:sync']));
        // 未授权权限仍必须拒绝
        $this->assertFalse($ref->invoke($mw, 'erp:config', ['order:list']));
        $this->assertFalse($ref->invoke($mw, 'product:delete', ['product:list']));

        // 前端 auth.ts 同步包含相同别名
        $authTs = (string) file_get_contents(dirname(__DIR__, 3) . '/admin-pc/src/stores/auth.ts');
        $this->assertStringContainsString("'erp:config': ['system:configs']", $authTs);
        $this->assertStringContainsString("'inventory:sync': ['stock:reconcile']", $authTs);
    }

    public function testWebhookVerifierIndependentSignaturesAndModes(): void
    {
        $verifier = new JushuitanMessagePushVerifier();
        $body = '{"so_id":"ORD-1","io_id":"IO-1"}';
        $secret = 'independent_webhook_secret_xyz';

        $hmac = $verifier->computeExpectedSignature('hmac_sha256', $secret, ['method' => 'logistics.upload'], $body);
        $this->assertSame(hash_hmac('sha256', $body, $secret), $hmac);

        $md5 = $verifier->computeExpectedSignature('md5_sorted_query_body', $secret, ['b' => '2', 'a' => '1', 'sign' => 'ignore'], $body);
        $this->assertSame(strtolower(md5($secret . 'a1b2' . $body)), $md5);
    }
}
