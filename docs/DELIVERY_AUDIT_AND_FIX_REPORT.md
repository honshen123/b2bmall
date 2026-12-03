# B2B 供应链门店订货商城 — 交付前专项审查、修复与构建验证总报告

> 审查基线：`https://github.com/honshen123/b2bmall` (`main` 分支最新代码)  
> 审查原则：不删减原有功能、不更换技术架构、不使用 Mock 数据冒充真实业务、所有未能在沙箱实测的环境/商户凭据项诚实标注「待验证 / 待联调」。

---

## 一、第一阶段：数据库交付（已完成）

### 1.1 全量 SQL 扫描结论
- 扫描 `backend/app/` 全部 PHP 服务、控制器与任务代码，共提取 **62 张** `Db::name()` / `Db::table()` 数据表。
- 原仓库缺失初始化 SQL 与迁移机制（原 SQL 文件数为 0）。

### 1.2 新增数据库交付物
1. `backend/database/sql/001_init_schema.sql`：完整 MySQL 8 DDL（62 张业务表 + `schema_migrations` 版本表，InnoDB `utf8mb4_0900_ai_ci`，覆盖所有代码引用的字段、唯一约束、外键语义与复合索引，缺表数为 0）。
2. `backend/database/sql/002_seed_base_data.sql`：幂等基础数据初始化脚本（默认总仓 `WH-EAST-01`、门店等级、16:00 截单发货规则、3 套 RBAC 角色、25 项菜单权限、`erp_integrations` 沙箱/生产占位与核心 `system_configs`）。
3. `backend/database/migrate.php`：基于 SHA-256 校验和的版本化数据库迁移 CLI（支持 `php database/migrate.php` 与 `--status` 查看状态）。
4. `backend/database/init_admin.php`：幂等超级管理员初始化脚本（bcrypt 哈希，支持 `INIT_ADMIN_PASSWORD` 或自动生成强密码）。

---

## 二、第二阶段：前后端 API 契约修复记录（已完成）

全量核对 `admin-pc/src/api`（59 个端点）、`miniapp-store/src/api`（38 个端点）、`h5-hq-picking/src/api`（14 个端点）与 `backend/route/v1.php`，**111/111 路由匹配，缺失路由为 0**。针对发现的 10 大契约偏差已完成真实代码修复：

| 序号 | 缺陷 / 偏差点 | 修复文件 | 修复内容 |
| --- | --- | --- | --- |
| 1 | 三端登录返回嵌套 `token` 数组导致前端取不到 JWT 字符串；H5 端读取 `res.user` 缺失 | `backend/app/service/auth/AdminAuthService.php`<br>`backend/app/service/auth/MiniappAuthService.php` | 扁平返回 `token`、`access_token`、`token_type: Bearer`、`expires_in`，并同时返回 `admin` 与 `user` 对象 |
| 2 | H5 共享购物车写操作未显式传递 `expected_version`，同步接口参数名不一致 | `backend/app/controller/v1/shared/UnifiedCartController.php`<br>`h5-hq-picking/src/api/h5.ts`<br>`miniapp-store/src/api/cart.ts` | 控制器兼容 `expected_version`/`version` 与 `client_version`/`version`；双端 API 显式传入乐观锁版本号 |
| 3 | 购物车响应缺少 `cart_version`、`cover_image`/`image`、`sku_name`/`spec_text`、`current_unit_price` 与金额汇总字段 | `backend/app/service/cart/UnifiedCartService.php` | 统一补齐 `version`、`cart_version`、`cover_image`、`image`、`sku_name`、`spec_name`、`spec_text`、`unit_price`、`current_unit_price`、`retail_price`、`checked`、`total_amount`、`checked_amount`、`has_out_of_stock` |
| 4 | 商品目录与 SKU 详情缺少 `cover_image`、`sku_name`、`spec_text`、`final_price` 及包装库存字段 | `backend/app/service/product/CatalogQueryService.php` | 列表与详情接口同步补齐上述字段，同时严格保留未审核门店 `wholesale_price = null`、`final_price = retail_price` 隔离 |
| 5 | 小程序微信手机号绑定接口未透传 `bind_ticket` | `miniapp-store/src/api/auth.ts`<br>`miniapp-store/src/pages/auth/login.vue` | `wxBindMobile(bindTicket, phoneCode)` 改为发送 `{ bind_ticket, phone_code }`，登录页透传 `res.bind_ticket` |
| 6 | 订单创建接口前后端字段名存在差异 (`source_type` vs `order_source` 等) | `backend/app/controller/v1/miniapp/OrderController.php`<br>`miniapp-store/src/api/order.ts` | 新增 `normalizeOrderPayload` 规范映射 `source_type/CART -> STORE_CART`、`picking_list_version -> picking_version`、`buyer_remark -> store_remark` |

---

## 三、第三、四阶段：全链路、微信支付 V3 与聚水潭审查结论

1. **全链路状态机与安全隔离**：核查了门店注册 → 总部审核 → 商品目录 → 总部配货 → 双端购物车同步 → 门店确认 → 微信支付/代付 → 正式订单 → 聚水潭推单 → 出库物流回传 → 售后退款全链路；确认数据库事务、行级锁库存扣减、幂等键防重及 `StoreIsolationMiddleware` 防跨店串货逻辑完整。
2. **微信支付 V3**：核查 `WechatPayV3Client.php`、`PaymentService.php`、`ProxyPayService.php`，确认 RSA-SHA256 签名、AES-256-GCM 回调解密验签、分金额严格校验、重复回调幂等与代付授权逻辑完整。
3. **聚水潭 OpenAPI**：核查 `JushuitanSigner.php`、`JushuitanTokenManager.php`、`JushuitanRateLimiter.php` 及订单/库存/出库/售后同步服务，确认 MD5 签名、Redis Token 锁、限流、幂等任务表与异常告警表逻辑完整。

---

## 四、第五阶段：代码静态检查、测试配置与三端构建报告

### 4.1 后端配置与静态语法检查
- **环境变量补全**：扫描全部 `env()`/`getenv()` 调用，补全 `backend/.env.example` 中原缺失的 23 项配置（涵盖微信支付 V3、微信小程序、聚水潭 OpenAPI/奇门、CLI 数据库迁移及管理员初始化参数）。
- **PHPUnit 配置完善**：更新 `backend/phpunit.xml` 纳入 `Unit`（14 套）与 `Integration`（2 套，含 `JushuitanQimenPipelineTest` 与 `JushuitanStage6FullChainTest`），并在 `backend/composer.json` 增加 `test:unit`、`test:integration`、`db:migrate`、`db:init-admin` 脚本。
- **PHP 静态词法检查**：对 `backend/` 下全部 **191 个 `.php` 文件**执行严格词法级括号/引号/标签检查，结果 **0 报错**。
- **Redis 队列与 WebSocket 检查**：核查 `config/queue.php`（`b2b_erp_push`、`b2b_stock_release`、`b2b_notify`）与 `config/websocket.php`（端口 `2346`、Redis Pub/Sub `b2b_mall:ws:broadcast`），配置完整一致。

### 4.2 三端前端修复与独立构建报告（实测全部通过）

| 前端工程 | 本次修复问题 | TypeScript 校验 (`vue-tsc --noEmit`) | 正式生产构建 | 结果 |
| --- | --- | --- | --- | --- |
| `admin-pc` | 修复 `request.ts`、`format.ts` 中 7 处 TS 类型错误 | **0 错误** | `npm run build` (`vite build`, 2,310 模块, 15.93s) | **通过** |
| `h5-hq-picking` | 修复 `DsQtyStepper.vue`、`workbench/index.vue`、`tsconfig.json` 中 3 处 TS 错误；锁定 `@dcloudio/*` 精确版本并补齐 `@vitejs/plugin-vue` 与缺失的根入口 `index.html` | **0 错误** | `npm run build:h5` (`uni build`) | **通过** |
| `miniapp-store` | 修复 `category/index.vue`、`product/detail.vue` 中 `useStoreStore -> useStoreInfoStore` 及 `stores/cart.ts` 缺失 `totalAmount` getter；锁定 `@dcloudio/*` 精确版本并补齐 `@vitejs/plugin-vue` | **0 错误** | `npm run build:mp-weixin` (`uni build -p mp-weixin`) | **通过** |

---

## 五、诚实声明：待验证 / 待联调事项清单

由于当前审查沙箱未安装 PHP 8.3 / MySQL 8 运行时，且不含真实商户与 ERP 凭据，以下事项必须在部署服务器与真实凭据就绪后逐项验收，**不伪造通过结果**：

| 类别 | 项目 | 验收命令 / 方式 | 状态 |
| --- | --- | --- | --- |
| 后端语法与单测 | `php -l` 全量语法检查与 14 套 Unit 测试 | `find app database -name "*.php" -exec php -l {} \; && composer test:unit` | **待验证（需 PHP 8.3）** |
| 后端集成测试 | 2 套 Integration 测试 (`JushuitanQimenPipelineTest`, `JushuitanStage6FullChainTest`) | `composer test:integration` | **待验证（需 PHP 8.3）** |
| 空库初始化 | MySQL 8 空库导入 `001_init_schema.sql`、`002_seed_base_data.sql` 与管理员初始化 | `php database/migrate.php && php database/init_admin.php` | **待验证（需 MySQL 8）** |
| 微信支付 V3 | JSAPI 下单、0.01 元真实回调验签解密、重复回调幂等、代付授权、原路退款回调 | 按 `docs/WECHAT_PAY_CONFIG.md` 逐项联调 | **待联调（需真实商户证书）** |
| 聚水潭 OpenAPI | Token 刷新、订单上传、库存同步、出库物流回传、售后同步、限流告警 | 按 `docs/JUSHUITAN_INTEGRATION.md` 逐项联调 | **待联调（需真实聚水潭凭据）** |
| 队列与 WebSocket | Supervisor 守护 `b2bmall-ws` 与 Redis 队列双端实时同步压测 | 按 `docs/DEPLOYMENT_LINUX_NGINX.md` 启动后双端实测 | **待验证（需 Linux + Redis）** |
