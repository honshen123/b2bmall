<?php

declare(strict_types=1);

namespace tests\Unit;

use app\common\Context;
use app\common\exception\BusinessException;
use app\common\service\CryptoService;
use app\enum\ErrorCode;
use PHPUnit\Framework\TestCase;

final class FoundationTest extends TestCase
{
    public function testCryptoEncryptAndDecryptRoundTrip(): void
    {
        $crypto = new CryptoService();
        $key = 'unit_test_aes_256_gcm_secret_key_32b';
        $plain = 'wx_api_v3_secret_demo_2026';

        $cipher = $crypto->encrypt($plain, $key);
        $this->assertNotSame($plain, $cipher);
        $this->assertSame($plain, $crypto->decrypt($cipher, $key));
    }

    public function testContextStoreIsolationThrowsWithoutStoreId(): void
    {
        Context::reset();
        $this->expectException(BusinessException::class);
        $this->expectExceptionCode(ErrorCode::STORE_ISOLATION_DENIED->value);
        Context::requireStoreId();
    }

    public function testContextStoreIsolationReturnsBoundStoreId(): void
    {
        Context::reset();
        Context::setIdentity('MINIAPP', 'USER', 1001, '静安陈店长', 101);
        $this->assertSame(101, Context::requireStoreId());
        $this->assertSame('MINIAPP', Context::terminal());
    }
}
