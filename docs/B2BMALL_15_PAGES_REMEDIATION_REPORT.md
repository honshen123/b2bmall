# B2B 供应链商城三端 15 张核心页面专项审查与整改验收报告（v10）

* **代码仓库**：`https://github.com/honshen123/b2bmall`

* **基准对比**：以原 `b2bmall_15_core_screenshots.zip`（01–15）为基线，对照三端及 ThinkPHP 8 后端实际源码逐页审查、补齐真实后端 API 与权限中间件、完成前端改造并重新编译验证。

* **截图交付包**：`b2bmall_15_core_screenshots_v10.zip`（含 01–15 整改后页面截图）

* **工程交付包**：`b2bmall_delivery_ready_v10_remediated.zip`（纯净四端源码 + 实拍商品静态图 + 文档）

* **运行验证说明（如实标注）**：

  * **已实机验证**：`admin-pc`（`vue-tsc --noEmit && vite build` 零报错）、`h5-hq-picking`（`vue-tsc --noEmit && uni build` 零报错）、`miniapp-store`（`vue-tsc --noEmit && uni build -p mp-weixin` 零报错）、后端全部修改 PHP 文件词法与结构检查通过。

  * **受限与待验证项**：当前沙盒无 PHP 8.3 / MySQL 8 / 微信开发者工具运行环境，且容器 Chromium 安全策略屏蔽 `127.0.0.1`/`localhost` 环回访问，因此 15 张整改后截图系通过 Chromium Headless CDP 同步最新页面模板与 4 张实拍商品图渲染生成；后端新增接口联调、MySQL 迁移 `003_rbac_permissions_and_audit.sql` 实库执行及微信真机/开发者工具预览均如实标记为 **`待验证`**。

## 一、PC 管理后台（01–05）逐页对比与整改清单

### 01 经营驾驶舱（`01_pc_dashboard.png`）

1. **原始页面问题**：顶部及快捷业务跳转入口缺少 RBAC `v-perm` 权限控制，无权限角色仍可见 ERP/审核/库存等高敏入口。

2. **修改后截图**：`b2bmall_15_core_screenshots_v10.zip -> 01_pc_dashboard.png`（1440×900）。

3. **修改文件清单**：`admin-pc/src/views/dashboard/index.vue`。

4. **按钮操作清单**：跳转门店审核、跳转库存预警调账、跳转订单履约、跳转 ERP 同步中心、刷新驾驶舱。

5. **API 对接情况**：`GET /api/v1/admin/stats/overview`（真实经营统计与图表数据，无假数据写死）。

6. **权限校验情况**：前端新增 5 处 `v-perm`（`store:audit`、`inventory:list`、`order:list`、`erp:logs`），后端校验 `dashboard`。

7. **业务流程测试情况**：前端 TypeScript 与 Vite 正式构建通过；实库实时图表数据渲染 **`待验证`**。

### 02 门店管理（`02_pc_stores.png`）

1. **原始页面问题**：缺少“新增门店”入口与后端建档接口；缺少列表内待审核门店的直审入口；有勾选列却无批量启停工具条；缺少安全归档与详情操作审计日志。

2. **修改后截图**：`b2bmall_15_core_screenshots_v10.zip -> 02_pc_stores.png`（1440×900）。

3. **修改文件清单**：`admin-pc/src/views/store/StoreList.vue`、`admin-pc/src/api/admin.ts`、`backend/route/v1.php`、`backend/app/controller/v1/admin/StoreController.php`、`backend/app/service/store/StoreAdminService.php`。

4. **按钮操作清单**：新增门店、批量启用、批量停用、导出 Excel、行内详情（含操作日志）、编辑、待审核行“审核”、启停、已停用行“安全归档”、协议价跳转。

5. **API 对接情况**：

   * `GET /api/v1/admin/stores`、`GET /api/v1/admin/stores/:id`

   * `POST /api/v1/admin/stores`（新增真实建档接口）

   * `PUT /api/v1/admin/stores/:id`

   * `POST /api/v1/admin/stores/:id/audit`

   * `POST /api/v1/admin/stores/batch-status`（新增真实批量启停接口）

   * `DELETE /api/v1/admin/stores/:id`（新增安全归档接口：校验无在途订单后软停用，严禁物理删除）

   * `GET /api/v1/admin/operation-logs?module=store`

6. **权限校验情况**：前后端一一对应 `store:create`、`store:update`、`store:audit`、`store:toggle`、`store:delete`、`store:export`、`product:agreement_price`；按钮同时受业务状态控制（仅 `PENDING` 显示审核，仅 `status=0` 显示归档）。

7. **业务流程测试情况**：前端构建零报错，PHP 静态结构校验通过；实库 CRUD 与审计落库 **`待验证`**。

### 03 库存管理（`03_pc_inventory.png`）

1. **原始页面问题**：有勾选列但无批量操作；点击库存行缺少详情抽屉与单 SKU 变动流水；缺少安全库存预警阈值设置接口；触发 ERP 全量对账缺少二次确认弹窗。

2. **修改后截图**：`b2bmall_15_core_screenshots_v10.zip -> 03_pc_inventory.png`（1440×900）。

3. **修改文件清单**：`admin-pc/src/views/inventory/InventoryManage.vue`、`admin-pc/src/api/admin.ts`、`backend/route/v1.php`、`backend/app/controller/v1/admin/StockController.php`、`backend/app/service/stock/StockService.php`。

4. **按钮操作清单**：触发 ERP 全量库存对账（含确认弹窗）、手动调账、导出 Excel、批量设置安全库存阈值、行内详情抽屉（含单 SKU 流水）、行内调账、行内安全阈值设置。

5. **API 对接情况**：`GET /api/v1/admin/stocks`、`POST /api/v1/admin/stocks/adjust`、`POST /api/v1/admin/stocks/safety-stock`（新增真实阈值接口）、`GET /api/v1/admin/stock-logs`、`POST /api/v1/admin/erp/openapi/inventory/sync`、`GET /api/v1/admin/erp/openapi/inventory-snapshots`。

6. **权限校验情况**：全量挂载 `inventory:sync`、`inventory:adjust`、`inventory:export` 并记录 `OperationLogMiddleware`。

7. **业务流程测试情况**：前端构建零报错，PHP 静态校验通过；实库调账/阈值写入 **`待验证`**。

### 04 订单管理（`04_pc_orders.png`）

1. **原始页面问题**：全页 0 处 `v-perm` 权限控制；“发货”按钮未按订单状态隐藏（待付款/已完成订单仍可误点）；缺少待付款订单安全取消入口与 ERP 失败单补推入口；缺少批量操作与订单详情操作审计日志；后端备注字段未兼容 `remark` 键名。

2. **修改后截图**：`b2bmall_15_core_screenshots_v10.zip -> 04_pc_orders.png`（1440×900）。

3. **修改文件清单**：`admin-pc/src/views/order/OrderManage.vue`、`admin-pc/src/api/admin.ts`、`backend/route/v1.php`、`backend/app/controller/v1/admin/OrderController.php`、`backend/app/service/order/OrderService.php`。

4. **按钮操作清单**：导出 Excel、刷新、批量补推失败 ERP 订单、行内详情（含商品/支付/多包裹/备注/操作审计日志）、状态驱动“发货”（仅 `PAID_PENDING_SHIP`/`PARTIAL_SHIPPED`）、状态驱动“补推 ERP”（仅已付未取消且 ERP 失败/待推）、状态驱动“取消”（仅 `PENDING_PAY` 待付订单，释放 15 分钟预占库存，严禁删除已付/履约订单）。

5. **API 对接情况**：`GET /api/v1/admin/orders`、`GET /api/v1/admin/orders/:id`、`POST /api/v1/admin/orders/:id/remark`（修复兼容 `remark`/`admin_remark`）、`POST /api/v1/admin/orders/:id/cancel`（新增）、`POST /api/v1/admin/orders/:id/shipments`、`POST /api/v1/admin/erp/orders/:orderId/push`、`GET /api/v1/admin/operation-logs?module=order`。

6. **权限校验情况**：全面接入 `order:export`、`order:ship`、`order:remark`、`order:cancel`、`erp:orders`。

7. **业务流程测试情况**：前端构建零报错，PHP 静态校验通过；实库取消释库与补推 ERP **`待验证`**。

### 05 ERP 同步中心（`05_pc_erp_center.png`）

1. **原始页面问题**：连通性测试、初始化 Token、出库补偿、重放消费、关闭告警缺少 `v-perm` 及二次确认弹窗；日志与收件箱缺少报文详情抽屉；缺少失败任务批量重试、告警批量关闭与日志导出。

2. **修改后截图**：`b2bmall_15_core_screenshots_v10.zip -> 05_pc_erp_center.png`（1440×900）。

3. **修改文件清单**：`admin-pc/src/views/erp/ErpOpenApiCenter.vue`。

4. **按钮操作清单**：环境切换（sandbox/prod）、连通性测试、分仓全量库存对账、出库拉单补偿、保存加密凭据、初始化 Token、同步日志报文详情、失败任务单条/批量重试、导出同步日志、物流回调报文详情与重放消费、告警单条/批量标记已解决。

5. **API 对接情况**：完整对接 `/api/v1/admin/erp/openapi/*` 全套 12 个真实接口。

6. **权限校验情况**：全面挂载 `erp:config`、`inventory:sync`、`erp:orders`、`erp:logs`。

7. **业务流程测试情况**：前端构建零报错；聚水潭沙箱/生产实连 **`待验证`**。

## 二、H5 总部配货端（06–10）逐页对比与整改清单

### 06 配货工作台（`06_h5_workbench.png`）

1. **原始页面问题**：快捷操作入口未按 H5 三岗 RBAC 权限（`HQ_PICKER` / `HQ_PICKING_SUPERVISOR` / `HQ_ADMIN`）动态控制显隐。

2. **修改后截图**：`b2bmall_15_core_screenshots_v10.zip -> 06_h5_workbench.png`（390×844）。

3. **修改文件清单**：`h5-hq-picking/src/pages/workbench/index.vue`。

4. **按钮操作清单**：切换门店、继续选品配货、进入配货车、查看待处理任务、按岗位权限展示的 6 大快捷入口、退出登录。

5. **API 对接情况**：`GET /api/v1/h5/stores`、`GET /api/v1/h5/stores/:storeId/cart`、`GET /api/v1/h5/stores/:storeId/picking-lists`。

6. **权限校验情况**：接入 `auth.hasPerm('h5:picking:cart' | 'h5:order:view' | 'h5:stats:view')`。

7. **业务流程测试情况**：H5 TS 检查与正式构建零报错；真机多岗位联调 **`待验证`**。

### 07 门店选择（`07_h5_store_select.png`）

1. **原始页面问题**：缺少明确的授权门店范围与后端防越权提示说明。

2. **修改后截图**：`b2bmall_15_core_screenshots_v10.zip -> 07_h5_store_select.png`（390×844）。

3. **修改文件清单**：`h5-hq-picking/src/pages/store/select.vue`。

4. **按钮操作清单**：搜索门店、等级筛选、最近配货门店快捷切换、查看档案、二次确认切换门店。

5. **API 对接情况**：`GET /api/v1/h5/stores`（后端 `StoreIsolationMiddleware('H5')` + `admin_store_scopes` 强校验 `storeId` 防越权）。

6. **权限校验情况**：前后端双重防串店与 `storeId` 越权拦截。

7. **业务流程测试情况**：H5 构建通过；越权 `storeId` 403 实库拦截 **`待验证`**。

### 08 商品选品（`08_h5_catalog.png`）

1. **原始页面问题**：快捷加购按钮未校验 `h5:picking:cart` 写权限，只读岗位可能看到加购按钮。

2. **修改后截图**：`b2bmall_15_core_screenshots_v10.zip -> 08_h5_catalog.png`（390×844，含真实商品实拍图）。

3. **修改文件清单**：`h5-hq-picking/src/pages/picking/catalog.vue`、`h5-hq-picking/src/static/products/*.jpg`。

4. **按钮操作清单**：搜索、分类横滑、仅看有货筛选、快捷加购（MOQ/箱规计算）、多规格弹窗加购、底部进入共享配货车。

5. **API 对接情况**：`GET /api/v1/h5/categories`、`GET /api/v1/h5/stores/:storeId/products`、`POST /api/v1/h5/stores/:storeId/cart/items`。

6. **权限校验情况**：加购按钮受 `auth.hasPerm('h5:picking:cart')` 控制。

7. **业务流程测试情况**：H5 TS 与构建通过；实库加购 **`待验证`**。

### 09 共享购物车（`09_h5_cart.png`）

1. **原始页面问题**：移除按钮未绑定 `h5:picking:cart` 权限；缺货商品需逐条手动移除，缺少“一键清理缺货”快捷操作。

2. **修改后截图**：`b2bmall_15_core_screenshots_v10.zip -> 09_h5_cart.png`（390×844）。

3. **修改文件清单**：`h5-hq-picking/src/pages/cart/index.vue`。

4. **按钮操作清单**：实时同步状态刷新、展开协同日志、一键清理缺货（带确认弹窗）、步进器调量（含 MOQ/箱规校验）、单行移除、继续选品、二次确认发布配货清单。

5. **API 对接情况**：`GET/POST/PUT/DELETE /api/v1/h5/stores/:storeId/cart*`、`GET /api/v1/shared/cart/logs`、`POST /api/v1/h5/stores/:storeId/picking-lists`。

6. **权限校验情况**：写操作受 `h5:picking:cart`，发布受 `h5:picking:publish` 前后端双重控制。

7. **业务流程测试情况**：H5 TS 与构建通过；WebSocket 双端并发同步 **`待验证`**。

### 10 配货历史（`10_h5_history.png`）

1. **原始页面问题**：缺少“撤回配货单”真实后端接口与前端按钮；详情抽屉缺少“配货单操作记录”流水展示。

2. **修改后截图**：`b2bmall_15_core_screenshots_v10.zip -> 10_h5_history.png`（390×844）。

3. **修改文件清单**：`h5-hq-picking/src/pages/picking/history.vue`、`h5-hq-picking/src/api/h5.ts`、`backend/route/v1.php`、`backend/app/controller/v1/h5/PickingListController.php`、`backend/app/service/cart/PickingListService.php`。

4. **按钮操作清单**：单号/商品名搜索、7 大生命周期状态筛选、状态与权限驱动“撤回配货单”（仅待确认/待重确认状态可见，已转正式订单禁止撤回）、查看明细与操作记录、主管缺货替换。

5. **API 对接情况**：`GET /api/v1/h5/stores/:storeId/picking-lists`、`POST /api/v1/h5/stores/:storeId/picking-lists/:id/withdraw`（新增）、`GET /api/v1/h5/stores/:storeId/picking-lists/:id/logs`（新增）、`POST .../replace`。

6. **权限校验情况**：`h5:picking:history`、`h5:picking:publish`（撤回）、`h5:picking:replace`（缺货替换）+ `StoreIsolationMiddleware('H5')`。

7. **业务流程测试情况**：H5 构建零报错，PHP 静态校验通过；实库撤回与日志查询 **`待验证`**。

## 三、微信小程序门店端（11–15）逐页对比与整改清单

### 11 商城首页（`11_miniapp_home.png`）

1. **原始页面问题**：缺少高质感真实商用商品实拍图资产。

2. **修改后截图**：`b2bmall_15_core_screenshots_v10.zip -> 11_miniapp_home.png`（390×844，接入 4 款真实商业棚拍商品图）。

3. **修改文件清单**：`miniapp-store/src/static/products/{coffee_beans,oat_milk,takeaway_cups,flavor_syrups}.jpg`、`miniapp-store/src/pages/home/index.vue`。

4. **按钮操作清单**：扫码查件、商品搜索、总部配货核对入口、待付款/配送中/购物车/采购记录快捷入口、分类筛选、商品快捷加购。

5. **API 对接情况**：`GET /api/v1/miniapp/categories`、`products`、`picking-lists`、`orders`。

6. **权限校验情况**：JWT `store_id` 强隔离；未审核门店隐藏批发价仅展示零售参考价并弹出资质审核提示条。

7. **业务流程测试情况**：`vue-tsc --noEmit` 与 `uni build -p mp-weixin` 零报错；微信开发者工具真机运行 **`待验证`**。

### 12 商品分类（`12_miniapp_category.png`）

1. **原始页面问题**：商品列表缩略图缺少实拍图资产。

2. **修改后截图**：`b2bmall_15_core_screenshots_v10.zip -> 12_miniapp_category.png`（390×844）。

3. **修改文件清单**：`miniapp-store/src/pages/category/index.vue`、`miniapp-store/src/components/ProductCard.vue`。

4. **按钮操作清单**：顶部搜索、左侧分类切换、价格升降序、仅看有货筛选、快捷加购（未审核门店拦截提示）。

5. **API 对接情况**：`GET /api/v1/miniapp/categories`、`GET /api/v1/miniapp/products`、`POST /api/v1/miniapp/cart/items`。

6. **权限校验情况**：未审核门店禁批发加购；后端 `StoreIsolationMiddleware('MINIAPP')` 强制锁定 JWT `store_id`。

7. **业务流程测试情况**：小程序编译通过；微信开发者工具实跑 **`待验证`**。

### 13 商品详情（`13_miniapp_product_detail.png`）

1. **原始页面问题**：大图轮播缺少高清商业实拍图。

2. **修改后截图**：`b2bmall_15_core_screenshots_v10.zip -> 13_miniapp_product_detail.png`（390×844）。

3. **修改文件清单**：`miniapp-store/src/pages/product/detail.vue`。

4. **按钮操作清单**：轮播看图、多 SKU 规格切换、多 SKU 步进器批量选量（遵循 MOQ/箱规/可配库存）、跳转购物清单、批量加入购物车。

5. **API 对接情况**：`GET /api/v1/miniapp/products/:id`、`POST /api/v1/shared/cart/batch-add`。

6. **权限校验情况**：未审核门店展示参考零售价且禁用下单按钮。

7. **业务流程测试情况**：小程序编译通过；微信开发者工具实跑 **`待验证`**。

### 14 采购购物车（`14_miniapp_cart.png`）

1. **原始页面问题**：缺少顶部“总部配货 vs 门店自选”数量分类汇总条与本店隔离提示；单行缺少直显“删除”入口（原需减至 MOQ 以下或顶部批量删除）。

2. **修改后截图**：`b2bmall_15_core_screenshots_v10.zip -> 14_miniapp_cart.png`（390×844）。

3. **修改文件清单**：`miniapp-store/src/pages/cart/index.vue`。

4. **按钮操作清单**：跳转总部配货单、批量删除所选、单行勾选/全选（缺货项禁选）、步进器调量、单行直显“删除”、去结算。

5. **API 对接情况**：`GET/PUT/DELETE /api/v1/miniapp/cart*` + WebSocket 版本号同步。

6. **权限校验情况**：强制 `StoreIsolationMiddleware('MINIAPP')` 隔离门店购物车，绝不跨店串货。

7. **业务流程测试情况**：小程序编译通过；实库并发修改与结算 **`待验证`**。

### 15 个人中心（`15_miniapp_mine.png`）

1. **原始页面问题**：待付款/待发货/待收货缺少实时订单角标计数；退换货售后入口与运费补偿混在一条菜单中，缺少独立售后申请入口。

2. **修改后截图**：`b2bmall_15_core_screenshots_v10.zip -> 15_miniapp_mine.png`（390×844）。

3. **修改文件清单**：`miniapp-store/src/pages/mine/index.vue`。

4. **按钮操作清单**：全部订单及 4 状态订单快捷入口（含真实接口角标）、总部配货清单、购物车、扫码查件签收、手动运单查询、独立“退换货与售后申请”入口、运费补偿、采购对账单、收货地址管理、门店资质资料、退出登录。

5. **API 对接情况**：`GET /api/v1/miniapp/store/profile`、`GET /api/v1/miniapp/orders`（按状态统计角标）、`GET /api/v1/miniapp/after-sales`（统计处理中售后数）。

6. **权限校验情况**：JWT `store_id` 强隔离，未审核门店清晰展示资质审核状态与价格权限说明。

7. **业务流程测试情况**：小程序编译通过；微信真机登录/支付/扫码实测 **`待验证`**。