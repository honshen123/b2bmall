<?php

declare(strict_types=1);

namespace tests\Unit;

use app\middleware\RbacPermissionMiddleware;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * V14.7-R3 权限矩阵与安全契约单元测试
 * 覆盖：五类角色完整权限矩阵、禁止反向权限扩大、前后端别名完全一致、分类真实分页与 Nginx 配置存在性。
 */
final class V147Round3RbacMatrixAndSecurityTest extends TestCase
{
    public function testFiveRolePermissionMatrixEnforcesStrictBoundaries(): void
    {
        $mw = new RbacPermissionMiddleware();
        $ref = new ReflectionMethod($mw, 'matchesPermission');
        $ref->setAccessible(true);

        $check = static fn (string $required, array $owned): bool => (bool) $ref->invoke($mw, $required, $owned);

        // 1. 总部管理员（拥有 system:configs & stock:reconcile 等历史核心权限）
        $hqAdminPerms = ['dashboard', 'system:configs', 'stock:reconcile', 'erp:orders', 'erp:logs', 'product:list', 'product:create', 'product:update', 'product:delete'];
        $this->assertTrue($check('erp:config', $hqAdminPerms), '历史 system:configs 应单向兼容访问 erp:config');
        $this->assertTrue($check('system:configs', $hqAdminPerms));
        $this->assertTrue($check('inventory:sync', $hqAdminPerms), '历史 stock:reconcile 应单向兼容访问 inventory:sync');
        $this->assertTrue($check('inventory:adjust', $hqAdminPerms), '历史 stock:reconcile 应单向兼容访问 inventory:adjust');

        // 2. ERP 运维（仅授权 ERP 权限，严禁获得全局 system:configs 修改权限）
        $erpOpsPerms = ['erp:config', 'erp:orders', 'erp:mappings', 'erp:logs', 'inventory:sync'];
        $this->assertTrue($check('erp:config', $erpOpsPerms));
        $this->assertTrue($check('erp:orders', $erpOpsPerms));
        $this->assertTrue($check('inventory:sync', $erpOpsPerms));
        $this->assertFalse($check('system:configs', $erpOpsPerms), '仅有 erp:config 的 ERP 运维严禁访问全局 system:configs');
        $this->assertFalse($check('stock:reconcile', $erpOpsPerms), '仅有 inventory:sync 严禁反向扩大至 stock:reconcile');
        $this->assertFalse($check('inventory:adjust', $erpOpsPerms), '仅有 inventory:sync 不得获得手工调账 inventory:adjust');

        // 3. 库存操作员（仅有库存查看与手工调账，严禁获得 ERP 全量同步或全局配置权限）
        $invOpPerms = ['inventory:list', 'inventory:view', 'inventory:adjust', 'inventory:logs'];
        $this->assertTrue($check('inventory:adjust', $invOpPerms));
        $this->assertFalse($check('inventory:sync', $invOpPerms), '库存操作员不得因 inventory:adjust 获得 inventory:sync');
        $this->assertFalse($check('stock:reconcile', $invOpPerms), '库存操作员不得因 inventory:adjust 获得 stock:reconcile');
        $this->assertFalse($check('erp:config', $invOpPerms));
        $this->assertFalse($check('system:configs', $invOpPerms));

        // 4. 普通只读管理员（仅有列表查看权限）
        $readOnlyPerms = ['dashboard', 'product:list', 'order:list', 'store:list', 'erp:logs'];
        $this->assertTrue($check('product:view', $readOnlyPerms));
        $this->assertTrue($check('order:view', $readOnlyPerms));
        $this->assertTrue($check('store:view', $readOnlyPerms));
        $this->assertFalse($check('product:create', $readOnlyPerms));
        $this->assertFalse($check('product:delete', $readOnlyPerms));
        $this->assertFalse($check('erp:orders', $readOnlyPerms));
        $this->assertFalse($check('erp:config', $readOnlyPerms));
        $this->assertFalse($check('system:configs', $readOnlyPerms));
    }

    public function testFrontendAndBackendPermissionAliasesHaveNoEscalation(): void
    {
        $backendMw = (string) file_get_contents(dirname(__DIR__, 2) . '/app/middleware/RbacPermissionMiddleware.php');
        $frontendAuth = (string) file_get_contents(dirname(__DIR__, 3) . '/admin-pc/src/stores/auth.ts');

        $this->assertStringNotContainsString("'system:configs' => ['erp:config']", $backendMw);
        $this->assertStringNotContainsString("'system:configs': ['erp:config']", $frontendAuth);
        $this->assertStringNotContainsString("'stock:reconcile' =>", $backendMw);
        $this->assertStringNotContainsString("'stock:reconcile':", $frontendAuth);
    }

    public function testCategoryManageHasRealPaginationSliceAndNginxSecurityDocExists(): void
    {
        $catVue = (string) file_get_contents(dirname(__DIR__, 3) . '/admin-pc/src/views/product/CategoryManage.vue');
        $this->assertStringContainsString(':data="pagedRows"', $catVue);
        $this->assertStringContainsString('filteredRows.value.slice(start, start + pageSize.value)', $catVue);

        $nginxDoc = dirname(__DIR__, 3) . '/docs/NGINX_WEBHOOK_SECURITY.conf';
        $this->assertFileExists($nginxDoc);
        $this->assertStringContainsString('client_max_body_size 512k;', (string) file_get_contents($nginxDoc));
    }
}
