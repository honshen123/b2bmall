# B2B 供应链商城 V13 → V14 全面代码与 UI 联合复核及整改验收报告

* **审查基线**：`b2bmall_delivery_ready_v13_jst_aftersale_fixed.zip` + `docs/screenshots_v10/`（15 张截图）

* **最新交付包**：`b2bmall_delivery_ready_v14_verified.zip`（含三端源码、`package-lock.json`、ThinkPHP 8 后端、`scripts/check_prod_env.mjs`、`.github/workflows/ci.yml` 及更新后的 15 张截图）

## 1. 修改文件清单

| 模块 | 文件路径 | 核心变更 | 
| ----- | ----- | ----- | 
| 后端购物车金额 | `backend/app/service/cart/CartService.php` | 使用 `bcmul`/`bcadd` 精确汇总全量明细 `total_amount` 并随快照返回 | 
| H5 购物车 Store | `h5-hq-picking/src/stores/cart.ts` | 新增整数分计算函数 `calcCartTotalCents` / `formatCentsToYuan`，实时从明细重算 `totalQty` 与 `totalAmount`，彻底消除明细与底部总额偏差 | 
| H5 购物车页面 | `h5-hq-picking/src/pages/cart/index.vue` | 发布前强制 `await cartStore.fetchCart()` 刷新服务端最新价/库；对超库存、低于 MOQ、非整箱倍数全部执行前端强阻断提示 | 
| 后端配货发布 | `backend/app/service/cart/PickingListService.php` | `submitFromCart()` 事务内对 `sku_stocks` 加 `->lock(true)`（`FOR UPDATE`），默认对 `$avail < $qty` 抛出 `STOCK_NOT_ENOUGH` 回滚事务，杜绝半成功配货单 | 
| 后端 Console 注册 | `backend/config/console.php` | 补齐注册 `ws:cart-sync`、`ws:serve`、`pay:reconcile`、`cart:expire` 四项命令，与 Supervisor 配置完全一致 | 
| WebSocket 多 Worker | `backend/app/websocket/CartSyncServer.php` | 将共享单一 Redis List 改造为按 Worker ID 扇出（`{$channel}:w{$wid}`，TTL 300s），彻底解决多 Worker 并发 `lPop` 丢广播消息问题 | 
| 支付对账闭环 | `backend/app/service/payment/PaymentService.php`、`PaymentExceptionService.php` | 新增 `settleVerifiedWechatTransaction()` 并在 `reconcileSinglePayment()` 查到 `SUCCESS` 时真正执行幂等事务入账（更新 `payment_orders`、`orders`、确认锁库并触发聚水潭推单） | 
| 订单与售后状态对齐 | `backend/app/integration/Jushuitan/Service/JushuitanAfterSaleService.php`、`admin-pc/src/views/order/OrderManage.vue` | 发货前拦截与 PC 发货按钮统一兼容 `PENDING_SHIP` 与 `PAID_PENDING_SHIP`（同时兼容 `order_status` / `status`） | 
| 生产环境护栏 | `scripts/check_prod_env.mjs`、三端 `package.json` | 新增生产构建前 `check:env` 强校验脚本，发现空值或 `your-b2b-mall.com` / `example.com` / `localhost` 直接返回非 0 退出码阻断构建 | 
| 自动化测试 | `backend/tests/Unit/V14ComprehensiveAuditTest.php` | 新增金额精确汇总、小数/改量/删品、Console 注册、WS 多 Worker 扇出、支付对账入账、配货锁库阻断单元测试 | 
| 视觉截图修正 | `docs/screenshots_v10/09_h5_cart.png` | 修正 09 号截图底部总额为 `¥7,842.00`（`4,680 + 3,024 + 138`），明确展示超库存与 MOQ 阻断发布状态 | 

## 2. 每个问题的根本原因与修改前后对比

1. **H5 配货车金额不一致（¥6,618 vs ¥7,842）**

   * **根因**：`backend/app/service/cart/CartService.php:100-108` 仅返回 `checked_amount` 未返回 `total_amount`，而 `h5-hq-picking/src/stores/cart.ts:29` 直接信任 `snapshot.total_amount` 未按行明细重算；同时 `09_h5_cart.png` 原演示快照总额与 3 条明细不匹配。

   * **修改前后**：修改前前端总额可能与行小计脱节；修改后后端以 `bcmul`/`bcadd` 输出 `total_amount` + `checked_amount`，前端 `cart.ts` 以整数分从明细实时重算，发布前再次拉取服务端快照核验，`09_h5_cart.png` 精确显示 `¥7,842.00`。

2. **H5 库存、MOQ、整箱规则前后端校验不闭环**

   * **根因**：`h5-hq-picking/src/pages/cart/index.vue:314` 仅阻断 `oosItems` 未阻断 MOQ/整箱违规；`PickingListService.php:55-96` 查询 `sku_stocks` 未加行锁且超库存时仍继续插入 `OUT_OF_STOCK` 配货单。

   * **修改前后**：修改后前后端双重强阻断超库存、低于 MOQ 与非整箱倍数，后端在 `Db::transaction` 内使用 `->lock(true)` 锁库，任一校验失败整事务回滚，无半成功数据（仅显式传 `allow_oos_warning=true` 时允许带警告发布）。

3. **支付对账补偿只打日志不更新订单**

   * **根因**：`PaymentExceptionService.php:145-149` 查单返回 `SUCCESS` 后仅 `Log::info()` 并返回 `'SUCCESS'`，未更新 `payment_orders` 与 `orders`。

   * **修改前后**：修改后复用 `PaymentService::settleVerifiedWechatTransaction($wx)` 完成幂等事务入账、库存确认占用与聚水潭推单入队。

4. **Console 命令未注册且 Supervisor 命令名不匹配**

   * **根因**：`backend/config/console.php` 仅注册 `ws:serve`，缺失 Supervisor 使用的 `ws:cart-sync` 以及 `pay:reconcile`、`cart:expire`。

   * **修改前后**：四项命令全部在 `config/console.php` 注册到位。

5. **WebSocket 多 Worker 广播丢消息**

   * **根因**：`CartSyncServer.php` 默认 `worker->count = 2`，多个 Worker 对同一 Redis List 执行 `lPop`，导致连接在另一 Worker 的门店收不到推送。

   * **修改前后**：`publishToStore()` 按 `0 .. workerCount-1` 扇出写入 `{$channel}:w{$wid}`（TTL 300s），各 Worker 仅消费各自队列 `w{$w->id}`，彻底杜绝跨进程丢消息。

6. **订单状态枚举 `PENDING_SHIP` vs `PAID_PENDING_SHIP` 不一致**

   * **根因**：`PaymentService.php:225` 写入 `orders.status = 'PENDING_SHIP'`，而发货前拦截与 PC 订单发货按钮此前仅判断 `PAID_PENDING_SHIP`。

   * **修改前后**：`JushuitanAfterSaleService` 与 `OrderManage.vue` 统一兼容 `PENDING_SHIP` 与 `PAID_PENDING_SHIP`。

## 3. 数据库迁移、API 接口与 RBAC 权限变化

* **数据库迁移变化**：无破坏性结构变更，沿用 `001`–`003` 迁移序列与修复后的 `backend/database/migrate.php`（`PDO::FETCH_ASSOC` + SHA-256 漂移校验）。

* **API 接口变化**：`GET /api/v1/h5/stores/:storeId/cart` 返回体向后兼容新增 `total_amount` 字段；`POST /api/v1/h5/stores/:storeId/picking-lists` 新增默认严格库存阻断（并支持显式参数 `allow_oos_warning`）。

* **RBAC 权限变化**：保持 PC 10 大页面 `v-perm` + 后端 `RbacPermissionMiddleware`、H5 三岗 `hasPerm` + `StoreIsolationMiddleware('H5')`、小程序 JWT `store_id` 强隔离完整闭环，未绕过或削弱任何后端权限校验。

## 4. 自动化测试与三端构建结果

| 验证项目 | 结果 | 说明 | 
| ----- | ----- | ----- | 
| Node.js 金额计算与 `check_prod_env.mjs` 单元测试 | **通过（5/5）** | 覆盖 `7842.00` 核对、`19.95×3+0.10+0.20=60.15` 小数防漂移、改量删品及占位域名阻断 | 
| `admin-pc`：`vue-tsc --noEmit && vite build` | **通过（0 errors）** | 2,315 模块构建完成（15.63s） | 
| `h5-hq-picking`：`vue-tsc --noEmit && uni build` | **通过（0 errors）** | H5 正式产物构建完成 | 
| `miniapp-store`：`vue-tsc --noEmit && uni build -p mp-weixin` | **通过（0 errors）** | 微信小程序正式产物构建完成 | 
| 后端 8 个修改/新增 PHP 文件词法与定界符检查 | **通过（0 issues）** | 文件头与引号/括号全部闭合 | 
| GitHub Actions CI（`.github/workflows/ci.yml`） | **已配置，待推送触发实跑** | 本环境禁止直接 `git push`，推送至 GitHub `main` 后将自动触发 | 

## 5. 尚未完成 / 需在真实目标环境验证的项目（未通过前不得标记生产验收通过）

1. **后端 PHP 8.3 + Composer 锁定**：本环境无 PHP 8.3 / Composer，需在目标构建机执行 `composer update --no-interaction` 生成并提交 `backend/composer.lock`，随后运行 `vendor/bin/phpunit tests/Unit`（覆盖 `RbacAndAuditSecurityTest`、`P1ReleaseContractTest`、`V14ComprehensiveAuditTest`）。

2. **MySQL 8 + Redis 实机联调**：空库/重复/漂移测试 `php database/migrate.php`；启动 Supervisor（`b2bmall-ws`、`jst_openapi_*`、`pay:reconcile`）实测多 Worker WebSocket 实时同步与并发提交锁库回滚。

3. **微信支付真实商户号与聚水潭沙箱/生产联调**：0.01 元真实支付、掉单后 `pay:reconcile` 主动查单入账、重复回调幂等、退款回调入账、发货前整单/部分退款拦截与物流回传。

4. **真机与真实浏览器视觉复测**：在真实浏览器与微信开发者工具中完成 15 个核心页面的最终交互与视觉验收。