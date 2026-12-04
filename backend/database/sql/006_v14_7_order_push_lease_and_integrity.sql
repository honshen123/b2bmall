-- =====================================================================
-- B2B 供应链商城 V14.7 订单推送租约状态机、数据库最终幂等约束与多包裹明细唯一约束迁移（006）
-- 基于 information_schema.COLUMNS / information_schema.STATISTICS 条件执行，100% 幂等兼容 MySQL 8
-- 注意：历史迁移 004/005 保持只读不变，所有 V14.7 结构增量全部通过本高版本迁移落地
-- =====================================================================

-- 1. erp_sync_tasks 补充 RUNNING 并发租约保护与乐观锁字段
SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'erp_sync_tasks' AND COLUMN_NAME = 'lease_owner');
SET @s = IF(@c = 0, "ALTER TABLE `erp_sync_tasks` ADD COLUMN `lease_owner` VARCHAR(64) DEFAULT NULL COMMENT '当前持有RUNNING租约的Worker标识' AFTER `task_status`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'erp_sync_tasks' AND COLUMN_NAME = 'lease_token');
SET @s = IF(@c = 0, "ALTER TABLE `erp_sync_tasks` ADD COLUMN `lease_token` VARCHAR(64) DEFAULT NULL COMMENT '当前执行租约随机Token(防过期Worker覆盖写入)' AFTER `lease_owner`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'erp_sync_tasks' AND COLUMN_NAME = 'lease_expires_at');
SET @s = IF(@c = 0, "ALTER TABLE `erp_sync_tasks` ADD COLUMN `lease_expires_at` DATETIME DEFAULT NULL COMMENT 'RUNNING状态租约过期时间' AFTER `lease_token`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'erp_sync_tasks' AND COLUMN_NAME = 'running_started_at');
SET @s = IF(@c = 0, "ALTER TABLE `erp_sync_tasks` ADD COLUMN `running_started_at` DATETIME DEFAULT NULL COMMENT '最近一次进入RUNNING状态时间' AFTER `lease_expires_at`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'erp_sync_tasks' AND COLUMN_NAME = 'version');
SET @s = IF(@c = 0, "ALTER TABLE `erp_sync_tasks` ADD COLUMN `version` INT UNSIGNED NOT NULL DEFAULT 1 COMMENT '任务状态机乐观锁版本号' AFTER `running_started_at`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. erp_sync_tasks 数据库最终幂等唯一约束：同一环境+任务类型+业务ID 仅允许存在一条任务记录
SET @idx = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'erp_sync_tasks' AND INDEX_NAME = 'uk_env_type_biz');
SET @s = IF(@idx = 0, "ALTER TABLE `erp_sync_tasks` ADD UNIQUE KEY `uk_env_type_biz` (`env`, `task_type`, `biz_id`)", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'erp_sync_tasks' AND INDEX_NAME = 'idx_status_lease');
SET @s = IF(@idx = 0, "ALTER TABLE `erp_sync_tasks` ADD KEY `idx_status_lease` (`task_status`, `lease_expires_at`)", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. order_package_items 补充 ERP 官方稳定出库明细 ID 唯一约束（NULL 允许重复，非空值严格防重）
SET @idx = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_package_items' AND INDEX_NAME = 'uk_batch_erp_out_item');
SET @s = IF(@idx = 0, "ALTER TABLE `order_package_items` ADD UNIQUE KEY `uk_batch_erp_out_item` (`shipment_batch_id`, `erp_out_item_id`)", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4. orders 补充 erp_order_id 检索索引，加速单号反查与幂等校验
SET @idx = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND INDEX_NAME = 'idx_erp_order_id');
SET @s = IF(@idx = 0, "ALTER TABLE `orders` ADD KEY `idx_erp_order_id` (`erp_order_id`)", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;
