<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Legacy;

/**
 * 聚水潭开放平台官方 MD5 签名服务（严格遵循 docId=70）
 * - 除 sign 及空值外按键名 ASCII 字典序升序拼接 key1value1...
 * - 严禁使用 empty()，确保数值 0 / 字符串 "0" / 布尔 false 正确参与签名
 * - biz 复杂 JSON 串整体拼接不拆排；签名前不 URL 编码，传输时由 HTTP 表单编码
 */
final class JushuitanSignService
{
    public function sign(string $appSecret, array $params): string
    {
        ksort($params, SORT_STRING);
        $buffer = $appSecret;

        foreach ($params as $key => $value) {
            $k = (string) $key;
            if ($k === '' || $k === 'sign' || $value === null) {
                continue;
            }

            if (is_bool($value)) {
                $valStr = $value ? 'true' : 'false';
            } elseif (is_array($value)) {
                $valStr = (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } else {
                $valStr = (string) $value;
            }

            if ($valStr === '') {
                continue;
            }

            $buffer .= $k . $valStr;
        }

        return md5($buffer);
    }

    /**
     * 校验旧版店铺消息推送签名（docId=302: partnerid/method/ts/sign，10分钟误差窗口）
     */
    public function verifyPushRequest(string $appSecret, array $queryParams, string $rawBody = ''): bool
    {
        $ts = (int) ($queryParams['ts'] ?? $queryParams['timestamp'] ?? 0);
        if ($ts > 0 && abs(time() - $ts) > 600) {
            return false;
        }

        $providedSign = strtolower(trim((string) ($queryParams['sign'] ?? '')));
        if ($providedSign === '') {
            return false;
        }

        $calcParams = $queryParams;
        if ($rawBody !== '' && !isset($calcParams['biz'])) {
            // 兼容不同推送签名方式比对
            $expected1 = $this->sign($appSecret, $calcParams);
            if (hash_equals($expected1, $providedSign)) {
                return true;
            }
            $calcParams['biz'] = $rawBody;
            return hash_equals($this->sign($appSecret, $calcParams), $providedSign);
        }

        return hash_equals($this->sign($appSecret, $calcParams), $providedSign);
    }
}
