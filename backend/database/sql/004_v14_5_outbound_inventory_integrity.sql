-- =====================================================================
-- B2B 供应链商城 V14.5/V14.6 安全幂等数据库迁移（004）
-- 全面使用 information_schema.COLUMNS / information_schema.STATISTICS 条件校验，
-- 兼容全新数据库、V14.4 升级、V14.5 部分迁移恢复及重复执行
-- =====================================================================

-- 1. orders: fulfillment_type, first_shipped_at, all_shipped_at
SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'fulfillment_type');
SET @s = IF(@c = 0, "ALTER TABLE `orders` ADD COLUMN `fulfillment_type` VARCHAR(24) NOT NULL DEFAULT 'LOGISTICS' COMMENT '履约方式: LOGISTICS|SELF_PICKUP|NO_LOGISTICS' AFTER `ship_status`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'first_shipped_at');
SET @s = IF(@c = 0, "ALTER TABLE `orders` ADD COLUMN `first_shipped_at` DATETIME DEFAULT NULL COMMENT '首次出库发货时间' AFTER `shipped_at`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'all_shipped_at');
SET @s = IF(@c = 0, "ALTER TABLE `orders` ADD COLUMN `all_shipped_at` DATETIME DEFAULT NULL COMMENT '整单发货完成时间' AFTER `first_shipped_at`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. order_items: outer_oi_id 及快照字段与唯一索引 uk_order_outer_oi
SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'outer_oi_id');
SET @s = IF(@c = 0, "ALTER TABLE `order_items` ADD COLUMN `outer_oi_id` VARCHAR(64) DEFAULT NULL COMMENT '商城稳定外部订单明细关联ID(推聚水潭与回传绑定)' AFTER `order_id`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'assigned_warehouse_id');
SET @s = IF(@c = 0, "ALTER TABLE `order_items` ADD COLUMN `assigned_warehouse_id` BIGINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '分配发货仓库ID' AFTER `store_id`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'barcode');
SET @s = IF(@c = 0, "ALTER TABLE `order_items` ADD COLUMN `barcode` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '商品条码快照' AFTER `erp_sku_id`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'sku_image');
SET @s = IF(@c = 0, "ALTER TABLE `order_items` ADD COLUMN `sku_image` VARCHAR(512) DEFAULT NULL COMMENT 'SKU图片快照' AFTER `spec_name`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'retail_price_snapshot');
SET @s = IF(@c = 0, "ALTER TABLE `order_items` ADD COLUMN `retail_price_snapshot` DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT '零售指导价快照' AFTER `unit_price`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'price_source');
SET @s = IF(@c = 0, "ALTER TABLE `order_items` ADD COLUMN `price_source` VARCHAR(32) NOT NULL DEFAULT 'STORE_PRICE' COMMENT '价格来源快照' AFTER `retail_price_snapshot`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'subtotal_amount');
SET @s = IF(@c = 0, "ALTER TABLE `order_items` ADD COLUMN `subtotal_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT '明细行小计' AFTER `qty`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items' AND INDEX_NAME = 'uk_order_outer_oi');
SET @s = IF(@idx = 0, "ALTER TABLE `order_items` ADD UNIQUE KEY `uk_order_outer_oi` (`order_id`, `outer_oi_id`)", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. 履约批次、包裹与包裹明细并发幂等唯一索引
SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_shipment_batches' AND COLUMN_NAME = 'fulfillment_type');
SET @s = IF(@c = 0, "ALTER TABLE `order_shipment_batches` ADD COLUMN `fulfillment_type` VARCHAR(24) NOT NULL DEFAULT 'LOGISTICS' COMMENT 'LOGISTICS|SELF_PICKUP|NO_LOGISTICS' AFTER `warehouse_id`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_shipment_batches' AND INDEX_NAME = 'uk_order_erp_io');
SET @s = IF(@idx = 0, "ALTER TABLE `order_shipment_batches` ADD UNIQUE KEY `uk_order_erp_io` (`order_id`, `erp_io_id`)", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_packages' AND INDEX_NAME = 'uk_batch_tracking');
SET @s = IF(@idx = 0, "ALTER TABLE `order_packages` ADD UNIQUE KEY `uk_batch_tracking` (`shipment_batch_id`, `tracking_no`)", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_package_items' AND INDEX_NAME = 'uk_pkg_order_item');
SET @s = IF(@idx = 0, "ALTER TABLE `order_package_items` ADD UNIQUE KEY `uk_pkg_order_item` (`package_id`, `order_item_id`)", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4. sku_stocks 统一安全库存阈值与 ERP 快照单调版本保护字段
SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sku_stocks' AND COLUMN_NAME = 'safety_stock');
SET @s = IF(@c = 0, "ALTER TABLE `sku_stocks` ADD COLUMN `safety_stock` INT NOT NULL DEFAULT 0 COMMENT '安全库存预警阈值' AFTER `erp_stock_qty`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sku_stocks' AND COLUMN_NAME = 'erp_last_ts');
SET @s = IF(@c = 0, "ALTER TABLE `sku_stocks` ADD COLUMN `erp_last_ts` BIGINT NOT NULL DEFAULT 0 COMMENT 'ERP最新库存快照时间戳(防旧快照覆盖)' AFTER `erp_synced_at`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sku_stocks' AND COLUMN_NAME = 'erp_last_modified');
SET @s = IF(@c = 0, "ALTER TABLE `sku_stocks` ADD COLUMN `erp_last_modified` VARCHAR(32) DEFAULT NULL COMMENT 'ERP最新库存变更时间' AFTER `erp_last_ts`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;
