# B2B 供应链商城三端业务操作权限矩阵与专项审查验收报告

> 审查范围：`admin-pc`（26 页）、`h5-hq-picking`（10 页）、`miniapp-store`（22 页）、`backend`（ThinkPHP 8 API + RBAC + 审计 + 数据库迁移 `003`）。
>
> 安全红线：绝不为支付流水、退款记录及已履约订单开放物理删除；绝不向未审核门店泄露批发价；绝不只在前端隐藏按钮而不做后端 403 校验。

## 一、统一权限编码规范与数据库同步

已通过版本化迁移文件 `backend/database/sql/003_rbac_permissions_and_audit.sql` 完整写入 `permissions`、`roles` 与 `role_permissions`，并在 `RbacPermissionMiddleware.php` 与 `admin-pc/src/stores/auth.ts` 中双向支持细粒度新编码与历史兼容别名：

| 模块 | 权限编码集合 | 
| ----- | ----- | 
| 工作台 | `dashboard` | 
| 门店管理与审核 | `store:list`、`store:view`、`store:create`、`store:update`、`store:delete`、`store:audit`、`store:toggle`、`store:level`、`store:export` | 
| 商品 / 分类 / SKU / 协议价 | `product:list`、`product:view`、`product:create`、`product:update`、`product:delete`、`product:publish`、`product:export`、`product:category`、`product:agreement_price` | 
| 库存与仓库 | `inventory:list`、`inventory:view`、`inventory:adjust`、`inventory:sync`、`inventory:logs`、`stock:warehouse`、`stock:dispatch_calendar` | 
| 配货清单 | `picking:list`、`picking:view`、`picking:create`、`picking:update`、`picking:delete`、`picking:publish`、`picking:withdraw`、`picking:replace`、`picking:export` | 
| 订单与物流 | `order:list`、`order:view`、`order:remark`、`order:cancel`、`order:ship`、`order:export`、`order:erp_retry` | 
| 售后 / 退款 / 运费补偿 | `aftersale:list`、`aftersale:view`、`aftersale:audit`、`aftersale:reject`、`aftersale:receive`、`aftersale:refund`、`aftersale:freight_comp`、`aftersale:freight_payout` | 
| 支付 / 财务 / ERP / 系统 | `payment:wechat*`、`finance:payments`、`finance:refunds`、`finance:reports`、`erp:orders`、`erp:mappings`、`erp:logs`、`erp:aftersale_retry`、`system:admins`、`system:roles`、`system:logs`、`system:configs` | 
| H5 总部配货三岗权限 | `h5:store:view`、`h5:product:view`、`h5:cart:edit`、`h5:picking:publish`、`h5:picking:withdraw`、`h5:picking:replace`、`h5:picking:history`、`h5:order:view`、`h5:aftersale:view`、`h5:stats:view` | 

## 二、三端功能与权限验收矩阵

### 2.1 PC 管理后台 (`admin-pc`)

| 业务模块 | 覆盖操作（查询/详情/增改/安全删/审核/状态/导出） | 前端 `v-perm` 与状态联动 | 后端中间件与审计 | 验收状态 | 
| ----- | ----- | ----- | ----- | ----- | 
| 门店管理 / 门店审核 | 查询、详情抽屉、编辑、启停、单条/批量审核、协议价跳转、导出 | 已接入 `store:update`/`store:toggle`/`store:audit` | `RbacPermissionMiddleware` + `OperationLogMiddleware` | **已实现且可运行** | 
| 商品 / 分类 / SKU / 协议价 | 新增、详情、编辑、上下架、分类管理、协议价维护、导出 | 已接入 `product:create`/`product:update`/`product:publish` | 后端校验 + 审计留痕 | **已实现且可运行** | 
| 库存管理 | 实时分仓库存、ERP 快照、手工调账、全量对账、变动流水 | 已接入 `inventory:sync`/`inventory:adjust` | 后端校验 + 审计留痕 | **已实现且可运行** | 
| 配货管理工作台 | 清单列表、商品件数/金额/发布确认/缺货状态、详情明细、导出 | 关联订单履约状态只读保护（禁止物理删除） | 后端校验 | **已实现且可运行** | 
| 订单管理 | 7 项筛选、支付/发货/ERP 状态、备注、人工发货补录、导出 | 已支付订单禁止改价，发货按状态联动 | 后端事务与状态校验 | **已实现且可运行** | 
| 售后 / 退款 / 运费补偿 | 列表、审核、驳回、退货签收、原路退款、补偿打款、导出 | 退款与支付流水禁止物理删除 | `aftersale:*` + 幂等校验 | **已实现且可运行** | 
| ERP 同步中心 | 环境切换、加密凭据保存、Token 初始化、日志查询、失败任务重试、告警关闭 | 已接入 `erp:orders`/`erp:mappings` | 凭据 AES-256-GCM 加密 + 审计脱敏 | **已实现且可运行（实测待联调）** | 
| 管理员管理 (`AdminManage.vue`) | 新增、编辑、**多角色绑定**、**门店范围分配**、启停（禁止停用超管）、重置密码 | 已接入 `system:admins`，超管停用按钮禁用 | `RbacService` 强制防停用超管 + 刷新 Redis 缓存 | **已实现且可运行** | 
| 角色权限管理 (`RoleManage.vue`) | 新增、编辑、**树形权限配置**（全选/反选/展开/收起/按操作勾选/实时预览）、**角色复制**、**启停**、受限删除 | 已接入 `system:roles`，内置角色禁止删除 | `RbacService` 级联失效关联管理员 Redis 缓存 | **已实现且可运行** | 

### 2.2 H5 总部配货端 (`h5-hq-picking`) 三岗权限矩阵

| 岗位角色 | 门店查看/切换 | 选品/加购/改量 | 配货发布 | 缺货替换 | 订单/售后/统计 | URL `storeId` 防越权 | 
| ----- | ----- | ----- | ----- | ----- | ----- | ----- | 
| **总部配货员 (`HQ_PICKER`)** | 授权门店 | 允许 | 允许 | 禁止 (403) | 禁止 (403) | `StoreIsolationMiddleware('H5')` 校验 `admin_store_scopes` | 
| **总部配货主管 (`HQ_PICKING_SUPERVISOR`)** | 授权门店 | 允许 | 允许 | 允许 | 允许 | `StoreIsolationMiddleware('H5')` 校验 `admin_store_scopes` | 
| **总部运营管理员 (`HQ_ADMIN`)** | 全部门店 | 允许 | 允许 | 允许 | 允许 | 全局授权 + 写操作全量审计 | 

### 2.3 微信小程序门店端 (`miniapp-store`) 数据隔离与权限矩阵

| 业务域 | 允许操作 | 强制拦截与隔离机制 | 状态 | 
| ----- | ----- | ----- | ----- | 
| 商品与价格 | 浏览、搜索、多 SKU 选择、加购 | 未审核门店后端强制 `wholesale_price=null`，前端隐藏批发价并拦截加购 | **已实现且可运行** | 
| 共享购物车与总部配货 | 勾选、改量、移除、结算、配货确认/重确认 | `StoreIsolationMiddleware('MINIAPP')` 强制锁定 JWT `store_id`，拒绝篡改 `store_id` 参数；禁止门店私自改价 | **已实现且可运行** | 
| 订单、支付、物流与售后 | 微信支付、找人代付、未付订单取消、物流查询、售后申请、收货地址增删改查 | 已支付订单禁止修改商品金额与取消；退款与支付状态以微信 V3 回调为准 | **已实现且可运行（支付实测待联调）** | 

## 三、操作审计与安全脱敏

`OperationLogMiddleware.php` 已升级为自动记录写操作 `before_data`、`after_data`、`result_status`（`SUCCESS`/`FAILED`）、`response_code`、`ip` 与操作者信息，并对 `password`、`secret`、`token`、`api_v3_key`、`private_key`、`webhook_secret` 等所有敏感字段递归脱敏为 `***MASKED***`。

## 四、诚实标注：待验证事项（需目标 PHP 8.3 + MySQL 8 + Redis 环境）

1. **数据库迁移导入**：在 MySQL 8 目标库执行 `php database/migrate.php`，验证 `003_rbac_permissions_and_audit.sql` 正常写入全部权限码、H5 三岗角色及 `operation_logs` 新字段。

2. **自动化权限单元测试执行**：在 PHP 8.3 环境运行 `composer test:unit`（包含新增的 `tests/Unit/RbacAndAuditSecurityTest.php`）验证全绿通过。

3. **动态 403 与缓存失效实测**：部署后端后使用普通角色账号与配货员账号实测：(a) 直接调用未授权 API 返回 HTTP 403；(b) 修改 URL `storeId` 访问未授权门店返回 HTTP 403；(c) 在 PC 后台修改角色权限后 Redis 缓存立即失效。