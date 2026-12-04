<?php

declare(strict_types=1);

namespace app\service\system;

use app\common\exception\BusinessException;
use app\common\service\CryptoService;
use app\enum\ErrorCode;
use think\facade\Cache;
use think\facade\Db;

/**
 * 全项目统一后台动态配置中心服务
 * 特性：
 * 1. 所有业务与第三方对接配置均存库（system_configs），Redis 缓存热加载，修改即生效；
 * 2. 敏感字段（微信私钥 PEM、APIv3 密钥、小程序 Secret、OSS 密钥）采用 AES-256-GCM 密文落库；
 * 3. 后台接口统一脱敏展示，提交脱敏占位符或留空时自动跳过覆盖，避免误清密钥；
 * 4. 关键字段写入前强校验（32 字节 APIv3 密钥、OpenSSL PEM 合法性、HTTPS 回调域名）。
 */
final class SystemConfigService
{
    private const CACHE_PREFIX = 'sys_config:v2:';
    public const MASK_PLACEHOLDER = '***ENCRYPTED***';

    /**
     * 配置分组元数据（供 PC 后台动态渲染菜单与表单 Tab）
     */
    public const GROUP_META = [
        'WECHAT_PAY'     => ['label' => '微信支付配置',       'menu' => '支付管理 -> 微信支付'],
        'WECHAT_MINIAPP' => ['label' => '微信小程序配置',     'menu' => '系统设置 -> 微信与短信'],
        'SMS'            => ['label' => '短信验证码配置',     'menu' => '系统设置 -> 微信与短信'],
        'ORDER'          => ['label' => '订单交易规则',       'menu' => '系统设置 -> 交易与库存'],
        'STOCK'          => ['label' => '库存与预占规则',     'menu' => '系统设置 -> 交易与库存'],
        'CUTOFF'         => ['label' => '每日截单规则',       'menu' => '系统设置 -> 交易与库存'],
        'CART'           => ['label' => '共享购物车与配货',   'menu' => '系统设置 -> 交易与库存'],
        'JUSHUITAN'      => ['label' => '聚水潭ERP参数',      'menu' => '聚水潭ERP -> 接口配置'],
        'STORAGE'        => ['label' => '文件存储(OSS/本地)', 'menu' => '系统设置 -> 文件存储'],
        'NOTIFY'         => ['label' => '微信服务通知模板',   'menu' => '系统设置 -> 消息通知'],
    ];

    /**
     * 强制要求加密落库的敏感配置键白名单
     */
    private const ENCRYPTED_KEYS = [
        'wxpay_api_v3_key',
        'wxpay_private_key_pem',
        'wxpay_platform_cert_pem',
        'wx_miniapp_secret',
        'storage_s3_access_key',
        'storage_s3_secret_key',
    ];

    public function getString(string $key, string $default = ''): string
    {
        $cacheKey = self::CACHE_PREFIX . $key;
        $cached = Cache::store('redis')->get($cacheKey);
        if (is_string($cached)) {
            return $cached;
        }

        $row = Db::name('system_configs')->where('config_key', $key)->find();
        if (!$row) {
            return $default;
        }

        $val = (string) $row['config_value'];
        if ((int) $row['is_encrypted'] === 1 && $val !== '') {
            $val = (new CryptoService())->decrypt($val);
        }

        Cache::store('redis')->set($cacheKey, $val, 300);
        return $val;
    }

    public function getInt(string $key, int $default = 0): int
    {
        $val = $this->getString($key, (string) $default);
        return is_numeric($val) ? (int) $val : $default;
    }

    public function getBool(string $key, bool $default = false): bool
    {
        $val = strtolower(trim($this->getString($key, $default ? '1' : '0')));
        return in_array($val, ['1', 'true', 'yes', 'on'], true);
    }

    public function getJsonArray(string $key, array $default = []): array
    {
        $raw = trim($this->getString($key, ''));
        if ($raw === '') {
            return $default;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : $default;
    }

    /**
     * 按分组读取配置列表（敏感项自动脱敏，绝不向前端回传明文密钥或私钥）
     */
    public function listByGroup(?string $group = null): array
    {
        $query = Db::name('system_configs')->order('config_group', 'asc')->order('id', 'asc');
        if ($group !== null && $group !== '') {
            $query->where('config_group', strtoupper($group));
        }

        $rows = $query->select()->toArray();
        foreach ($rows as &$row) {
            $isEncrypted = (int) $row['is_encrypted'] === 1;
            $hasValue = trim((string) $row['config_value']) !== '';
            $row['has_value'] = $hasValue;
            if ($isEncrypted) {
                $row['config_value'] = $hasValue ? self::MASK_PLACEHOLDER : '';
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * 读取指定分组的键值对（脱敏版本，适合详情表单回显）
     */
    public function getGroupMapMasked(string $group): array
    {
        $rows = $this->listByGroup($group);
        $map = [];
        foreach ($rows as $row) {
            $key = (string) $row['config_key'];
            $map[$key] = [
                'value'        => $row['config_value'],
                'value_type'   => $row['value_type'],
                'is_encrypted' => (int) $row['is_encrypted'] === 1,
                'has_value'    => (bool) $row['has_value'],
                'description'  => $row['description'],
                'updated_at'   => $row['updated_at'],
            ];
        }
        return $map;
    }

    /**
     * 单项更新（不存在则自动按分组写入，支持加密与即时清缓存）
     */
    public function set(
        string $key,
        string $value,
        ?bool $encrypt = null,
        int $adminId = 0,
        string $group = 'SYSTEM',
        string $valueType = 'STRING',
        string $description = ''
    ): void {
        $key = trim($key);
        if ($key === '') {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '配置键 config_key 不能为空');
        }

        $mustEncrypt = $encrypt ?? in_array($key, self::ENCRYPTED_KEYS, true);
        if (in_array($key, self::ENCRYPTED_KEYS, true)) {
            $mustEncrypt = true;
        }

        // 敏感项提交脱敏占位符时跳过覆盖，保留原密文
        if ($mustEncrypt && $value === self::MASK_PLACEHOLDER) {
            return;
        }

        $this->validateConfigValue($key, $value);

        $stored = ($mustEncrypt && $value !== '') ? (new CryptoService())->encrypt($value) : $value;
        $now = date('Y-m-d H:i:s');

        $exists = Db::name('system_configs')->where('config_key', $key)->find();
        if ($exists) {
            // 若敏感项提交空串且库里已有值，默认保留原值（清空密钥须显式传 __CLEAR__）
            if ($mustEncrypt && $value === '' && (string) $exists['config_value'] !== '') {
                return;
            }
            if ($value === '__CLEAR__') {
                $stored = '';
            }
            Db::name('system_configs')->where('config_key', $key)->update([
                'config_value' => $stored,
                'is_encrypted' => $mustEncrypt ? 1 : (int) $exists['is_encrypted'],
                'updated_by'   => $adminId,
                'updated_at'   => $now,
            ]);
        } else {
            Db::name('system_configs')->insert([
                'config_group' => strtoupper($group),
                'config_key'   => $key,
                'config_value' => $stored,
                'value_type'   => strtoupper($valueType),
                'is_encrypted' => $mustEncrypt ? 1 : 0,
                'description'  => $description,
                'updated_by'   => $adminId,
                'created_at'   => $now,
                'updated_at'   => $now,
            ]);
        }

        $this->invalidateKey($key);
    }

    /**
     * 按分组批量保存配置（事务保护 + 自动清 Redis 缓存）
     * @param array<string, mixed> $items key => value
     */
    public function batchSave(string $group, array $items, int $adminId): array
    {
        $group = strtoupper(trim($group));
        $updatedKeys = [];

        Db::transaction(function () use ($group, $items, $adminId, &$updatedKeys) {
            foreach ($items as $key => $rawValue) {
                $key = trim((string) $key);
                if ($key === '') {
                    continue;
                }
                if (is_bool($rawValue)) {
                    $valStr = $rawValue ? '1' : '0';
                } elseif (is_array($rawValue)) {
                    $valStr = (string) json_encode($rawValue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                } else {
                    $valStr = trim((string) $rawValue);
                }

                $this->set($key, $valStr, null, $adminId, $group);
                $updatedKeys[] = $key;
            }
        });

        return $updatedKeys;
    }

    public function invalidateKey(string $key): void
    {
        Cache::store('redis')->delete(self::CACHE_PREFIX . $key);
    }

    public function clearAllCache(): int
    {
        $keys = Db::name('system_configs')->column('config_key');
        foreach ($keys as $k) {
            $this->invalidateKey((string) $k);
        }
        return count($keys);
    }

    /**
     * 核心业务与安全配置强校验（防止错误配置导致线上支付或回调中断）
     */
    private function validateConfigValue(string $key, string $value): void
    {
        if ($value === '' || $value === '__CLEAR__') {
            return;
        }

        if ($key === 'wxpay_api_v3_key' && strlen($value) !== 32) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '微信支付 APIv3 密钥必须为精确的 32 字节字符串');
        }

        if ($key === 'wxpay_private_key_pem') {
            $pkey = @openssl_pkey_get_private($value);
            if ($pkey === false) {
                throw new BusinessException(ErrorCode::BAD_REQUEST, '商户 API 私钥 PEM 格式不合法，请上传或粘贴正确的 apiclient_key.pem 内容');
            }
        }

        if ($key === 'wxpay_platform_cert_pem') {
            $pub = @openssl_pkey_get_public($value);
            if ($pub === false) {
                throw new BusinessException(ErrorCode::BAD_REQUEST, '微信支付平台证书/公钥 PEM 格式不合法，请检查证书内容');
            }
        }

        if (in_array($key, ['wxpay_pay_notify_url', 'wxpay_refund_notify_url'], true)) {
            if (!str_starts_with(strtolower($value), 'https://')) {
                throw new BusinessException(ErrorCode::BAD_REQUEST, '微信支付回调地址必须使用 HTTPS 协议');
            }
        }

        if ($key === 'default_daily_cutoff_time' && !preg_match('/^\d{2}:\d{2}:\d{2}$/', $value)) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '每日截单时间格式必须为 HH:MM:SS（例如 16:00:00）');
        }
    }
}
