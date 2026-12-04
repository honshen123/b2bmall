# B2B 供应链商城 V14.4 生产发布阻断整改与交付验收报告

- **基准仓库**：`https://github.com/honshen123/b2bmall`（基准 Commit：`8325ab03883803e7e29c1484d201d6684cc40dd3`）
- **交付版本**：`V14.4 Release Candidate`
- **核查日期**：2026-12-03

---

## 一、核心发布阻断项整改清单

### 1.1 修复 PHPUnit `Phase9JushuitanTest::testInventoryFormulaNeverUsesRawQtyDirectly` 失败
- **根因定位**：`app\integration\Jushuitan\Legacy\JushuitanInventoryService::__construct()` 原先在无参构造时直接实例化 `JushuitanClient`、`StockService` 与 `SystemConfigService`，进而触发 `think\facade\Cache` 与 ThinkPHP 容器初始化，导致脱离完整应用容器的纯单元测试抛出 `ClassNotFoundException: class not exists: cache`。
- **源码整改**：
  - 修改 `backend/app/integration/Jushuitan/Legacy/JushuitanInventoryService.php`：构造函数依赖改为可选延迟初始化（`?JushuitanClient`、`?StockService`、`?SystemConfigService`、`?JushuitanInventoryMapper`），纯计算方法 `calculateOrderAllocatableQty()` 在显式传入配置开关时直接委托纯静态/无状态函数 `JushuitanInventoryMapper::calculateAllocatableQty()`，零触发 `Cache`/`Db`/HTTP 客户端。
  - 新增 `backend/tests/Unit/V144ReleaseBlockerTest.php`：提供完全不依赖 ThinkPHP 容器、Redis 或 MySQL 的纯单元测试，验证库存换算公式与出库状态推进逻辑。

### 1.2 Composer 依赖锁定与严格安全审计（`PKSA-y2cr-5h3j-g3ys`）
- **安全核查**：`backend/composer.json` 已锁定 `firebase/php-jwt: ^7.0`（彻底修复 `PKSA-y2cr-5h3j-g3ys` / `CVE-2025-45769`），且 `backend/.env.example` 的 `JWT_SECRET` 已满足 HS256 ≥ 32 字节长度要求。
- **CI 流水线加固**：更新 `.github/workflows/ci.yml`，在 `backend-php83` 任务中严格执行：
  1. `composer validate --strict`
  2. `composer install --no-interaction --prefer-dist`
  3. `composer audit --locked`（绝不删除 `--locked` 或静默忽略高危漏洞）
  4. `vendor/bin/phpunit tests/Unit`
- **诚实说明**：当前沙盒 VM 未安装 `php` 与 `composer`，因此**未能在沙盒内直接生成 `backend/composer.lock` 或运行 `composer audit --locked` / `phpunit`**。随本交付包提供的 `sync_to_github.ps1` 已内置自动检测脚本：在您本地 PHP 8.3 + Composer 环境执行时，将自动运行 `composer update --no-interaction` 生成 `backend/composer.lock` 并执行 `composer validate --strict`、`composer audit --locked` 与 `vendor/bin/phpunit tests/Unit` 后再推送 GitHub。

### 1.3 聚水潭库存换算公式与多仓映射规范
- **统一换算口径**：
  - **ERP 可配货数**：`max(0, qty - order_lock - lock_qty - (deduct_pick_lock ? pick_lock : 0) + (include_virtual ? virtual_qty : 0))`（严禁直接使用裸 `qty`，默认剔除次品 `defective_qty`）。
  - **商城可售库存 (`available_qty`)**：`max(0, ERP可配货数 - reserved_qty - confirmed_qty)`（由 `StockService::applyErpStockSnapshot()` 在行锁事务中重算并落库 `stock_logs` 与 `stock_reconciliation_logs`）。
- **多仓隔离修复**：`JushuitanInventoryService::syncInventoryByWindow()` 严格过滤 `sync_status = 1`；`handleInventoryPush()` 严格按 `erp_warehouse_mappings` / `warehouses.erp_wms_co_id` 解析仓库，**禁止在未匹配映射时静默回退到 1 号仓**。

### 1.4 聚水潭出库回传幂等性与完整性加固
- 修改 `backend/app/integration/Jushuitan/Mapper/JushuitanOutboundMapper.php` 与 `backend/app/integration/Jushuitan/Service/JushuitanOutboundService.php`：
  1. **终态拦截**：订单处于 `CANCELLED`、`REFUNDED`、`CLOSED` 终态时，拒绝创建出库批次或推进发货状态，写入 `OUTBOUND_TERMINAL_ORDER_CONFLICT` 告警至 `erp_alert_records`。
  2. **必填出库单号**：`erp_out_id` (`io_id`/`out_id`) 为空时记录 `OUTBOUND_MISSING_ERP_OUT_ID` 告警并抛出 `RuntimeException`（移除随机兜底批次号）。
  3. **空物流单号拦截**：`tracking_nos` 为空时记录 `OUTBOUND_EMPTY_TRACKING_NO` 告警并返回 `skipped=true`，绝不错误将订单推进为 `SHIPPED`。
  4. **严格仓库映射**：未配置 `erp_wms_co_id` 映射时写入 `WAREHOUSE_MAPPING_MISSING` 告警并抛出异常，杜绝串仓。
  5. **幂等去重**：`logistics_traces` 按 `trace_hash` 去重插入，`order_package_items` 按 `(package_id, order_item_id)` 幂等落库，支持多包裹、分批/分仓发货与单号变更更新。

### 1.5 订单与微信支付并发安全
- 修改 `backend/app/service/payment/PaymentService.php`：在 `settleVerifiedWechatTransaction()` 中新增终态保护。当已取消/已退款/已关闭（`CANCELLED`/`REFUNDED`/`CLOSED`）的订单收到微信延迟支付成功回调或主动查单成功结果时，**严禁复活订单或重新确认已释放库存**，而是将支付单标记为 `MANUAL_CHECK` 并向 `erp_alert_records` 写入 `CRITICAL` 级别 `PAYMENT_LATE_ON_CANCELLED_ORDER` 告警。
- 新增 `backend/tests/Integration/V144DatabaseIntegrationTest.php`：覆盖 ERP 库存快照重算、出库防错/幂等及终态延迟支付保护的真实 MySQL 事务测试（通过 `RUN_DB_INTEGRATION=1` 触发）。

---

## 二、验证执行情况（实测 vs 待执行）

| 检查项 | 执行环境 | 结果 | 说明 |
| --- | --- | --- | --- |
| PHP 全量 PSR-4 大小写与 `use` 引用一致性 | 沙盒 VM (Python 静态扫描) | **通过** | 扫描 200 个 PHP 文件，0 处 PSR-4 路径/命名空间冲突，0 处未解析 `app\*` 导入，0 处界定符异常 |
| `admin-pc` 依赖/环境变量/TS/构建 | 沙盒 VM (`Node v18.20.4`) | **通过** | `npm ci`、`check:env`、`vue-tsc --noEmit`、`vite build` 全部 0 报错退出 |
| `h5-hq-picking` 依赖/环境变量/TS/构建 | 沙盒 VM (`Node v18.20.4`) | **通过** | `npm ci`、`check:env`、`vue-tsc --noEmit`、`uni build` 全部 0 报错退出 |
| `miniapp-store` 依赖/环境变量/TS/构建 | 沙盒 VM (`Node v18.20.4`) | **通过** | `npm ci`、`check:env`、`vue-tsc --noEmit`、`uni build -p mp-weixin` 全部 0 报错退出 |
| `composer.lock` 生成与 `composer audit --locked` | 沙盒无 PHP/Composer | **待本地/CI 执行** | 请运行 `sync_to_github.ps1` 或在 PHP 8.3 环境执行 `composer update && composer validate --strict && composer audit --locked` |
| PHPUnit 单元测试与 MySQL 集成测试 | 沙盒无 PHP/MySQL | **待本地/CI 执行** | `vendor/bin/phpunit tests/Unit` 及 `RUN_DB_INTEGRATION=1 vendor/bin/phpunit tests/Integration` 需在目标环境执行 |
| GitHub 远端推送 | 沙盒策略限制外推 | **待本地推送** | 已提供 `sync_to_github.ps1` 一键完成锁定、校验与推送 |

---

## 三、交付物与下一步操作

1. **源码压缩包**：`b2bmall_delivery_ready_v14_4_release_candidate.zip`（已剔除 `node_modules`、`dist`、`vendor`、`.git`）。
2. **Windows 一键同步脚本**：`sync_to_github.ps1`（UTF-8 BOM 编码，内置 Composer 锁定与 PHPUnit 预检后推送至 `main` 分支）。
3. **建议上线前最后一步**：
   - 在本地 PowerShell 执行 `.\sync_to_github.ps1`（将自动生成并提交 `backend/composer.lock` 并触发 GitHub Actions CI）。
   - 在目标预发 MySQL 8 + Redis 环境设置 `RUN_DB_INTEGRATION=1` 运行 `vendor/bin/phpunit tests/Integration` 完成真实库事务回归。
