-- ==============================================================================
-- B2B 供应链门店订货商城 — 003 统一细粒度 RBAC 权限码、H5 岗位角色与审计字段迁移
-- MySQL 8 安全幂等实现：通过 information_schema.COLUMNS 判断字段存在性后再执行 ALTER TABLE
-- ==============================================================================

-- 1. 审计日志表补齐变更前后快照与执行结果字段（兼容全新库、V14.4/V14.5 及重复执行）
SET @col_before_data = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'operation_logs' AND COLUMN_NAME = 'before_data'
);
SET @sql_before_data = IF(
  @col_before_data = 0,
  "ALTER TABLE `operation_logs` ADD COLUMN `before_data` MEDIUMTEXT NULL COMMENT '操作前数据快照（脱敏）' AFTER `request_params`",
  'SELECT 1'
);
PREPARE stmt_before_data FROM @sql_before_data;
EXECUTE stmt_before_data;
DEALLOCATE PREPARE stmt_before_data;

SET @col_after_data = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'operation_logs' AND COLUMN_NAME = 'after_data'
);
SET @sql_after_data = IF(
  @col_after_data = 0,
  "ALTER TABLE `operation_logs` ADD COLUMN `after_data` MEDIUMTEXT NULL COMMENT '操作后数据快照（脱敏）' AFTER `before_data`",
  'SELECT 1'
);
PREPARE stmt_after_data FROM @sql_after_data;
EXECUTE stmt_after_data;
DEALLOCATE PREPARE stmt_after_data;

SET @col_result_status = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'operation_logs' AND COLUMN_NAME = 'result_status'
);
SET @sql_result_status = IF(
  @col_result_status = 0,
  "ALTER TABLE `operation_logs` ADD COLUMN `result_status` VARCHAR(16) NOT NULL DEFAULT 'SUCCESS' COMMENT '操作结果 SUCCESS/FAILED' AFTER `ip`",
  'SELECT 1'
);
PREPARE stmt_result_status FROM @sql_result_status;
EXECUTE stmt_result_status;
DEALLOCATE PREPARE stmt_result_status;

SET @col_response_code = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'operation_logs' AND COLUMN_NAME = 'response_code'
);
SET @sql_response_code = IF(
  @col_response_code = 0,
  "ALTER TABLE `operation_logs` ADD COLUMN `response_code` INT NOT NULL DEFAULT 0 COMMENT 'HTTP/业务响应码' AFTER `result_status`",
  'SELECT 1'
);
PREPARE stmt_response_code FROM @sql_response_code;
EXECUTE stmt_response_code;
DEALLOCATE PREPARE stmt_response_code;

-- 2. 补充 H5 总部配货三大岗位角色（配货员 / 配货主管 / 总部管理员）
INSERT IGNORE INTO `roles` (`code`, `name`, `description`, `status`, `created_at`, `updated_at`) VALUES
('HQ_PICKER', '总部配货员', '负责授权门店的选品、配货车编辑、数量调整与日常配货发布，不可越权访问未授权门店', 1, NOW(), NOW()),
('HQ_PICKING_SUPERVISOR', '总部配货主管', '具备配货员全部权限，并可执行配货撤回、缺货替换、门店订单/售后与采购统计查看', 1, NOW(), NOW()),
('HQ_ADMIN', '总部运营管理员', '具备全平台运营管理与 H5 全部配货权限（不含超管账号删除与核心密钥销毁）', 1, NOW(), NOW());

-- 2.5 补齐 permissions.module 业务模块分组字段（兼容 001_init_schema.sql 全新库与历史库）
SET @col_perm_module = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'permissions' AND COLUMN_NAME = 'module'
);
SET @sql_perm_module = IF(
  @col_perm_module = 0,
  "ALTER TABLE `permissions` ADD COLUMN `module` VARCHAR(32) NOT NULL DEFAULT '' COMMENT '所属业务模块分组' AFTER `type`",
  'SELECT 1'
);
PREPARE stmt_perm_module FROM @sql_perm_module;
EXECUTE stmt_perm_module;
DEALLOCATE PREPARE stmt_perm_module;

-- 3. 统一细粒度 RBAC 权限编码体系（PC 后台 + H5 总部配货端）
INSERT IGNORE INTO `permissions` (`parent_id`, `code`, `name`, `type`, `module`, `sort`, `status`, `created_at`, `updated_at`) VALUES
-- 工作台
(0, 'dashboard', '工作台访问', 'MENU', 'dashboard', 10, 1, NOW(), NOW()),

-- 门店管理
(0, 'store:list', '门店列表查询', 'API', 'store', 100, 1, NOW(), NOW()),
(0, 'store:view', '门店详情查看', 'API', 'store', 101, 1, NOW(), NOW()),
(0, 'store:create', '门店新增', 'API', 'store', 102, 1, NOW(), NOW()),
(0, 'store:update', '门店编辑', 'API', 'store', 103, 1, NOW(), NOW()),
(0, 'store:edit', '门店编辑(兼容)', 'API', 'store', 104, 1, NOW(), NOW()),
(0, 'store:delete', '门店受限删除/归档', 'API', 'store', 105, 1, NOW(), NOW()),
(0, 'store:audit', '门店入驻审核', 'API', 'store', 106, 1, NOW(), NOW()),
(0, 'store:toggle', '门店启用/停用', 'API', 'store', 107, 1, NOW(), NOW()),
(0, 'store:level', '门店等级管理', 'API', 'store', 108, 1, NOW(), NOW()),
(0, 'store:export', '门店数据导出', 'API', 'store', 109, 1, NOW(), NOW()),

-- 商品与分类/SKU/价格
(0, 'product:list', '商品列表查询', 'API', 'product', 200, 1, NOW(), NOW()),
(0, 'product:view', '商品详情查看', 'API', 'product', 201, 1, NOW(), NOW()),
(0, 'product:create', '商品新增', 'API', 'product', 202, 1, NOW(), NOW()),
(0, 'product:update', '商品编辑', 'API', 'product', 203, 1, NOW(), NOW()),
(0, 'product:write', '商品写入(兼容)', 'API', 'product', 204, 1, NOW(), NOW()),
(0, 'product:delete', '商品受限删除', 'API', 'product', 205, 1, NOW(), NOW()),
(0, 'product:publish', '商品上下架', 'API', 'product', 206, 1, NOW(), NOW()),
(0, 'product:export', '商品数据导出', 'API', 'product', 207, 1, NOW(), NOW()),
(0, 'product:category', '商品分类管理', 'API', 'product', 208, 1, NOW(), NOW()),
(0, 'product:agreement_price', '门店协议价管理', 'API', 'product', 209, 1, NOW(), NOW()),

-- 库存管理
(0, 'inventory:list', '库存列表查询', 'API', 'inventory', 300, 1, NOW(), NOW()),
(0, 'inventory:view', '库存详情查看', 'API', 'inventory', 301, 1, NOW(), NOW()),
(0, 'inventory:adjust', '库存手工调账', 'API', 'inventory', 302, 1, NOW(), NOW()),
(0, 'inventory:sync', 'ERP库存全量同步', 'API', 'inventory', 303, 1, NOW(), NOW()),
(0, 'inventory:logs', '库存变动流水', 'API', 'inventory', 304, 1, NOW(), NOW()),
(0, 'stock:list', '库存查询(兼容)', 'API', 'inventory', 305, 1, NOW(), NOW()),
(0, 'stock:reconcile', '库存调账(兼容)', 'API', 'inventory', 306, 1, NOW(), NOW()),
(0, 'stock:logs', '库存流水(兼容)', 'API', 'inventory', 307, 1, NOW(), NOW()),
(0, 'stock:warehouse', '仓库管理', 'API', 'inventory', 308, 1, NOW(), NOW()),
(0, 'stock:dispatch_calendar', '截单发货日历', 'API', 'inventory', 309, 1, NOW(), NOW()),

-- 配货管理
(0, 'picking:list', '配货清单列表', 'API', 'picking', 400, 1, NOW(), NOW()),
(0, 'picking:view', '配货清单详情', 'API', 'picking', 401, 1, NOW(), NOW()),
(0, 'picking:create', '配货清单创建', 'API', 'picking', 402, 1, NOW(), NOW()),
(0, 'picking:update', '配货清单编辑', 'API', 'picking', 403, 1, NOW(), NOW()),
(0, 'picking:delete', '配货清单取消/作废', 'API', 'picking', 404, 1, NOW(), NOW()),
(0, 'picking:publish', '配货清单发布', 'API', 'picking', 405, 1, NOW(), NOW()),
(0, 'picking:withdraw', '配货清单撤回', 'API', 'picking', 406, 1, NOW(), NOW()),
(0, 'picking:replace', '配货缺货替换', 'API', 'picking', 407, 1, NOW(), NOW()),
(0, 'picking:export', '配货清单导出', 'API', 'picking', 408, 1, NOW(), NOW()),

-- 订单与物流
(0, 'order:list', '订单列表查询', 'API', 'order', 500, 1, NOW(), NOW()),
(0, 'order:view', '订单详情查看', 'API', 'order', 501, 1, NOW(), NOW()),
(0, 'order:remark', '订单备注维护', 'API', 'order', 502, 1, NOW(), NOW()),
(0, 'order:cancel', '未付订单取消', 'API', 'order', 503, 1, NOW(), NOW()),
(0, 'order:ship', '订单发货/补录物流', 'API', 'order', 504, 1, NOW(), NOW()),
(0, 'order:export', '订单数据导出', 'API', 'order', 505, 1, NOW(), NOW()),
(0, 'order:erp_retry', '订单ERP推单重试', 'API', 'order', 506, 1, NOW(), NOW()),

-- 售后、退款与运费补偿
(0, 'aftersale:list', '售后列表查询', 'API', 'aftersale', 600, 1, NOW(), NOW()),
(0, 'aftersale:view', '售后详情查看', 'API', 'aftersale', 601, 1, NOW(), NOW()),
(0, 'aftersale:audit', '售后审核通过', 'API', 'aftersale', 602, 1, NOW(), NOW()),
(0, 'aftersale:reject', '售后审核驳回', 'API', 'aftersale', 603, 1, NOW(), NOW()),
(0, 'aftersale:receive', '售后退货签收', 'API', 'aftersale', 604, 1, NOW(), NOW()),
(0, 'aftersale:warehouse_receive', '退货入库确认(兼容)', 'API', 'aftersale', 605, 1, NOW(), NOW()),
(0, 'aftersale:refund', '售后退款执行', 'API', 'aftersale', 606, 1, NOW(), NOW()),
(0, 'aftersale:freight_comp', '运费补偿审核', 'API', 'aftersale', 607, 1, NOW(), NOW()),
(0, 'aftersale:freight_payout', '运费补偿打款', 'API', 'aftersale', 608, 1, NOW(), NOW()),

-- 支付与财务报表
(0, 'payment:wechat', '微信支付配置查看', 'API', 'payment', 700, 1, NOW(), NOW()),
(0, 'payment:wechat:edit', '微信支付配置修改', 'API', 'payment', 701, 1, NOW(), NOW()),
(0, 'payment:wechat:cert', '微信支付证书上传', 'API', 'payment', 702, 1, NOW(), NOW()),
(0, 'payment:wechat:test', '微信支付配置自检', 'API', 'payment', 703, 1, NOW(), NOW()),
(0, 'finance:payments', '支付流水查看', 'API', 'finance', 704, 1, NOW(), NOW()),
(0, 'finance:refunds', '退款流水查看', 'API', 'finance', 705, 1, NOW(), NOW()),
(0, 'finance:reports', '财务经营报表', 'API', 'finance', 706, 1, NOW(), NOW()),

-- ERP 集成中心
(0, 'erp:orders', 'ERP订单同步与重试', 'API', 'erp', 800, 1, NOW(), NOW()),
(0, 'erp:mappings', 'ERP编码映射配置', 'API', 'erp', 801, 1, NOW(), NOW()),
(0, 'erp:logs', 'ERP调用日志与告警', 'API', 'erp', 802, 1, NOW(), NOW()),
(0, 'erp:aftersale_retry', 'ERP售后同步重试', 'API', 'erp', 803, 1, NOW(), NOW()),

-- 系统管理与权限审计
(0, 'system:admins', '管理员账号管理', 'API', 'system', 900, 1, NOW(), NOW()),
(0, 'system:roles', '角色与权限配置', 'API', 'system', 901, 1, NOW(), NOW()),
(0, 'system:logs', '操作审计日志', 'API', 'system', 902, 1, NOW(), NOW()),
(0, 'system:configs', '系统动态配置', 'API', 'system', 903, 1, NOW(), NOW()),

-- H5 总部配货岗位权限
(0, 'h5:store:view', 'H5授权门店查看与切换', 'API', 'h5_picking', 1000, 1, NOW(), NOW()),
(0, 'h5:product:view', 'H5商品浏览与选品', 'API', 'h5_picking', 1001, 1, NOW(), NOW()),
(0, 'h5:cart:edit', 'H5配货车加购/改量/移除', 'API', 'h5_picking', 1002, 1, NOW(), NOW()),
(0, 'h5:picking:publish', 'H5配货清单发布', 'API', 'h5_picking', 1003, 1, NOW(), NOW()),
(0, 'h5:picking:withdraw', 'H5配货清单撤回', 'API', 'h5_picking', 1004, 1, NOW(), NOW()),
(0, 'h5:picking:replace', 'H5缺货商品替换', 'API', 'h5_picking', 1005, 1, NOW(), NOW()),
(0, 'h5:picking:history', 'H5配货历史查看', 'API', 'h5_picking', 1006, 1, NOW(), NOW()),
(0, 'h5:order:view', 'H5门店订单查看', 'API', 'h5_picking', 1007, 1, NOW(), NOW()),
(0, 'h5:aftersale:view', 'H5门店售后查看', 'API', 'h5_picking', 1008, 1, NOW(), NOW()),
(0, 'h5:stats:view', 'H5门店采购统计查看', 'API', 'h5_picking', 1009, 1, NOW(), NOW());

-- 4. 绑定各岗位角色默认权限（INSERT IGNORE 幂等）
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r CROSS JOIN `permissions` p WHERE r.code IN ('SUPER_ADMIN', 'HQ_ADMIN');

INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
  ON p.code IN ('h5:store:view', 'h5:product:view', 'h5:cart:edit', 'h5:picking:publish', 'h5:picking:history', 'picking:list', 'picking:view', 'picking:create', 'picking:update', 'picking:publish')
WHERE r.code = 'HQ_PICKER';

INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
  ON p.code IN ('h5:store:view', 'h5:product:view', 'h5:cart:edit', 'h5:picking:publish', 'h5:picking:withdraw', 'h5:picking:replace', 'h5:picking:history', 'h5:order:view', 'h5:aftersale:view', 'h5:stats:view', 'picking:list', 'picking:view', 'picking:create', 'picking:update', 'picking:publish', 'picking:withdraw', 'picking:replace', 'order:list', 'order:view', 'aftersale:list', 'aftersale:view')
WHERE r.code = 'HQ_PICKING_SUPERVISOR';
