<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;

/**
 * AES-256-GCM 敏感配置加解密服务（用于 system_configs 密钥保护）
 */
final class CryptoService
{
    private const CIPHER = 'aes-256-gcm';

    public function encrypt(string $plaintext, ?string $rawKey = null): string
    {
        $key = $this->deriveKey($rawKey);
        $iv = random_bytes(12);
        $tag = '';

        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($ciphertext === false) {
            throw new BusinessException(ErrorCode::INTERNAL_ERROR, '敏感数据加密失败', null, 500);
        }

        return base64_encode($iv . $tag . $ciphertext);
    }

    public function decrypt(string $encoded, ?string $rawKey = null): string
    {
        $key = $this->deriveKey($rawKey);
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) < 28) {
            throw new BusinessException(ErrorCode::INTERNAL_ERROR, '密文格式损坏', null, 500);
        }

        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);

        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plaintext === false) {
            throw new BusinessException(ErrorCode::INTERNAL_ERROR, '敏感数据解密验签失败', null, 500);
        }

        return $plaintext;
    }

    private function deriveKey(?string $rawKey = null): string
    {
        $keySource = $rawKey ?? (string) env('CRYPTO.APP_KEY', '');
        if (strlen($keySource) < 16) {
            throw new BusinessException(ErrorCode::INTERNAL_ERROR, 'CRYPTO.APP_KEY 未正确配置', null, 500);
        }
        return hash('sha256', $keySource, true);
    }
}
