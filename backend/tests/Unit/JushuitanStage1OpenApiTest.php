<?php

declare(strict_types=1);

namespace tests\Unit;

use app\integration\Jushuitan\Auth\JushuitanTokenManager;
use app\integration\Jushuitan\Client\JushuitanSigner;
use app\integration\Jushuitan\Client\OpenApiResponse;
use PHPUnit\Framework\TestCase;

/**
 * 第一阶段单元测试：新版 OpenAPI 签名器、响应识别与动态 Token 窗口判定
 */
final class JushuitanStage1OpenApiTest extends TestCase
{
    public function testOfficialMd5Vector1GetInitTokenFromDoc70(): void
    {
        $signer = new JushuitanSigner();
        $sign = $signer->sign('e9c5ca33fecb404b8e6cdbd0ef4a6d25', [
            'app_key'    => '5b53060f23d84ddf9703056e84fa5a2d',
            'timestamp'  => '1639128407',
            'grant_type' => 'authorization_code',
            'charset'    => 'utf-8',
            'code'       => '123456',
        ]);
        $this->assertSame('05e3a51e19e0883afd1882ccd309e0b9', $sign);
    }

    public function testOfficialMd5Vector2ChineseBizFromDoc70(): void
    {
        $signer = new JushuitanSigner();
        $sign = $signer->sign('e9c5ca33fecb404b8e6cdbd0ef4a6d25', [
            'app_key'      => '5b53060f23d84ddf9703056e84fa5a2d',
            'access_token' => 'd7b01bf0842a4742a9450e21ffd95f60',
            'timestamp'    => '1639128407',
            'version'      => '2',
            'charset'      => 'utf-8',
            'biz'          => '{"page_index":"1","page_size":"100","nicks":["老板"]}',
        ]);
        $this->assertSame('395f5a78b446be465ac03a02491296c7', $sign);
    }

    public function testSignerPreservesZeroAndFalseAndExcludesEmptyAndSign(): void
    {
        $signer = new JushuitanSigner();
        $normalized = $signer->normalizeParams([
            'sign'      => 'must_ignore',
            'empty_str' => '',
            'null_val'  => null,
            'zero_int'  => 0,
            'zero_str'  => '0',
            'bool_f'    => false,
            'bool_t'    => true,
            'biz'       => ['title' => '牛肉/箱装', 'qty' => 0],
        ]);

        $this->assertArrayNotHasKey('sign', $normalized);
        $this->assertArrayNotHasKey('empty_str', $normalized);
        $this->assertArrayNotHasKey('null_val', $normalized);
        $this->assertSame('0', $normalized['zero_int']);
        $this->assertSame('0', $normalized['zero_str']);
        $this->assertSame('false', $normalized['bool_f']);
        $this->assertSame('true', $normalized['bool_t']);
        $this->assertSame('{"title":"牛肉/箱装","qty":0}', $normalized['biz']);
    }

    public function testDynamicTokenRefreshWindowSupports30DaysAnd1Year(): void
    {
        $mgr = new JushuitanTokenManager();
        $now = 1700000000;

        // 30天模式：剩余 20 天不刷新，剩余 10 小时（<12h）触发刷新
        $this->assertFalse($mgr->needsRefresh($now + 20 * 86400, 30 * 86400, $now));
        $this->assertTrue($mgr->needsRefresh($now + 10 * 3600, 30 * 86400, $now));

        // 正式商家 1 年模式：剩余 180 天不刷新，剩余 6 小时触发刷新
        $this->assertFalse($mgr->needsRefresh($now + 180 * 86400, 365 * 86400, $now));
        $this->assertTrue($mgr->needsRefresh($now + 6 * 3600, 365 * 86400, $now));

        // 短周期测试 Token（如 3600s）：提前窗口按 TTL/4 = 900s 动态收缩
        $this->assertFalse($mgr->needsRefresh($now + 1800, 3600, $now));
        $this->assertTrue($mgr->needsRefresh($now + 600, 3600, $now));
    }

    public function testOpenApiResponseDistinguishesHttpAndBizCodeAndTokenErrors(): void
    {
        $ok = new OpenApiResponse(200, 0, '执行成功', ['datas' => []], '{"code":0}', 42);
        $this->assertTrue($ok->isSuccess());
        $this->assertFalse($ok->isTokenInvalid());

        $bizFail = new OpenApiResponse(200, 400, '商品编码不存在', null, '{"code":400}', 55);
        $this->assertFalse($bizFail->isSuccess());
        $this->assertFalse($bizFail->isTokenInvalid());

        $tokenFail = new OpenApiResponse(200, 100, 'access_token已过期，请重新授权', null, '{"code":100}', 31);
        $this->assertFalse($tokenFail->isSuccess());
        $this->assertTrue($tokenFail->isTokenInvalid());

        $httpFail = new OpenApiResponse(502, 0, 'Bad Gateway', null, '<html>502</html>', 120);
        $this->assertFalse($httpFail->isSuccess());
    }
}
