-- =====================================================================
-- B2B 供应链商城 V14.5 数据库结构与幂等唯一约束增量迁移
-- 覆盖：
-- 1. orders 补充 fulfillment_type、first_shipped_at、all_shipped_at
-- 2. order_items 补充稳定外部明细关联 outer_oi_id 及快照字段与唯一索引
-- 3. order_shipment_batches / order_packages / order_package_items 补充并发幂等唯一约束
-- 4. sku_stocks 补充 safety_stock、erp_last_ts、erp_last_modified（消除不存在的 warehouse_stocks 表引用并支持库存快照防旧覆盖）
-- =====================================================================

-- 1. orders 履约类型与发货时间节点
ALTER TABLE `orders`
  ADD COLUMN `fulfillment_type` VARCHAR(24) NOT NULL DEFAULT 'LOGISTICS' COMMENT '履约方式: LOGISTICS|SELF_PICKUP|NO_LOGISTICS' AFTER `ship_status`,
  ADD COLUMN `first_shipped_at` DATETIME DEFAULT NULL COMMENT '首次出库发货时间' AFTER `shipped_at`,
  ADD COLUMN `all_shipped_at` DATETIME DEFAULT NULL COMMENT '整单发货完成时间' AFTER `first_shipped_at`;

-- 2. order_items 稳定外部明细关联 ID 与下单快照字段
ALTER TABLE `order_items`
  ADD COLUMN `outer_oi_id` VARCHAR(64) DEFAULT NULL COMMENT '商城稳定外部订单明细关联ID(推聚水潭与回传绑定)' AFTER `order_id`,
  ADD COLUMN `assigned_warehouse_id` BIGINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '分配发货仓库ID' AFTER `store_id`,
  ADD COLUMN `barcode` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '商品条码快照' AFTER `erp_sku_id`,
  ADD COLUMN `sku_image` VARCHAR(512) DEFAULT NULL COMMENT 'SKU图片快照' AFTER `spec_name`,
  ADD COLUMN `retail_price_snapshot` DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT '零售指导价快照' AFTER `unit_price`,
  ADD COLUMN `price_source` VARCHAR(32) NOT NULL DEFAULT 'STORE_PRICE' COMMENT '价格来源快照' AFTER `retail_price_snapshot`,
  ADD COLUMN `subtotal_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT '明细行小计' AFTER `qty`,
  ADD UNIQUE KEY `uk_order_outer_oi` (`order_id`, `outer_oi_id`);

-- 3. 履约批次、包裹与包裹明细并发幂等唯一索引
ALTER TABLE `order_shipment_batches`
  ADD COLUMN `fulfillment_type` VARCHAR(24) NOT NULL DEFAULT 'LOGISTICS' COMMENT 'LOGISTICS|SELF_PICKUP|NO_LOGISTICS' AFTER `warehouse_id`,
  ADD UNIQUE KEY `uk_order_erp_io` (`order_id`, `erp_io_id`);

ALTER TABLE `order_packages`
  ADD UNIQUE KEY `uk_batch_tracking` (`shipment_batch_id`, `tracking_no`);

ALTER TABLE `order_package_items`
  ADD UNIQUE KEY `uk_pkg_order_item` (`package_id`, `order_item_id`);

-- 4. sku_stocks 统一安全库存阈值与 ERP 快照单调版本保护字段
ALTER TABLE `sku_stocks`
  ADD COLUMN `safety_stock` INT NOT NULL DEFAULT 0 COMMENT '安全库存预警阈值' AFTER `erp_stock_qty`,
  ADD COLUMN `erp_last_ts` BIGINT NOT NULL DEFAULT 0 COMMENT 'ERP最新库存快照时间戳(防旧快照覆盖)' AFTER `erp_synced_at`,
  ADD COLUMN `erp_last_modified` VARCHAR(32) DEFAULT NULL COMMENT 'ERP最新库存变更时间' AFTER `erp_last_ts`;
