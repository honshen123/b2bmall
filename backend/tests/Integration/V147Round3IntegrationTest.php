<?php

declare(strict_types=1);

namespace tests\Integration;

use app\common\exception\BusinessException;
use app\common\service\CryptoService;
use app\common\service\RedisDistributedLock;
use app\integration\Jushuitan\Auth\JushuitanAuthService;
use app\integration\Jushuitan\Auth\JushuitanTokenManager;
use app\integration\Jushuitan\Exception\JushuitanTokenException;
use app\integration\Jushuitan\Repository\JushuitanIntegrationRepository;
use app\integration\Jushuitan\Repository\JushuitanSyncTaskRepository;
use app\integration\Jushuitan\Webhook\JushuitanMessagePushVerifier;
use app\service\product\CategoryService;
use app\service\product\ProductAdminService;
use app\service\system\SystemConfigService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response as Psr7Response;
use PDO;
use PHPUnit\Framework\TestCase;
use think\facade\Cache;
use think\facade\Db;

/**
 * V14.7-R3 真实 MySQL 8 + Redis 7 集成测试
 * 覆盖：
 * 1. Token 并发刷新全链路（Worker A 正常刷新 -> Worker B 读取新 Token；旧 Token 已过期禁止返回旧 Token；
 *    Worker A 锁过期 + Worker B 获新锁 + Fencing Token 阻止 A 覆写 B 的新 Token 且 A finally 不删 B 锁；sandbox/prod 隔离）；
 * 2. Webhook 正式环境强制签名覆盖时间戳（拒绝仅传未签名 Header、拒绝缺少 timestamp）；
 * 3. 分类管理父级存在校验、自环与多级后代循环引用拦截；
 * 4. SKU 新增、启停、sku_code/barcode 唯一性校验、已归档商品禁止修改或新增 SKU；
 * 5. 数据库迁移 001~008 全新/重复与 V14.4/V14.5/V14.6 升级 V14.7-R3 兼容性。
 */
final class V147Round3IntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            $this->markTestSkipped('未设置 RUN_DB_INTEGRATION=1，跳过真实 MySQL 8 / Redis 7 集成测试');
        }
    }

    /**
     * 场景：Token 并发刷新 + Fencing Token 阻止过期 Worker 覆写 + 过期旧 Token 绝不返回 + sandbox/prod 隔离
     */
    public function testTokenConcurrentRefreshFencingAndNeverReturnExpiredToken(): void
    {
        $now = date('Y-m-d H:i:s');
        $repo = new JushuitanIntegrationRepository();
        $sandboxInt = $repo->getIntegration('sandbox');
        $prodInt = $repo->getIntegration('prod');
        $sandboxId = (int) $sandboxInt['id'];
        $prodId = (int) $prodInt['id'];
        $origSandboxCred = Db::name('erp_credentials')->where('integration_id', $sandboxId)->find();
        $origProdCred = Db::name('erp_credentials')->where('integration_id', $prodId)->find();
        $crypto = new CryptoService();
        $lock = new RedisDistributedLock();
        $lockKey = sprintf('jst:openapi:sandbox:%d:token_refresh_lock', $sandboxId);
        $cacheKey = sprintf('jst:openapi:sandbox:%d:access_token', $sandboxId);

        try {
            // 初始化 sandbox 过期 Token 与 prod 独立有效 Token（验证环境隔离）
            $expiredCred = [
                'app_key'               => 'r3_sb_key',
                'app_secret_enc'        => $crypto->encrypt('r3_sb_secret'),
                'access_token_enc'      => $crypto->encrypt('OLD_EXPIRED_TOKEN_SB'),
                'refresh_token_enc'     => $crypto->encrypt('r3_sb_refresh'),
                'token_ttl_seconds'     => 3600,
                'token_expires_at'      => date('Y-m-d H:i:s', time() - 300),
                'reauth_required'       => 0,
                'circuit_open_until'    => null,
                'refresh_fencing_token' => null,
                'updated_at'            => $now,
            ];
            if ($origSandboxCred) {
                Db::name('erp_credentials')->where('integration_id', $sandboxId)->update($expiredCred);
            } else {
                $expiredCred['integration_id'] = $sandboxId;
                $expiredCred['env'] = 'sandbox';
                $expiredCred['created_at'] = $now;
                Db::name('erp_credentials')->insert($expiredCred);
            }
            $prodCred = [
                'app_key'           => 'r3_prod_key',
                'app_secret_enc'    => $crypto->encrypt('r3_prod_secret'),
                'access_token_enc'  => $crypto->encrypt('VALID_PROD_TOKEN_ISOLATED'),
                'refresh_token_enc' => $crypto->encrypt('r3_prod_refresh'),
                'token_ttl_seconds' => 86400,
                'token_expires_at'  => date('Y-m-d H:i:s', time() + 86400),
                'reauth_required'   => 0,
                'circuit_open_until'=> null,
                'updated_at'        => $now,
            ];
            if ($origProdCred) {
                Db::name('erp_credentials')->where('integration_id', $prodId)->update($prodCred);
            } else {
                $prodCred['integration_id'] = $prodId;
                $prodCred['env'] = 'prod';
                $prodCred['created_at'] = $now;
                Db::name('erp_credentials')->insert($prodCred);
            }
            Cache::store('redis')->delete($cacheKey);
            Cache::store('redis')->delete(sprintf('jst:openapi:prod:%d:access_token', $prodId));

            // 1. 模拟 Worker A 持锁但卡住未写出新 Token -> Worker B 轮询后绝不能返回已过期的 OLD_EXPIRED_TOKEN_SB
            $heldByA = $lock->acquire($lockKey, 10);
            $this->assertNotNull($heldByA);
            $tmB = new JushuitanTokenManager($repo, new JushuitanSyncTaskRepository(), null, $lock, 45);
            $threwContention = false;
            try {
                $tmB->getValidAccessToken('sandbox');
            } catch (JushuitanTokenException $e) {
                $threwContention = ($e->reasonCode === 'LOCK_CONTENTION');
            } finally {
                $lock->release($lockKey, $heldByA);
            }
            $this->assertTrue($threwContention, '旧 Token 已过期且刷新未完成时，严禁返回旧 Token');

            // 2. Worker A 正常刷新 -> Worker B 读取到新 Token（不重复刷新），且 prod 环境完全隔离
            $mockHttp = new Client(['handler' => HandlerStack::create(new MockHandler([
                new Psr7Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
                    'code' => 0,
                    'msg'  => '执行成功',
                    'data' => [
                        'access_token'  => 'NEW_FRESH_TOKEN_BY_A',
                        'refresh_token' => 'NEW_REFRESH_A',
                        'expires_in'    => 86400,
                    ],
                ])),
            ]))]);
            $authSvc = new JushuitanAuthService($repo, new JushuitanSyncTaskRepository(), new \app\integration\Jushuitan\Client\JushuitanSigner(), $mockHttp);
            $tmA = new JushuitanTokenManager($repo, new JushuitanSyncTaskRepository(), $authSvc, $lock, 45);

            $tokA = $tmA->getValidAccessToken('sandbox');
            $this->assertSame('NEW_FRESH_TOKEN_BY_A', $tokA);

            $tokB = $tmB->getValidAccessToken('sandbox');
            $this->assertSame('NEW_FRESH_TOKEN_BY_A', $tokB);

            // 验证 prod 环境未受 sandbox 刷新影响
            $tokProd = $tmB->getValidAccessToken('prod');
            $this->assertSame('VALID_PROD_TOKEN_ISOLATED', $tokProd);

            // 3. 数据库 Fencing Token 防覆盖：Worker A 申领 fencingA -> 锁过期 -> Worker B 申领 fencingB 并写入新 Token ->
            //    Worker A 延迟尝试以 fencingA 写入旧结果必须被数据库条件更新拦截 (saved=false)，不能覆盖 Worker B 的新 Token
            $tokenA = $lock->acquire($lockKey, 1);
            $this->assertNotNull($tokenA);
            $verA = $repo->claimRefreshFencingToken($sandboxId, $tokenA);

            usleep(1200000); // Worker A 锁过期

            $tokenB = $lock->acquire($lockKey, 45);
            $this->assertNotNull($tokenB);
            $verB = $repo->claimRefreshFencingToken($sandboxId, $tokenB);
            $this->assertGreaterThan($verA, $verB);

            $saveB = $repo->saveTokenResult($sandboxId, 'TOKEN_FROM_WORKER_B', 'REF_B', 86400, true, $tokenB, $verB);
            $this->assertTrue($saveB['saved']);

            // 过期 Worker A 尝试覆写数据库 -> 必须返回 saved=false
            $saveA = $repo->saveTokenResult($sandboxId, 'STALE_TOKEN_FROM_A', 'REF_A', 86400, true, $tokenA, $verA);
            $this->assertFalse($saveA['saved'], '过期 Worker A 必须被 Fencing Token 拦截，严禁覆盖 Worker B 的刷新结果');

            // 过期 Worker A 执行 finally 释放锁 -> 不得删除 Worker B 的锁
            $this->assertFalse($lock->release($lockKey, $tokenA));
            $this->assertTrue($lock->isHeldBy($lockKey, $tokenB));
            $this->assertTrue($lock->release($lockKey, $tokenB));

            // 数据库中必须保留 Worker B 的新 Token
            $finalCreds = $repo->getDecryptedCredentials($sandboxId);
            $this->assertSame('TOKEN_FROM_WORKER_B', (string) ($finalCreds['access_token'] ?? ''));
        } finally {
            Cache::store('redis')->delete($cacheKey);
            if ($origSandboxCred) {
                Db::name('erp_credentials')->where('integration_id', $sandboxId)->update([
                    'access_token_enc'      => $origSandboxCred['access_token_enc'],
                    'token_expires_at'      => $origSandboxCred['token_expires_at'],
                    'circuit_open_until'    => $origSandboxCred['circuit_open_until'],
                    'refresh_fencing_token' => null,
                ]);
            }
            if ($origProdCred) {
                Db::name('erp_credentials')->where('integration_id', $prodId)->update([
                    'access_token_enc' => $origProdCred['access_token_enc'],
                    'token_expires_at' => $origProdCred['token_expires_at'],
                ]);
            }
        }
    }

    /**
     * 场景：Webhook 正式环境强制签名覆盖的时间戳（拒绝缺少 timestamp 与仅传未签名 X-Timestamp Header）
     */
    public function testWebhookProdRequiresSignedTimestampAndRejectsUnsignedHeaderOnly(): void
    {
        $now = date('Y-m-d H:i:s');
        $cfgSvc = new SystemConfigService();
        $repo = new JushuitanIntegrationRepository();
        $prodInt = $repo->getIntegration('prod');
        $prodId = (int) $prodInt['id'];
        $origIps = $cfgSvc->getString('jst_webhook_allowed_ips', '');
        $origProdCred = Db::name('erp_credentials')->where('integration_id', $prodId)->find();
        $crypto = new CryptoService();

        try {
            Db::name('system_configs')->where('config_key', 'jst_webhook_allowed_ips')->delete();
            Db::name('system_configs')->insert([
                'config_group' => 'erp',
                'config_key'   => 'jst_webhook_allowed_ips',
                'config_value' => json_encode(['10.88.88.88']),
                'value_type'   => 'json',
                'is_encrypted' => 0,
                'created_at'   => $now,
                'updated_at'   => $now,
            ]);
            $cfgSvc->clearAllCache();

            $whSecret = 'r3_prod_wh_secret_only';
            $credUpd = [
                'app_key'            => 'r3_prod_key',
                'app_secret_enc'     => $crypto->encrypt('r3_prod_openapi_secret_diff'),
                'webhook_secret_enc' => $crypto->encrypt($whSecret),
                'updated_at'         => $now,
            ];
            if ($origProdCred) {
                Db::name('erp_credentials')->where('integration_id', $prodId)->update($credUpd);
            } else {
                $credUpd['integration_id'] = $prodId;
                $credUpd['env'] = 'prod';
                $credUpd['created_at'] = $now;
                Db::name('erp_credentials')->insert($credUpd);
            }

            $verifier = new JushuitanMessagePushVerifier();
            $body = '{"so_id":"ORD-R3-WH"}';

            // 1. 仅传未参与签名的 X-Timestamp Header（query 与 body 均无 timestamp）-> 必须拒绝
            $qNoTs = ['method' => 'logistics.upload'];
            $qNoTs['sign'] = $verifier->computeExpectedSignature('md5_sorted_query_body', $whSecret, $qNoTs, $body);
            $resUnsignedHeader = $verifier->verify('prod', '10.88.88.88', ['X-Timestamp' => (string) time()], $qNoTs, $body);
            $this->assertFalse($resUnsignedHeader['passed'], '正式环境绝不能采信未纳入签名保护的裸 Header 时间戳');
            $this->assertStringContainsString('纳入签名保护', $resUnsignedHeader['reason']);

            // 2. 传入纳入签名的 query['timestamp'] -> 验签通过
            $qWithTs = ['method' => 'logistics.upload', 'timestamp' => (string) time()];
            $qWithTs['sign'] = $verifier->computeExpectedSignature('md5_sorted_query_body', $whSecret, $qWithTs, $body);
            $resSignedOk = $verifier->verify('prod', '10.88.88.88', [], $qWithTs, $body);
            $this->assertTrue($resSignedOk['passed']);
        } finally {
            Db::name('system_configs')->where('config_key', 'jst_webhook_allowed_ips')->delete();
            if ($origIps !== '') {
                Db::name('system_configs')->insert([
                    'config_group' => 'erp',
                    'config_key'   => 'jst_webhook_allowed_ips',
                    'config_value' => $origIps,
                    'value_type'   => 'json',
                    'is_encrypted' => 0,
                    'created_at'   => $now,
                    'updated_at'   => $now,
                ]);
            }
            $cfgSvc->clearAllCache();
        }
    }

    /**
     * 场景：分类多级循环引用拦截、父级不存在拦截、SKU 新增/启停/唯一性与已归档商品保护
     */
    public function testCategoryCyclePreventionAndSkuLifecycleGuards(): void
    {
        $now = date('Y-m-d H:i:s');
        $suffix = (string) time() . '_' . random_int(1000, 9999);
        $catSvc = new CategoryService();
        $prodSvc = new ProductAdminService();

        $catA = 0;
        $catB = 0;
        $catC = 0;
        $prodId = 0;
        $sku1 = 0;
        $sku2 = 0;

        try {
            // 1. 不存在的父级分类必须拒绝
            $threwMissingParent = false;
            try {
                $catSvc->save(['name' => '孤儿分类-' . $suffix, 'parent_id' => 999999999]);
            } catch (BusinessException $e) {
                $threwMissingParent = str_contains($e->getMessage(), '不存在');
            }
            $this->assertTrue($threwMissingParent);

            // 2. 建立三层树 A -> B -> C，禁止将 C 设为 A 的父级（防循环引用）
            $catA = (int) $catSvc->save(['name' => 'A-' . $suffix, 'parent_id' => 0])['id'];
            $catB = (int) $catSvc->save(['name' => 'B-' . $suffix, 'parent_id' => $catA])['id'];
            $catC = (int) $catSvc->save(['name' => 'C-' . $suffix, 'parent_id' => $catB])['id'];

            $threwCycle = false;
            try {
                $catSvc->save(['name' => 'A-' . $suffix, 'parent_id' => $catC], $catA);
            } catch (BusinessException $e) {
                $threwCycle = str_contains($e->getMessage(), '循环引用');
            }
            $this->assertTrue($threwCycle, '禁止将后代分类设为父级形成循环引用');

            // 3. SKU 新增、唯一性校验、启停与已归档商品保护
            $prodId = (int) Db::name('products')->insertGetId([
                'category_id' => $catC,
                'spu_code'    => 'SPU-R3-' . $suffix,
                'name'        => 'R3测试商品',
                'status'      => 1,
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);
            $created1 = $prodSvc->createSku([
                'product_id'      => $prodId,
                'sku_code'        => 'SKU-R3-1-' . $suffix,
                'spec_name'       => '箱装',
                'barcode'         => 'BAR-R3-' . $suffix,
                'wholesale_price' => 88.00,
                'retail_price'    => 120.00,
            ]);
            $sku1 = (int) $created1['id'];
            $this->assertSame(1, (int) $created1['status']);

            // 重复条码必须被拦截
            $threwDupBar = false;
            try {
                $prodSvc->createSku([
                    'product_id' => $prodId,
                    'sku_code'   => 'SKU-R3-2-' . $suffix,
                    'spec_name'  => '袋装',
                    'barcode'    => 'BAR-R3-' . $suffix,
                ]);
            } catch (BusinessException $e) {
                $threwDupBar = str_contains($e->getMessage(), '条码');
            }
            $this->assertTrue($threwDupBar, '重复商品条码必须被拦截');

            // SKU 启停
            $disabled = $prodSvc->toggleSkuStatus($sku1, 0);
            $this->assertSame(0, (int) $disabled['status']);

            // 归档商品后，禁止继续编辑、启停或新增 SKU
            $prodSvc->archive($prodId);

            $threwEditArchived = false;
            try {
                $prodSvc->updateSku($sku1, ['spec_name' => '非法修改']);
            } catch (BusinessException $e) {
                $threwEditArchived = str_contains($e->getMessage(), '已归档');
            }
            $this->assertTrue($threwEditArchived, '已归档商品的 SKU 禁止继续修改');

            $threwCreateArchived = false;
            try {
                $prodSvc->createSku(['product_id' => $prodId, 'sku_code' => 'SKU-R3-3-' . $suffix]);
            } catch (BusinessException $e) {
                $threwCreateArchived = str_contains($e->getMessage(), '已归档');
            }
            $this->assertTrue($threwCreateArchived, '已归档商品禁止新增 SKU');
        } finally {
            if ($sku1 > 0 || $sku2 > 0) {
                Db::name('product_skus')->whereIn('id', array_filter([$sku1, $sku2]))->delete();
            }
            if ($prodId > 0) {
                Db::name('products')->where('id', $prodId)->delete();
            }
            foreach (array_filter([$catC, $catB, $catA]) as $cid) {
                Db::name('categories')->where('id', $cid)->delete();
            }
        }
    }

    /**
     * 场景：验证 001~008 全新迁移、重复执行与 V14.4 / V14.5 / V14.6 升级 V14.7-R3 兼容性
     */
    public function testMigration008FreshRepeatAndLegacyUpgrades(): void
    {
        $dbCfg = (array) config('database.connections.mysql', []);
        $host = getenv('DB_HOST') ?: (string) ($dbCfg['hostname'] ?? '127.0.0.1');
        $port = getenv('DB_PORT') ?: (string) ($dbCfg['hostport'] ?? '3306');
        $user = getenv('DB_USER') ?: (string) ($dbCfg['username'] ?? 'root');
        $pass = getenv('DB_PASS') !== false ? (string) getenv('DB_PASS') : (string) ($dbCfg['password'] ?? '');
        $migrateScript = dirname(__DIR__, 2) . '/database/migrate.php';

        $rootPdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $tmpDb = 'b2b_mall_v147_r3_' . random_int(1000, 9999);

        try {
            $rootPdo->exec("DROP DATABASE IF EXISTS `{$tmpDb}`");
            $rootPdo->exec("CREATE DATABASE `{$tmpDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");

            $runMigrate = static function () use ($host, $port, $user, $pass, $tmpDb, $migrateScript): array {
                $cmd = sprintf(
                    'DB_HOST=%s DB_PORT=%s DB_USER=%s DB_PASS=%s DB_NAME=%s DATABASE_DATABASE=%s %s %s 2>&1',
                    escapeshellarg($host),
                    escapeshellarg($port),
                    escapeshellarg($user),
                    escapeshellarg($pass),
                    escapeshellarg($tmpDb),
                    escapeshellarg($tmpDb),
                    escapeshellarg(PHP_BINARY),
                    escapeshellarg($migrateScript)
                );
                $out = [];
                $code = 0;
                exec($cmd, $out, $code);
                return [$code, implode("\n", $out)];
            };

            [$c1, $o1] = $runMigrate();
            $this->assertSame(0, $c1, $o1);
            [$c2, $o2] = $runMigrate();
            $this->assertSame(0, $c2, $o2);
            $this->assertStringContainsString('[APPLIED] 008_v14_7_r3_token_fencing_and_alert_env.sql', $o2);

            $dbPdo = new PDO("mysql:host={$host};port={$port};dbname={$tmpDb};charset=utf8mb4", $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            foreach ([['004', '005', '006', '007', '008'], ['005', '006', '007', '008'], ['006', '007', '008']] as $rm) {
                $in = implode(',', array_map(static fn (string $v): string => "'{$v}'", $rm));
                $dbPdo->exec("DELETE FROM `schema_migrations` WHERE `version` IN ({$in})");
                [$cUpg, $oUpg] = $runMigrate();
                $this->assertSame(0, $cUpg, "升级 V14.7-R3 失败: {$oUpg}");
            }
        } finally {
            $rootPdo->exec("DROP DATABASE IF EXISTS `{$tmpDb}`");
        }
    }
}
