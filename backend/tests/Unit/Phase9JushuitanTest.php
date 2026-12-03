<?php

declare(strict_types=1);

namespace tests\Unit;

use app\integration\Jushuitan\Legacy\JushuitanInventoryService;
use app\integration\Jushuitan\Legacy\JushuitanSignService;
use PHPUnit\Framework\TestCase;

final class Phase9JushuitanTest extends TestCase
{
    public function testOfficialDoc70SignVectorsMatchExactly(): void
    {
        $signer = new JushuitanSignService();

        // 官方 docId=70 公开测试向量1 (getInitToken)
        $s1 = $signer->sign('e9c5ca33fecb404b8e6cdbd0ef4a6d25', [
            'app_key'    => '5b53060f23d84ddf9703056e84fa5a2d',
            'timestamp'  => '1639128407',
            'grant_type' => 'authorization_code',
            'charset'    => 'utf-8',
            'code'       => '123456',
        ]);
        $this->assertSame('05e3a51e19e0883afd1882ccd309e0b9', $s1);

        // 官方 docId=70 公开测试向量2 (/open/shops/query 含中文biz)
        $s2 = $signer->sign('e9c5ca33fecb404b8e6cdbd0ef4a6d25', [
            'app_key'      => '5b53060f23d84ddf9703056e84fa5a2d',
            'access_token' => 'd7b01bf0842a4742a9450e21ffd95f60',
            'timestamp'    => '1639128407',
            'version'      => '2',
            'charset'      => 'utf-8',
            'biz'          => '{"page_index":"1","page_size":"100","nicks":["老板"]}',
        ]);
        $this->assertSame('395f5a78b446be465ac03a02491296c7', $s2);
    }

    public function testSignPreservesZeroAndFalseWhileSkippingEmptyAndNull(): void
    {
        $signer = new JushuitanSignService();
        $sigWithZeroFalse = $signer->sign('secret_demo', [
            'a'     => 0,
            'b'     => '0',
            'c'     => false,
            'empty' => '',
            'nil'   => null,
            'sign'  => 'ignored',
        ]);
        $expected = md5('secret_demoa0b0cfalse');
        $this->assertSame($expected, $sigWithZeroFalse);
    }

    public function testInventoryFormulaNeverUsesRawQtyDirectly(): void
    {
        $svc = new JushuitanInventoryService();
        $allocatable = $svc->calculateOrderAllocatableQty([
            'qty'           => 100,
            'order_lock'    => 20,
            'pick_lock'     => 10,
            'lock_qty'      => 5,
            'defective_qty' => 8,
            'virtual_qty'   => 50,
        ], true, false);

        // 100 - 20 - 5 - 10 = 65 (不加 virtual_qty，严禁直接返回 100)
        $this->assertSame(65, $allocatable);
    }
}
