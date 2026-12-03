# B2B 供应链商城 V14.5 全面整改与版本交付报告

## 1. 版本信息
- **版本号**：`V14.5`（基于 GitHub `main` 最新基线整改）
- **修改前 Commit**：`342bf56df3e1035da52ad11d0755e4da36fd0fed`（`Release v14.4 delivery candidate`）
- **修改后 Commit**：待本地推送生成（当前沙盒策略禁止向 GitHub 远端执行 `git push`，已打包纯净源码与一键脚本 `sync_to_github.ps1`）
- **修改时间**：2026-12-03
- **修改文件数量**：9
- **新增文件数量**：5（含本报告 `docs/B2BMALL_V14_5_RELEASE_REPORT.md`）
- **删除文件数量**：0

## 2. 问题整改清单

| 序号 | 问题 | 文件路径 | 根本原因 | 修改内容 | 验证结果 |
| --- | --- | --- | --- | --- | --- |
| 1 | 出库状态机终态保护遗漏 `CANCELLED`/`REFUNDED` | `backend/app/integration/Jushuitan/Mapper/JushuitanOutboundMapper.php` | `resolveNextOrderStatus()` 终态列表缺少 `CANCELLED`/`REFUNDED`，且未提供显式来源状态校验 | 补齐 `TERMINAL_BLOCKED_STATUSES`、`DELIVERED_OR_COMPLETED_STATUSES` 与 `ALLOWED_OUTBOUND_SOURCE_STATUSES`，严禁终态推进或已收货/已完成回退 | 静态扫描与 `V145OutboundAndStateMachineTest` 覆盖，待 PHP 8.3 CI 执行 |
| 2 | 出库服务事务外脏读订单引发并发竞态与死锁风险 | `backend/app/integration/Jushuitan/Service/JushuitanOutboundService.php` | 原代码在 `Db::transaction()` 外查询 `orders` 并在事务内复用旧状态，且无行锁与死锁重试 | 将所有订单读取与状态机判定移入事务内 `orders.lock(true)`；固定加锁顺序 `orders -> order_items(id ASC) -> batches -> packages`；增加 MySQL 1213/1205 有限次数重试与 `order_status_logs` 审计 | 静态扫描通过，已编写真实 MySQL 集成测试 `V145DatabaseIntegrationTest`，待 CI 执行 |
| 3 | ERP 出库明细误将 `oi_id` 强转本地主键、`sku_id=0` 兜底与 `max(1, qty)` 掩盖非法数量 | `JushuitanOutboundMapper.php`、`JushuitanOutboundService.php`、`OrderService.php`、`JushuitanOrderMapper.php`、`004_v14_5_outbound_inventory_integrity.sql` | 映射层混用 `outer_oi_id`/`oi_id` 且强行 `max(1, qty)`；服务层直接 `(int)outer_oi_id` 当作 `order_items.id` 且未校验归属与累计超发 | 下单时生成稳定 `order_items.outer_oi_id` 并建唯一索引；映射层分离 `outer_oi_id` 与 `erp_oi_id` 并保留原始整型 `qty`；服务层严格匹配本地明细、拒绝 `sku_id=0`/`qty<=0`/超额发货并完整回滚 | 静态扫描通过，待 MySQL 8 CI 执行集成断言 |
| 4 | 多包裹/多批次仅按 `order_id + tracking_no` 查重且残留时间戳兜底批次号 | `JushuitanOutboundService.php`、`004_v14_5_outbound_inventory_integrity.sql` | 不同出库批次复用单号会相互覆盖；数据库缺少 `(order_id, erp_io_id)`、`(shipment_batch_id, tracking_no)`、`(package_id, order_item_id)` 唯一索引 | 移除时间戳批次兜底；新增三张履约表唯一索引；包裹查重限定在 `(shipment_batch_id, tracking_no)` 并捕获 MySQL 1062 并发唯一键冲突实现真实并发幂等 | 静态扫描通过，待 MySQL 8 CI 执行 |
| 5 | 履约类型未区分自提/无需物流与普通物流缺单号 | `JushuitanOutboundMapper.php`、`JushuitanOutboundService.php`、`004_v14_5_outbound_inventory_integrity.sql` | 所有无物流单号出库均被统一拦截，导致自提订单误报异常 | `orders` 与 `order_shipment_batches` 新增 `fulfillment_type` (`LOGISTICS`/`SELF_PICKUP`/`NO_LOGISTICS`)；自提/无需物流免单号推进，普通物流缺单号仅落 `PENDING_TRACKING` 批次不推进 `SHIPPED` | 静态扫描与单测/集成测试覆盖，待 CI 执行 |
| 6 | `P1ReleaseContractTest` 失败：`backend/.env.example` 缺失 | `backend/.env.example`、`.gitignore` | `.gitignore` 中 `.env.*` 未豁免 `.env.example`，导致配置模板在 V14.4 提交时被忽略 | 在 `.gitignore` 增加 `!.env.example` 与 `!**/.env.example`，补齐无真实密钥的 `backend/.env.example`（含微信支付/退款回调路由与 ≥32 字节 JWT 占位模板） | 契约路由校验已实测通过 |
| 7 | `StockService::updateSafetyStock` 引用不存在的 `warehouse_stocks` 表且命名空间错误 | `backend/app/service/stock/StockService.php`、`004_v14_5_outbound_inventory_integrity.sql` | 表结构统一使用 `sku_stocks`，不存在 `warehouse_stocks`；同时异常类误写为 `\app\common\BusinessException` | 统一操作 `sku_stocks.safety_stock` 并修正为 `\app\common\exception\BusinessException`，消除全库双表歧义 | 202 个 PHP 文件导入扫描 0 错误 |
| 8 | 库存快照缺少单调版本保护，旧快照可能覆盖新快照 | `StockService.php`、`JushuitanInventoryService.php`、`004_v14_5_outbound_inventory_integrity.sql` | 未持久化 `erp_last_ts` / `erp_last_modified` 导致乱序同步覆盖 | `sku_stocks` 增加 `erp_last_ts` 与 `erp_last_modified`，写入前校验单调递增，旧快照直接返回 `STALE_SNAPSHOT_SKIPPED`；缺失仓库映射强制告警抛错 | 静态扫描与集成测试覆盖，待 CI 执行 |
| 9 | `orders.status` 与 `orders.order_status` 双列更新不同步 | `OrderService.php`、`PaymentService.php`、`JushuitanOutboundService.php` | 部分状态变更仅更新 `status` 未同步 `order_status` | 下单、取消、支付入账、出库发货全链路同步写入 `status` 与 `order_status`，终态保护同时检查两列 | 静态扫描通过，待 CI 执行 |
| 10 | GitHub Actions 未接入 MySQL 8 + Redis 真实集成测试 | `.github/workflows/ci.yml` | 原 CI 仅运行 `tests/Unit`，未执行真实数据库迁移与集成测试 | 配置 `mysql:8.0` 与 `redis:7-alpine` 服务容器，执行 `migrate.php`、`composer validate --strict`、`composer audit --locked`、`tests/Unit` 与 `RUN_DB_INTEGRATION=1 tests/Integration` | 已写入工作流配置，待推送 GitHub 触发运行 |

## 3. 核心业务验收
- **订单状态机**：已在 Mapper 与 Service 双层实现终态拦截（`CANCELLED`/`REFUNDED`/`CLOSED`）与已收货/已完成防回退（`PARTIAL_RECEIVED`/`RECEIVED`/`COMPLETED`），非法状态转换拒绝并落库 `erp_alert_records`。
- **聚水潭出库**：事务内 `orders.lock(true)` 消除竞态，固定多表锁顺序并支持 1213/1205 有限重试；区分 `LOGISTICS` / `SELF_PICKUP` / `NO_LOGISTICS`。
- **多包裹幂等**：新增 `uk_order_erp_io`、`uk_batch_tracking`、`uk_pkg_order_item` 唯一约束，配合 1062 冲突捕获，确保重复回调不重复建包裹、不重复累加 `shipped_qty`。
- **ERP 明细映射**：明确聚水潭 `outer_oi_id`（商城外部明细关联 ID）与 `oi_id`（ERP 内部行号）边界；下单即生成稳定 `order_items.outer_oi_id`，禁止将 ERP 内部 ID 强转本地主键、禁止 `sku_id=0` 兜底、禁止 `qty<=0` 或超发。
- **库存同步**：确认 `app\integration\Jushuitan\Service\JushuitanInventoryService` 为正式生产 OpenAPI 入口（`Legacy` 仅作兼容适配，共用同一 `JushuitanInventoryMapper` 口径）；全系统统一落库 `sku_stocks`（彻底移除不存在的 `warehouse_stocks` 引用），并增加 `erp_last_ts`/`erp_last_modified` 单调版本防旧覆盖。
- **微信支付 / 找人代付 / 退款**：API v3 签名、回调验签、AES-256-GCM 解密、金额/商户号/AppID 强校验与终态延迟支付 `MANUAL_CHECK` 告警均已完成代码实现；真实商户扣款与原路退款**待真实商户环境联调**。
- **多门店权限**：服务端上下文严格校验 `store_id` 归属，`V145DatabaseIntegrationTest::testCrossStoreOrderIsolationBlocksUnauthorizedStore` 覆盖跨门店查看/取消越权拦截。
- **三端业务操作**：PC 管理端、H5 总部配货端、门店微信小程序已完成环境变量守卫、TypeScript 严格校验与生产构建验证。

## 4. 自动化测试报告

| 检查项 | 执行环境 | 真实结果 | 说明 |
| --- | --- | --- | --- |
| PHP 全量 PSR-4 与 `app\*` 导入扫描 | 沙盒 VM (Python) | **通过** | 扫描 202 个 PHP 文件，0 处 PSR-4 碰撞，0 处未解析 `app\*` 导入，0 处界定符错误 |
| PC 管理端 (`admin-pc`) 构建 | 沙盒 VM (`Node v18.20.4`) | **通过** | `npm ci` + `check:env` + `vue-tsc --noEmit` + `vite build` 全部退出码 0 |
| H5 配货端 (`h5-hq-picking`) 构建 | 沙盒 VM (`Node v18.20.4`) | **通过** | `npm ci` + `check:env` + `vue-tsc --noEmit` + `uni build` 全部退出码 0 |
| 小程序端 (`miniapp-store`) 构建 | 沙盒 VM (`Node v18.20.4`) | **通过** | `npm ci` + `check:env` + `vue-tsc --noEmit` + `uni build -p mp-weixin` 全部退出码 0 |
| PHP 8.3 Lint (`php -l`) | 沙盒无 PHP | **待本地/CI 执行** | 已在 `.github/workflows/ci.yml` 强制配置 |
| Composer Validate & Audit (`--locked`) | 沙盒无 Composer | **待本地/CI 执行** | `backend/composer.lock` 需在本地 PHP 8.3 环境通过 `sync_to_github.ps1` 自动生成并提交 |
| 后端 Unit (`tests/Unit`) | 沙盒无 PHP | **待本地/CI 执行** | 包含 `P1ReleaseContractTest`、`Phase9JushuitanTest`、`V144ReleaseBlockerTest`、`V145OutboundAndStateMachineTest` |
| 后端 Integration (`tests/Integration`) + MySQL 8 + Redis | 沙盒无 PHP/MySQL/Redis | **待本地/CI 执行** | 已接入 `.github/workflows/ci.yml` 的 MySQL 8 + Redis 服务容器，设置 `RUN_DB_INTEGRATION=1` 自动执行 |

## 5. 尚未完成事项
1. **本地生成 `backend/composer.lock` 并推送至 GitHub**：当前沙盒无 `php`/`composer` 且策略禁止远端 `git push`，需在本地运行 `.\sync_to_github.ps1` 生成锁文件、提交推送至 `main` 分支，并验收 GitHub Actions 中 `frontend-builds` 与 `backend-php83` 全部 Job 变绿。
2. **微信支付真实商户环境联调**：需配置真实商户号、APIv3 密钥、私钥/平台证书与公网 HTTPS 回调域名，验证真实小程序下单、找人代付、支付异步回调、主动查单与原路退款闭环。
3. **聚水潭 OpenAPI 沙箱/生产授权联调**：需配置商家真实 `app_key`/`app_secret`/`access_token`/`shop_id` 与仓库/SKU 映射，实测 `/open/jushuitan/orders/upload`、`/open/inventory/query`、`/open/orders/out/simple/query` 与消息推送验签。
4. **真实服务器与微信小程序体验版验收**：需在目标 Linux + Nginx + Supervisor + MySQL 8 + Redis 生产/预发环境部署，并在微信公众平台配置合法 `request`/`socket` 域名后完成真机全链路验收。

## 6. 最终上线评估
**可以进入预发布环境测试，但暂不建议正式上线。**

> 判定依据：本轮已完成 P0/P1 全部源码级整改、数据库增量迁移 `004_v14_5_outbound_inventory_integrity.sql`、三端构建验证及 MySQL 8 + Redis 集成测试 CI 编排；但因沙盒环境缺少 PHP 8.3/Composer/MySQL 运行时且未执行远端 `git push`，尚需完成本地生成 `composer.lock`、GitHub Actions 全绿验收以及微信支付/聚水潭真实商户环境联调后，方可进入正式生产上线验收。
