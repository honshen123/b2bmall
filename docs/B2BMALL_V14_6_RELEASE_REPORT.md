# B2B 供应链商城 V14.6 深度修复与生产级验收报告

## 1. 版本与交付概览
- **目标版本**：`V14.6`
- **拉取基线 Commit SHA**：`4e7fb81fee073fd8041ee2a01d4efd5dce87a63e`（`Update project for release candidate v14.5`）
- **最新 Commit SHA / Commit URL / Actions URL**：待本地执行 `sync_to_github_v14_6.ps1` 推送后生成（当前沙盒策略禁止向 GitHub 远端执行 `git push`）
- **修改文件数量**：11；**新增文件数量**：5（含本报告 `docs/B2BMALL_V14_6_RELEASE_REPORT.md`）；**删除文件数量**：0
- **`backend/composer.lock` 是否已提交**：待本地生成并提交（沙盒未安装 `php`/`composer`，`sync_to_github_v14_6.ps1` 会在本地自动执行 `composer update` + `composer validate --strict` + `composer audit --locked` 后提交推送）

## 2. 本轮已修复的核心问题清单

| 级别 | 问题与根因 | 涉及文件 | 真实修复内容 |
| --- | --- | --- | --- |
| **P0** | MySQL 8 迁移报错：`003` 使用 MariaDB 语法 `ADD COLUMN IF NOT EXISTS`；`004` 缺少重复执行保护；`migrate.php` 多语句 `PREPARE/EXECUTE` 未消费结果集易报 `2014 unbuffered query` | `backend/database/sql/003_rbac_permissions_and_audit.sql`、`004_v14_5_outbound_inventory_integrity.sql`、`005_v14_6_multi_package_and_idempotency.sql`、`backend/database/migrate.php` | 全部改用 MySQL 8 原生 `information_schema.COLUMNS` / `information_schema.STATISTICS` 条件动态 SQL；`migrate.php` 升级为安全 SQL 切分器并逐条消费全部结果集，支持全新库、重复迁移、V14.4/V14.5 升级与中途失败恢复 |
| **P0** | 集成测试字段与真实建表 Schema 不一致（`warehouse_code`/`warehouse_name`/`store_name`/`warehouse_id`/`pay_amount`） | `backend/tests/Integration/V144DatabaseIntegrationTest.php`、`V145DatabaseIntegrationTest.php`、`V146DatabaseAndRedisIntegrationTest.php` | 严格以 `001_init_schema.sql` 为准全部对齐为 `code`/`name`/`primary_warehouse_id`/`payable_amount`，并新增 `testDatabaseSchemaColumnsAndUniqueIndexesConsistency` 自动校验全库字段与唯一索引 |
| **P0** | 聚水潭出库缺少商品明细时默认 `is_all_shipped=true` 并错误推进 `SHIPPED` | `JushuitanOutboundMapper.php`、`JushuitanOutboundService.php`、`005_v14_6_multi_package_and_idempotency.sql` | 缺明细时 `has_items=false`、`is_all_shipped=false`；普通商品订单缺明细先尝试官方查询补齐，无法补齐则落 `PENDING_VERIFY` 批次并更新 `orders.outbound_verify_status='PENDING_VERIFY'` 且告警，严禁推进 `SHIPPED`；整单发货严格依据全订单 `order_items.shipped_qty` 累计判定 |
| **P0** | 多包裹出库仅首包裹执行 `bindPackageItemsStrict()`，其他包裹漏绑明细且重复回调仅 `continue` 忽略冲突 | `JushuitanOutboundMapper.php`、`JushuitanOutboundService.php`、`005_v14_6_multi_package_and_idempotency.sql` | 新增 `order_packages.erp_package_id`、`uk_batch_erp_pkg` 与 `order_package_items.erp_out_item_id`；解析每个包裹独立 `items[]` 并逐包落库；重复回调核对已有包裹明细数量一致才幂等返回，数量冲突抛错并告警 |
| **P1** | 聚水潭推单超时查单 `verifyOrderExistsInErp()` 返回 `null` 未区分明确不存在与查询异常，存在重复推单风险 | `backend/app/integration/Jushuitan/Service/JushuitanOrderService.php` | 改为三态返回：`FOUND`（回写成功不重推）、`NOT_FOUND_CONFIRMED`（接口成功且返回合法列表不含该单，记录证据后按原稳定 `so_id` 重推）、`UNKNOWN`（超时/异常/无权限/结构异常，严禁自动重推，转 `MANUAL_VERIFY` 并告警） |
| **P1** | Redis 分布式锁使用固定值 `'1'` 且直接 `delete($lockKey)`，存在过期后误删其他 Worker 锁的风险 | `backend/app/common/service/RedisDistributedLock.php`、`JushuitanOrderService.php` | 新增生产级 `RedisDistributedLock`：32 字节随机 Token + `NX EX` + Lua 原子比对释放/续租 + Redis 故障 fail-closed 快速失败 |
| **P1** | 库存快照首次插入未写入 `erp_last_ts`/`erp_last_modified`，且缺少版本字段的快照可能覆盖新快照 | `JushuitanInventoryService.php`、`StockService.php` | 首次插入与更新均完整写入 `erp_last_ts` 与合法 `erp_last_modified`；已有版本记录拒绝被缺版本或格式异常快照覆盖（`MISSING_VERSION_SKIPPED`），旧版本拒绝，同版本幂等跳过（`DUPLICATE_VERSION_SKIPPED`） |
| **P1** | CI 未执行 MySQL 8 重复迁移与部分恢复回归 | `.github/workflows/ci.yml` | 在真实 `mysql:8.0` + `redis:7-alpine` 容器中连续执行：全新迁移 → 重复迁移 → 删除 `003/004/005` 记录模拟部分恢复再迁移 → `tests/Unit` → `RUN_DB_INTEGRATION=1 tests/Integration` |

## 3. 新增数据库迁移与自动化测试清单
- **新增数据库迁移**：`backend/database/sql/005_v14_6_multi_package_and_idempotency.sql`（同步改造 `003` 与 `004` 为 MySQL 8 `information_schema` 幂等写法）。
- **新增自动化测试**：
  - `backend/tests/Unit/V146ReleaseFixTest.php`（MySQL 8 迁移语法、缺明细防误发、多包裹解析、`RedisDistributedLock` 随机 Token/Lua 防误删与续租、三态查单常量）
  - `backend/tests/Integration/V146DatabaseAndRedisIntegrationTest.php`（真实 MySQL 8 Schema/唯一索引一致性、缺明细 `PENDING_VERIFY`、SKU A=10 / SKU B=5 拆双包裹精准绑定与冲突拦截、库存快照首次插入/重复/缺版本保护、真实 Redis 分布式锁并发与过期安全释放）

## 4. 真实验证状态汇总

| 检查项 | 执行环境 | 真实状态 | 说明 |
| --- | --- | --- | --- |
| PHP 全量 PSR-4 / `app\*` 导入 / SQL 语法扫描 | 沙盒 VM (Python) | **通过** | 205 个 PHP 文件，0 处 PSR-4 冲突，0 处未解析导入，0 处 `ADD COLUMN IF NOT EXISTS` |
| PC 管理端 (`admin-pc`) 构建 | 沙盒 VM (`Node v18.20.4`) | **通过** | `npm ci` + `check:env` + `vue-tsc --noEmit` + `vite build` 退出码 0 |
| H5 配货端 (`h5-hq-picking`) 构建 | 沙盒 VM (`Node v18.20.4`) | **通过** | `npm ci` + `check:env` + `vue-tsc --noEmit` + `uni build` 退出码 0 |
| 小程序端 (`miniapp-store`) 构建 | 沙盒 VM (`Node v18.20.4`) | **通过** | `npm ci` + `check:env` + `vue-tsc --noEmit` + `uni build -p mp-weixin` 退出码 0 |
| PHP 8.3 Lint / Composer Lock & Audit | 沙盒无 PHP/Composer | **待本地/CI 执行** | 执行 `sync_to_github_v14_6.ps1` 自动生成 `composer.lock` 并触发 CI |
| MySQL 8 迁移（全新/重复/恢复）& Unit / Integration 测试 | 沙盒无 PHP/MySQL/Redis | **待 CI 执行** | 推送 `main` 后由 GitHub Actions `backend-php83` 真实容器执行并输出测试总数/通过/失败/跳过 |
| 微信支付真实商户联调 | 无真实商户凭据 | **待真实环境联调** | 需配置真实 `mchid`/APIv3 密钥/证书及 HTTPS 回调域名实测下单、代付、回调与原路退款 |
| 聚水潭沙箱/生产 OpenAPI 联调 | 无真实商家授权 | **待真实环境联调** | 需配置真实 `app_key`/`app_secret`/`access_token`/`shop_id` 核实字段与回调报文 |

## 5. 上线评估结论
- **是否允许进入预发布环境测试**：**有条件允许**（需先在本地运行 `sync_to_github_v14_6.ps1` 生成 `backend/composer.lock` 推送 `main` 并确认 GitHub Actions `frontend-builds` 与 `backend-php83` 全绿）。
- **是否允许正式上线**：**暂不允许正式上线**（需完成 GitHub Actions 真实 MySQL 8/Redis 全量集成测试通过、微信支付真实商户联调以及聚水潭 OpenAPI 沙箱/生产字段实测闭环）。
