<?php

declare(strict_types=1);

namespace tests\Unit;

use app\middleware\OperationLogMiddleware;
use app\middleware\RbacPermissionMiddleware;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * RBAC 权限体系、H5 岗位路由保护与操作审计脱敏自动化单元测试
 */
final class RbacAndAuditSecurityTest extends TestCase
{
    public function testOperationLogMasksAllSensitiveFieldsRecursively(): void
    {
        $mw = new OperationLogMiddleware();
        $payload = [
            'username'       => 'ops01',
            'password'       => 'PlainSecret123!',
            'new_password'   => 'AnotherSecret456!',
            'api_v3_key'     => '32bytewechatapiv3keyvalue123456',
            'webhook_secret' => 'jst_webhook_secret_999',
            'nested'         => [
                'access_token' => 'eyJhbGciOiJIUzI1NiJ9.xxx',
                'private_key'  => '-----BEGIN PRIVATE KEY-----',
                'store_name'   => '星悦咖啡·静安旗舰店',
            ],
        ];

        $masked = $mw->maskSensitive($payload);

        $this->assertSame('ops01', $masked['username']);
        $this->assertSame('***MASKED***', $masked['password']);
        $this->assertSame('***MASKED***', $masked['new_password']);
        $this->assertSame('***MASKED***', $masked['api_v3_key']);
        $this->assertSame('***MASKED***', $masked['webhook_secret']);
        $this->assertSame('***MASKED***', $masked['nested']['access_token']);
        $this->assertSame('***MASKED***', $masked['nested']['private_key']);
        $this->assertSame('星悦咖啡·静安旗舰店', $masked['nested']['store_name']);
    }

    public function testRbacPermissionMiddlewareMatchesExactAndAliasCodes(): void
    {
        $mw = new RbacPermissionMiddleware();
        $ref = new ReflectionMethod($mw, 'matchesPermission');
        $ref->setAccessible(true);

        $this->assertTrue($ref->invoke($mw, 'store:audit', ['store:list', 'store:audit']));
        $this->assertTrue($ref->invoke($mw, 'store:update', ['store:edit']));
        $this->assertTrue($ref->invoke($mw, 'product:publish', ['product:write']));
        $this->assertTrue($ref->invoke($mw, 'inventory:adjust', ['stock:reconcile']));
        $this->assertFalse($ref->invoke($mw, 'aftersale:refund', ['store:list', 'order:list']));
        $this->assertFalse($ref->invoke($mw, 'h5:picking:replace', ['h5:store:view', 'h5:picking:publish']));
    }

    public function testRoutesContainH5RbacAndRoleLifecycleProtection(): void
    {
        $routeFile = dirname(__DIR__, 2) . '/route/v1.php';
        $content = (string) file_get_contents($routeFile);

        $this->assertStringContainsString("RbacPermissionMiddleware::class, 'h5:picking:publish'", $content);
        $this->assertStringContainsString("RbacPermissionMiddleware::class, 'h5:picking:replace'", $content);
        $this->assertStringContainsString("RbacPermissionMiddleware::class, 'h5:order:view'", $content);
        $this->assertStringContainsString("RbacPermissionMiddleware::class, 'h5:aftersale:view'", $content);
        $this->assertStringContainsString("RbacPermissionMiddleware::class, 'h5:stats:view'", $content);
        $this->assertStringContainsString("RbacController/updateRole", $content);
        $this->assertStringContainsString("RbacController/copyRole", $content);
        $this->assertStringContainsString("RbacController/deleteRole", $content);
    }

    public function testRbacSqlMigrationContainsAllThreeH5RolesAndAuditColumns(): void
    {
        $sqlFile = dirname(__DIR__, 2) . '/database/sql/003_rbac_permissions_and_audit.sql';
        $sql = (string) file_get_contents($sqlFile);

        $this->assertStringContainsString("'HQ_PICKER'", $sql);
        $this->assertStringContainsString("'HQ_PICKING_SUPERVISOR'", $sql);
        $this->assertStringContainsString("'HQ_ADMIN'", $sql);
        $this->assertStringContainsString('before_data', $sql);
        $this->assertStringContainsString('after_data', $sql);
        $this->assertStringContainsString('result_status', $sql);
    }
}
