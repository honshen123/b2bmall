-- =====================================================================
-- B2B 供应链商城 V14.6 多包裹明细关联、待核实状态与幂等唯一约束增量迁移（005）
-- 基于 information_schema.COLUMNS / information_schema.STATISTICS 条件执行，100% 可重复安全迁移
-- =====================================================================

-- 1. orders 增加出库明细待核实状态字段（缺失明细时进入 PENDING_VERIFY，严禁推进 SHIPPED）
SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'outbound_verify_status');
SET @s = IF(@c = 0, "ALTER TABLE `orders` ADD COLUMN `outbound_verify_status` VARCHAR(24) NOT NULL DEFAULT 'NONE' COMMENT '出库核实状态: NONE|PENDING_VERIFY|VERIFIED' AFTER `fulfillment_type`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. order_shipment_batches 增加核实状态字段
SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_shipment_batches' AND COLUMN_NAME = 'verify_status');
SET @s = IF(@c = 0, "ALTER TABLE `order_shipment_batches` ADD COLUMN `verify_status` VARCHAR(24) NOT NULL DEFAULT 'VERIFIED' COMMENT '批次核实状态: PENDING_VERIFY|VERIFIED' AFTER `batch_status`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. order_packages 增加稳定 ERP 包裹唯一标识与唯一索引 uk_batch_erp_pkg
SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_packages' AND COLUMN_NAME = 'erp_package_id');
SET @s = IF(@c = 0, "ALTER TABLE `order_packages` ADD COLUMN `erp_package_id` VARCHAR(64) DEFAULT NULL COMMENT 'ERP包裹唯一标识' AFTER `shipment_batch_id`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_packages' AND INDEX_NAME = 'uk_batch_erp_pkg');
SET @s = IF(@idx = 0, "ALTER TABLE `order_packages` ADD UNIQUE KEY `uk_batch_erp_pkg` (`shipment_batch_id`, `erp_package_id`)", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4. order_package_items 增加 ERP 出库明细唯一标识
SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_package_items' AND COLUMN_NAME = 'erp_out_item_id');
SET @s = IF(@c = 0, "ALTER TABLE `order_package_items` ADD COLUMN `erp_out_item_id` VARCHAR(64) DEFAULT NULL COMMENT 'ERP出库明细唯一标识(ioi_id/oi_id)' AFTER `order_item_id`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;
