<?php

declare(strict_types=1);

namespace tests\Unit;

use app\service\system\SystemConfigService;
use PHPUnit\Framework\TestCase;

/**
 * 动态配置中心与微信支付后台配置核心规则单元测试
 */
final class DynamicConfigCenterTest extends TestCase
{
    public function testGroupMetaContainsWechatPayAndCoreModules(): void
    {
        $groups = SystemConfigService::GROUP_META;
        $this->assertArrayHasKey('WECHAT_PAY', $groups);
        $this->assertSame('支付管理 -> 微信支付', $groups['WECHAT_PAY']['menu']);
        $this->assertArrayHasKey('WECHAT_MINIAPP', $groups);
        $this->assertArrayHasKey('JUSHUITAN', $groups);
        $this->assertArrayHasKey('STORAGE', $groups);
        $this->assertArrayHasKey('ORDER', $groups);
        $this->assertArrayHasKey('NOTIFY', $groups);
    }

    public function testMaskPlaceholderIsConstantAndNonEmpty(): void
    {
        $this->assertSame('***ENCRYPTED***', SystemConfigService::MASK_PLACEHOLDER);
    }
}
