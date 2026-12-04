<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Client;

use InvalidArgumentException;

/**
 * 聚水潭新版开放平台官方 MD5 签名器
 * 官方规范来源：https://openweb.jushuitan.com/doc?docId=70
 * 严格约束：
 * 1. 仅用于新版 OpenAPI，严禁混用奇门签名规则，也严禁直接用于 ERP 消息推送回调；
 * 2. 排除 sign 字段及空字符串/null，严禁误剔除 '0'、0 或 'false'；
 * 3. 按参数名 ASCII 升序排列，拼接 app_secret + key1value1 + key2value2...，UTF-8 MD5 输出 32 位小写；
 * 4. 签名前使用未 URL 编码的原始值，HTTP 发送时再由 x-www-form-urlencoded 自动编码。
 */
final class JushuitanSigner
{
    /**
     * 将业务参数数组编码为符合官方要求的 biz JSON 字符串
     */
    public function encodeBiz(array $biz): string
    {
        $json = json_encode($biz, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new InvalidArgumentException('biz 业务参数 JSON 编码失败: ' . json_last_error_msg());
        }
        return $json;
    }

    /**
     * 按新版官方 MD5 规则生成 32 位小写签名
     *
     * @param string $appSecret 开放平台 app_secret
     * @param array<string, mixed> $params 公共参数集合（含 biz 原始 JSON 字符串）
     */
    public function sign(string $appSecret, array $params): string
    {
        $filtered = $this->normalizeParams($params);
        ksort($filtered, SORT_STRING);

        $raw = $appSecret;
        foreach ($filtered as $k => $v) {
            $raw .= $k . $v;
        }

        return strtolower(md5($raw));
    }

    /**
     * 过滤 sign 与空值，同时完整保留 '0'、0 与 false（转换为字符串 'false'）
     *
     * @param array<string, mixed> $params
     * @return array<string, string>
     */
    public function normalizeParams(array $params): array
    {
        $result = [];
        foreach ($params as $key => $value) {
            $keyStr = (string) $key;
            if ($keyStr === '' || $keyStr === 'sign') {
                continue;
            }
            if ($value === null) {
                continue;
            }
            if (is_bool($value)) {
                $valStr = $value ? 'true' : 'false';
            } elseif (is_array($value)) {
                $valStr = $this->encodeBiz($value);
            } else {
                $valStr = (string) $value;
            }
            // 仅排除空字符串，绝不用 empty() 防止误删 '0'
            if ($valStr === '') {
                continue;
            }
            $result[$keyStr] = $valStr;
        }
        return $result;
    }
}
