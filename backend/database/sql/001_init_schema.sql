-- ============================================================================
-- B2B 供应链门店订货商城 — MySQL 8.0 完整初始化建表脚本 (62 张业务表 + 迁移记录表)
-- 字符集: utf8mb4 / 排序规则: utf8mb4_0900_ai_ci / 存储引擎: InnoDB
-- 依据 backend/app 全部 Db::name() 真实 SQL 查询反向核验生成
-- ============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS `schema_migrations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `version` VARCHAR(64) NOT NULL COMMENT '迁移版本号',
  `filename` VARCHAR(160) NOT NULL COMMENT '脚本文件名',
  `checksum` CHAR(64) NOT NULL COMMENT 'SHA-256 校验和',
  `executed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_version` (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='数据库版本迁移记录表';

-- 1. RBAC 权限与后台管理员体系 (6张)
CREATE TABLE IF NOT EXISTS `admins` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(64) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `real_name` VARCHAR(64) NOT NULL DEFAULT '',
  `mobile` VARCHAR(32) DEFAULT NULL,
  `department` VARCHAR(64) NOT NULL DEFAULT '',
  `is_super` TINYINT(1) NOT NULL DEFAULT 0,
  `data_scope` VARCHAR(32) NOT NULL DEFAULT 'ASSIGNED_STORES',
  `status` TINYINT(1) NOT NULL DEFAULT 1,
  `last_login_at` DATETIME DEFAULT NULL,
  `last_login_ip` VARCHAR(64) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_username` (`username`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='后台管理员与总部配货员表';

CREATE TABLE IF NOT EXISTS `roles` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(64) NOT NULL,
  `name` VARCHAR(64) NOT NULL,
  `description` VARCHAR(255) NOT NULL DEFAULT '',
  `status` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='角色表';

CREATE TABLE IF NOT EXISTS `permissions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `parent_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `code` VARCHAR(128) NOT NULL,
  `name` VARCHAR(64) NOT NULL,
  `type` VARCHAR(16) NOT NULL DEFAULT 'MENU',
  `path` VARCHAR(128) DEFAULT NULL,
  `sort` INT NOT NULL DEFAULT 0,
  `status` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`),
  KEY `idx_sort` (`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='菜单与按钮权限表';

CREATE TABLE IF NOT EXISTS `admin_roles` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_id` BIGINT UNSIGNED NOT NULL,
  `role_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_admin_role` (`admin_id`, `role_id`),
  KEY `idx_role_id` (`role_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='管理员角色关联表';

CREATE TABLE IF NOT EXISTS `role_permissions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `role_id` BIGINT UNSIGNED NOT NULL,
  `permission_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_role_perm` (`role_id`, `permission_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='角色权限关联表';

CREATE TABLE IF NOT EXISTS `admin_store_scopes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_id` BIGINT UNSIGNED NOT NULL,
  `store_id` BIGINT UNSIGNED NOT NULL,
  `can_picking` TINYINT(1) NOT NULL DEFAULT 1,
  `created_by` BIGINT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_admin_store` (`admin_id`, `store_id`),
  KEY `idx_store_id` (`store_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='总部员工可操作门店权限隔离表';

-- 2. 门店、会员与认证体系 (7张)
CREATE TABLE IF NOT EXISTS `store_levels` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(32) NOT NULL,
  `name` VARCHAR(64) NOT NULL,
  `discount_rate` DECIMAL(5,2) NOT NULL DEFAULT 100.00,
  `sort` INT NOT NULL DEFAULT 0,
  `status` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='门店会员等级表';

CREATE TABLE IF NOT EXISTS `warehouses` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(64) NOT NULL,
  `name` VARCHAR(100) NOT NULL,
  `province` VARCHAR(64) NOT NULL DEFAULT '',
  `city` VARCHAR(64) NOT NULL DEFAULT '',
  `address` VARCHAR(255) NOT NULL DEFAULT '',
  `erp_wms_co_id` VARCHAR(64) DEFAULT NULL COMMENT '聚水潭分仓编码 wms_co_id',
  `is_default` TINYINT(1) NOT NULL DEFAULT 0,
  `status` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`),
  KEY `idx_erp_wms` (`erp_wms_co_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='供应分仓表';

CREATE TABLE IF NOT EXISTS `stores` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `store_code` VARCHAR(64) NOT NULL,
  `name` VARCHAR(128) NOT NULL,
  `contact_name` VARCHAR(64) NOT NULL DEFAULT '',
  `contact_mobile` VARCHAR(32) NOT NULL DEFAULT '',
  `province` VARCHAR(64) NOT NULL DEFAULT '',
  `city` VARCHAR(64) NOT NULL DEFAULT '',
  `district` VARCHAR(64) NOT NULL DEFAULT '',
  `address` VARCHAR(255) NOT NULL DEFAULT '',
  `business_license_url` VARCHAR(512) DEFAULT NULL,
  `level_id` BIGINT UNSIGNED NOT NULL DEFAULT 1,
  `default_warehouse_id` BIGINT UNSIGNED NOT NULL DEFAULT 1,
  `settlement_mode` VARCHAR(32) NOT NULL DEFAULT 'PREPAID',
  `audit_status` VARCHAR(24) NOT NULL DEFAULT 'PENDING' COMMENT 'NOT_APPLIED|PENDING|APPROVED|REJECTED',
  `audit_remark` VARCHAR(255) DEFAULT NULL,
  `audited_by` BIGINT UNSIGNED DEFAULT NULL,
  `audited_at` DATETIME DEFAULT NULL,
  `can_view_wholesale` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '审核通过后置1开放批发价',
  `can_pay` TINYINT(1) NOT NULL DEFAULT 1,
  `status` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_store_code` (`store_code`),
  KEY `idx_audit_status` (`audit_status`),
  KEY `idx_warehouse` (`default_warehouse_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='合作门店主表';

CREATE TABLE IF NOT EXISTS `users` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `mobile` VARCHAR(32) NOT NULL COMMENT '唯一身份标识手机号',
  `nickname` VARCHAR(64) NOT NULL DEFAULT '',
  `real_name` VARCHAR(64) NOT NULL DEFAULT '',
  `avatar` VARCHAR(512) DEFAULT NULL,
  `store_id` BIGINT UNSIGNED DEFAULT NULL,
  `role_type` VARCHAR(32) NOT NULL DEFAULT 'STORE_OWNER',
  `status` TINYINT(1) NOT NULL DEFAULT 1,
  `last_login_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_mobile` (`mobile`),
  KEY `idx_store_id` (`store_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='门店用户表(手机号唯一标识)';

CREATE TABLE IF NOT EXISTS `user_wechat_binds` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `app_type` VARCHAR(24) NOT NULL DEFAULT 'MINIAPP',
  `appid` VARCHAR(64) NOT NULL DEFAULT '',
  `openid` VARCHAR(128) NOT NULL,
  `unionid` VARCHAR(128) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_app_openid` (`app_type`, `openid`),
  KEY `idx_user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='微信OpenID绑定表';

CREATE TABLE IF NOT EXISTS `store_apply_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `store_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED DEFAULT NULL,
  `apply_snapshot_json` JSON DEFAULT NULL,
  `audit_status` VARCHAR(24) NOT NULL DEFAULT 'PENDING',
  `audit_remark` VARCHAR(255) DEFAULT NULL,
  `audited_by` BIGINT UNSIGNED DEFAULT NULL,
  `audited_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_store_id` (`store_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='门店入驻申请与审核日志表';

CREATE TABLE IF NOT EXISTS `store_addresses` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `store_id` BIGINT UNSIGNED NOT NULL,
  `receiver_name` VARCHAR(64) NOT NULL,
  `receiver_mobile` VARCHAR(32) NOT NULL,
  `province` VARCHAR(64) NOT NULL DEFAULT '',
  `city` VARCHAR(64) NOT NULL DEFAULT '',
  `district` VARCHAR(64) NOT NULL DEFAULT '',
  `address` VARCHAR(255) NOT NULL,
  `is_default` TINYINT(1) NOT NULL DEFAULT 0,
  `status` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_store_default` (`store_id`, `is_default`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='门店收货地址表';

-- 3. 商品、分类、SKU、协议价与三桶库存体系 (9张)
CREATE TABLE IF NOT EXISTS `categories` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `parent_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `name` VARCHAR(64) NOT NULL,
  `icon_url` VARCHAR(512) DEFAULT NULL,
  `sort` INT NOT NULL DEFAULT 0,
  `status` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_parent_sort` (`parent_id`, `sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='商品分类表';

CREATE TABLE IF NOT EXISTS `products` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `category_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `spu_code` VARCHAR(64) NOT NULL,
  `name` VARCHAR(160) NOT NULL,
  `subtitle` VARCHAR(255) DEFAULT NULL,
  `main_image` VARCHAR(512) DEFAULT NULL,
  `gallery_json` JSON DEFAULT NULL,
  `detail_html` MEDIUMTEXT DEFAULT NULL,
  `unit` VARCHAR(24) NOT NULL DEFAULT '件',
  `retail_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `wholesale_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `cost_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `min_order_qty` INT NOT NULL DEFAULT 1,
  `order_step_qty` INT NOT NULL DEFAULT 1,
  `case_pack_qty` INT NOT NULL DEFAULT 1,
  `is_whole_case_only` TINYINT(1) NOT NULL DEFAULT 0,
  `sales_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `sort` INT NOT NULL DEFAULT 0,
  `status` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_spu_code` (`spu_code`),
  KEY `idx_cat_status` (`category_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='商品SPU主表';

CREATE TABLE IF NOT EXISTS `product_skus` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `product_id` BIGINT UNSIGNED NOT NULL,
  `sku_code` VARCHAR(64) NOT NULL,
  `name` VARCHAR(160) NOT NULL DEFAULT '',
  `spec_name` VARCHAR(160) NOT NULL DEFAULT '',
  `spec_json` JSON DEFAULT NULL,
  `barcode` VARCHAR(64) DEFAULT NULL,
  `image_url` VARCHAR(512) DEFAULT NULL,
  `retail_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `wholesale_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `cost_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `min_order_qty` INT NOT NULL DEFAULT 1,
  `order_step_qty` INT NOT NULL DEFAULT 1,
  `case_pack_qty` INT NOT NULL DEFAULT 1,
  `is_whole_case_only` TINYINT(1) NOT NULL DEFAULT 0,
  `stock_warn_qty` INT NOT NULL DEFAULT 10,
  `weight_gram` INT NOT NULL DEFAULT 0,
  `unit` VARCHAR(24) NOT NULL DEFAULT '件',
  `sort` INT NOT NULL DEFAULT 0,
  `status` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_sku_code` (`sku_code`),
  KEY `idx_product_id` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='商品SKU规格表';

CREATE TABLE IF NOT EXISTS `store_sku_prices` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `store_id` BIGINT UNSIGNED NOT NULL,
  `sku_id` BIGINT UNSIGNED NOT NULL,
  `agreement_no` VARCHAR(64) DEFAULT NULL,
  `agreement_price` DECIMAL(12,2) NOT NULL,
  `effective_start_at` DATETIME DEFAULT NULL,
  `effective_end_at` DATETIME DEFAULT NULL,
  `status` TINYINT(1) NOT NULL DEFAULT 1,
  `created_by` BIGINT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_store_sku` (`store_id`, `sku_id`),
  KEY `idx_sku_id` (`sku_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='门店专属协议价表';

CREATE TABLE IF NOT EXISTS `sku_stocks` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sku_id` BIGINT UNSIGNED NOT NULL,
  `warehouse_id` BIGINT UNSIGNED NOT NULL,
  `available_qty` INT NOT NULL DEFAULT 0 COMMENT '可售库存',
  `reserved_qty` INT NOT NULL DEFAULT 0 COMMENT '15分钟待支付预占库存',
  `confirmed_qty` INT NOT NULL DEFAULT 0 COMMENT '已付款待出库锁定库存',
  `erp_stock_qty` INT NOT NULL DEFAULT 0 COMMENT '最近一次聚水潭上报库存',
  `allow_oversell` TINYINT(1) NOT NULL DEFAULT 0,
  `version` INT UNSIGNED NOT NULL DEFAULT 1,
  `erp_synced_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_sku_warehouse` (`sku_id`, `warehouse_id`),
  KEY `idx_warehouse_avail` (`warehouse_id`, `available_qty`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='SKU分仓三桶库存表';

CREATE TABLE IF NOT EXISTS `stock_reservations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `order_no` VARCHAR(64) NOT NULL,
  `store_id` BIGINT UNSIGNED NOT NULL,
  `sku_id` BIGINT UNSIGNED NOT NULL,
  `warehouse_id` BIGINT UNSIGNED NOT NULL,
  `qty` INT NOT NULL,
  `status` VARCHAR(24) NOT NULL DEFAULT 'RESERVED' COMMENT 'RESERVED|CONFIRMED|RELEASED',
  `expire_at` DATETIME NOT NULL,
  `confirmed_at` DATETIME DEFAULT NULL,
  `released_at` DATETIME DEFAULT NULL,
  `release_reason` VARCHAR(128) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_order_id` (`order_id`),
  KEY `idx_status_expire` (`status`, `expire_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='订单库存预占记录表';

CREATE TABLE IF NOT EXISTS `stock_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sku_id` BIGINT UNSIGNED NOT NULL,
  `warehouse_id` BIGINT UNSIGNED NOT NULL,
  `biz_type` VARCHAR(32) NOT NULL,
  `biz_no` VARCHAR(64) NOT NULL DEFAULT '',
  `change_qty` INT NOT NULL,
  `before_available_qty` INT NOT NULL DEFAULT 0,
  `after_available_qty` INT NOT NULL DEFAULT 0,
  `before_reserved_qty` INT NOT NULL DEFAULT 0,
  `after_reserved_qty` INT NOT NULL DEFAULT 0,
  `before_confirmed_qty` INT NOT NULL DEFAULT 0,
  `after_confirmed_qty` INT NOT NULL DEFAULT 0,
  `operator_type` VARCHAR(24) NOT NULL DEFAULT 'SYSTEM',
  `operator_id` BIGINT UNSIGNED DEFAULT NULL,
  `remark` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sku_wh_time` (`sku_id`, `warehouse_id`, `created_at`),
  KEY `idx_biz_no` (`biz_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='库存变动流水表';

CREATE TABLE IF NOT EXISTS `stock_reconciliation_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `batch_no` VARCHAR(64) NOT NULL,
  `sku_id` BIGINT UNSIGNED NOT NULL,
  `warehouse_id` BIGINT UNSIGNED NOT NULL,
  `erp_sku_id` VARCHAR(64) DEFAULT NULL,
  `erp_reported_qty` INT NOT NULL DEFAULT 0,
  `local_available_qty` INT NOT NULL DEFAULT 0,
  `local_reserved_qty` INT NOT NULL DEFAULT 0,
  `local_confirmed_qty` INT NOT NULL DEFAULT 0,
  `diff_qty` INT NOT NULL DEFAULT 0,
  `handle_status` VARCHAR(24) NOT NULL DEFAULT 'ADJUSTED',
  `remark` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_batch_no` (`batch_no`),
  KEY `idx_sku_wh` (`sku_id`, `warehouse_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='ERP分仓库存对账日志表';

-- 4. 双端共享购物车与总部配货清单体系 (5张)
CREATE TABLE IF NOT EXISTS `store_carts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `store_id` BIGINT UNSIGNED NOT NULL,
  `cart_version` INT UNSIGNED NOT NULL DEFAULT 1 COMMENT '乐观锁版本号',
  `active_editor_type` VARCHAR(24) DEFAULT NULL,
  `active_editor_id` BIGINT UNSIGNED DEFAULT NULL,
  `active_editor_name` VARCHAR(64) DEFAULT NULL,
  `active_editor_terminal` VARCHAR(24) DEFAULT NULL,
  `last_active_at` DATETIME DEFAULT NULL,
  `expires_at` DATETIME DEFAULT NULL,
  `status` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_store_id` (`store_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='门店双端共享购物车主表';

CREATE TABLE IF NOT EXISTS `cart_items` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `store_id` BIGINT UNSIGNED NOT NULL,
  `product_id` BIGINT UNSIGNED NOT NULL,
  `sku_id` BIGINT UNSIGNED NOT NULL,
  `qty` INT NOT NULL DEFAULT 1,
  `is_checked` TINYINT(1) NOT NULL DEFAULT 1,
  `source_type` VARCHAR(24) NOT NULL DEFAULT 'STORE_SELF' COMMENT 'HQ_PICKING|STORE_SELF',
  `price_at_add` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `price_snapshot` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `item_version` INT UNSIGNED NOT NULL DEFAULT 1,
  `status` VARCHAR(24) NOT NULL DEFAULT 'ACTIVE' COMMENT 'ACTIVE|EXPIRED|DELETED',
  `expire_batch_no` VARCHAR(64) DEFAULT NULL,
  `expired_at` DATETIME DEFAULT NULL,
  `created_by_type` VARCHAR(24) DEFAULT NULL,
  `created_by_id` BIGINT UNSIGNED DEFAULT NULL,
  `updated_by_type` VARCHAR(24) DEFAULT NULL,
  `updated_by_id` BIGINT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_store_sku_status` (`store_id`, `sku_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='门店共享购物车明细表';

CREATE TABLE IF NOT EXISTS `picking_lists` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `picking_no` VARCHAR(64) NOT NULL,
  `store_id` BIGINT UNSIGNED NOT NULL,
  `picking_date` DATE DEFAULT NULL,
  `version` INT UNSIGNED NOT NULL DEFAULT 1,
  `status` VARCHAR(32) NOT NULL DEFAULT 'DRAFT' COMMENT 'DRAFT|SUBMITTED|WAIT_RECONFIRM|CONFIRMED|CONVERTED|CANCELLED',
  `allow_store_adjust` TINYINT(1) NOT NULL DEFAULT 1,
  `need_reconfirm` TINYINT(1) NOT NULL DEFAULT 0,
  `has_out_of_stock` TINYINT(1) NOT NULL DEFAULT 0,
  `total_sku_count` INT NOT NULL DEFAULT 0,
  `total_qty` INT NOT NULL DEFAULT 0,
  `total_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `remark` VARCHAR(255) DEFAULT NULL,
  `created_by_admin_id` BIGINT UNSIGNED DEFAULT NULL,
  `submitted_by_admin_id` BIGINT UNSIGNED DEFAULT NULL,
  `submitted_at` DATETIME DEFAULT NULL,
  `store_confirmed_by_user_id` BIGINT UNSIGNED DEFAULT NULL,
  `store_confirmed_at` DATETIME DEFAULT NULL,
  `reconfirmed_by_user_id` BIGINT UNSIGNED DEFAULT NULL,
  `reconfirmed_at` DATETIME DEFAULT NULL,
  `converted_order_id` BIGINT UNSIGNED DEFAULT NULL,
  `converted_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_picking_no` (`picking_no`),
  KEY `idx_store_status` (`store_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='总部配货清单主表';

CREATE TABLE IF NOT EXISTS `picking_list_items` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `picking_list_id` BIGINT UNSIGNED NOT NULL,
  `store_id` BIGINT UNSIGNED NOT NULL,
  `product_id` BIGINT UNSIGNED NOT NULL,
  `sku_id` BIGINT UNSIGNED NOT NULL,
  `hq_original_qty` INT NOT NULL DEFAULT 0,
  `current_qty` INT NOT NULL DEFAULT 0,
  `unit_price_snapshot` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `min_order_qty_snapshot` INT NOT NULL DEFAULT 1,
  `case_pack_qty_snapshot` INT NOT NULL DEFAULT 1,
  `is_whole_case_only_snapshot` TINYINT(1) NOT NULL DEFAULT 0,
  `item_status` VARCHAR(24) NOT NULL DEFAULT 'NORMAL' COMMENT 'NORMAL|REPLACED|OUT_OF_STOCK|REMOVED',
  `is_removed_by_store` TINYINT(1) NOT NULL DEFAULT 0,
  `replaced_from_item_id` BIGINT UNSIGNED DEFAULT NULL,
  `replaced_from_sku_id` BIGINT UNSIGNED DEFAULT NULL,
  `replace_reason` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_picking_list_id` (`picking_list_id`),
  KEY `idx_store_sku` (`store_id`, `sku_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='总部配货清单明细表';

CREATE TABLE IF NOT EXISTS `picking_change_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `picking_list_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `store_id` BIGINT UNSIGNED NOT NULL,
  `list_version` INT UNSIGNED NOT NULL DEFAULT 1,
  `action_type` VARCHAR(32) NOT NULL,
  `sku_id` BIGINT UNSIGNED DEFAULT NULL,
  `related_sku_id` BIGINT UNSIGNED DEFAULT NULL,
  `before_qty` INT DEFAULT NULL,
  `after_qty` INT DEFAULT NULL,
  `operator_type` VARCHAR(24) NOT NULL DEFAULT 'ADMIN',
  `operator_id` BIGINT UNSIGNED DEFAULT NULL,
  `operator_name` VARCHAR(64) DEFAULT NULL,
  `operator_terminal` VARCHAR(24) DEFAULT NULL,
  `remark` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_store_time` (`store_id`, `created_at`),
  KEY `idx_picking_id` (`picking_list_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='配货与共享购物车协同变更日志表';

-- 5. 截单规则、订单、支付、代付、多包裹物流与售后体系 (16张)
CREATE TABLE IF NOT EXISTS `dispatch_rules` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `warehouse_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `rule_name` VARCHAR(100) NOT NULL DEFAULT '默认截单规则',
  `cutoff_time` VARCHAR(16) NOT NULL DEFAULT '16:00',
  `dispatch_weekdays` VARCHAR(32) NOT NULL DEFAULT '1,2,3,4,5,6,7',
  `lead_days_before_cutoff` INT NOT NULL DEFAULT 0,
  `lead_days_after_cutoff` INT NOT NULL DEFAULT 1,
  `allow_order_after_cutoff` TINYINT(1) NOT NULL DEFAULT 1,
  `status` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_wh_status` (`warehouse_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='截单与发运批次规则表';

CREATE TABLE IF NOT EXISTS `dispatch_calendar` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `warehouse_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `calendar_date` DATE NOT NULL,
  `day_type` VARCHAR(24) NOT NULL DEFAULT 'WORKDAY',
  `is_dispatch_day` TINYINT(1) NOT NULL DEFAULT 1,
  `override_cutoff_time` VARCHAR(16) DEFAULT NULL,
  `remark` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_wh_date` (`warehouse_id`, `calendar_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='发运特殊日历表';

CREATE TABLE IF NOT EXISTS `orders` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_no` VARCHAR(64) NOT NULL,
  `store_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `order_source` VARCHAR(32) NOT NULL DEFAULT 'CART' COMMENT 'CART|PICKING_LIST',
  `picking_list_id` BIGINT UNSIGNED DEFAULT NULL,
  `picking_version` INT UNSIGNED DEFAULT NULL,
  `primary_warehouse_id` BIGINT UNSIGNED NOT NULL DEFAULT 1,
  `status` VARCHAR(32) NOT NULL DEFAULT 'PENDING_PAY',
  `order_status` VARCHAR(32) NOT NULL DEFAULT 'PENDING_PAY',
  `status_before_after_sale` VARCHAR(32) DEFAULT NULL,
  `pay_status` VARCHAR(24) NOT NULL DEFAULT 'UNPAID',
  `pay_mode` VARCHAR(24) DEFAULT NULL COMMENT 'WXPAY|PROXY_PAY',
  `ship_status` VARCHAR(24) NOT NULL DEFAULT 'UNSHIPPED',
  `settlement_type` VARCHAR(24) NOT NULL DEFAULT 'PREPAID',
  `total_qty` INT NOT NULL DEFAULT 0,
  `goods_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `discount_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `freight_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `total_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `payable_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `paid_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `refunded_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `dispatch_batch_date` DATE DEFAULT NULL,
  `is_after_cutoff` TINYINT(1) NOT NULL DEFAULT 0,
  `cutoff_time_snapshot` VARCHAR(16) DEFAULT NULL,
  `receiver_name` VARCHAR(64) NOT NULL DEFAULT '',
  `receiver_mobile` VARCHAR(32) NOT NULL DEFAULT '',
  `receiver_province` VARCHAR(64) NOT NULL DEFAULT '',
  `receiver_city` VARCHAR(64) NOT NULL DEFAULT '',
  `receiver_district` VARCHAR(64) NOT NULL DEFAULT '',
  `receiver_address` VARCHAR(255) NOT NULL DEFAULT '',
  `store_remark` VARCHAR(255) DEFAULT NULL,
  `admin_remark` VARCHAR(255) DEFAULT NULL,
  `erp_order_id` VARCHAR(64) DEFAULT NULL,
  `erp_push_status` VARCHAR(24) NOT NULL DEFAULT 'PENDING',
  `erp_pushed_at` DATETIME DEFAULT NULL,
  `pay_expire_at` DATETIME DEFAULT NULL,
  `paid_at` DATETIME DEFAULT NULL,
  `shipped_at` DATETIME DEFAULT NULL,
  `received_at` DATETIME DEFAULT NULL,
  `cancelled_at` DATETIME DEFAULT NULL,
  `cancel_reason` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_order_no` (`order_no`),
  KEY `idx_store_status` (`store_id`, `order_status`),
  KEY `idx_pay_expire` (`pay_status`, `pay_expire_at`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='门店订货订单主表';

CREATE TABLE IF NOT EXISTS `order_items` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `store_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `product_id` BIGINT UNSIGNED NOT NULL,
  `sku_id` BIGINT UNSIGNED NOT NULL,
  `product_name` VARCHAR(160) NOT NULL DEFAULT '',
  `sku_code` VARCHAR(64) NOT NULL DEFAULT '',
  `spec_name` VARCHAR(160) NOT NULL DEFAULT '',
  `image_url` VARCHAR(512) DEFAULT NULL,
  `erp_sku_id` VARCHAR(64) DEFAULT NULL,
  `qty` INT NOT NULL DEFAULT 1,
  `shipped_qty` INT NOT NULL DEFAULT 0,
  `received_qty` INT NOT NULL DEFAULT 0,
  `refunded_qty` INT NOT NULL DEFAULT 0,
  `unit_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `retail_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `total_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_order_id` (`order_id`),
  KEY `idx_sku_id` (`sku_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='订单商品明细表';

CREATE TABLE IF NOT EXISTS `order_status_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `store_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `from_status` VARCHAR(32) NOT NULL DEFAULT '',
  `to_status` VARCHAR(32) NOT NULL DEFAULT '',
  `action` VARCHAR(64) NOT NULL DEFAULT '',
  `operator_type` VARCHAR(24) NOT NULL DEFAULT 'SYSTEM',
  `operator_id` BIGINT UNSIGNED DEFAULT NULL,
  `remark` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_order_id` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='订单状态流转日志表';

CREATE TABLE IF NOT EXISTS `payment_orders` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `out_trade_no` VARCHAR(64) NOT NULL,
  `transaction_id` VARCHAR(64) DEFAULT NULL,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `order_no` VARCHAR(64) NOT NULL,
  `store_id` BIGINT UNSIGNED NOT NULL,
  `appid` VARCHAR(64) DEFAULT NULL,
  `mchid` VARCHAR(64) DEFAULT NULL,
  `pay_channel` VARCHAR(24) NOT NULL DEFAULT 'WXPAY_V3',
  `pay_mode` VARCHAR(24) NOT NULL DEFAULT 'WXPAY',
  `proxy_token_id` BIGINT UNSIGNED DEFAULT NULL,
  `payer_user_id` BIGINT UNSIGNED DEFAULT NULL,
  `payer_openid` VARCHAR(128) DEFAULT NULL,
  `payer_unionid` VARCHAR(128) DEFAULT NULL,
  `amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `paid_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `prepay_id` VARCHAR(128) DEFAULT NULL,
  `status` VARCHAR(24) NOT NULL DEFAULT 'PENDING',
  `pay_status` VARCHAR(24) NOT NULL DEFAULT 'PENDING',
  `notify_verified` TINYINT(1) NOT NULL DEFAULT 0,
  `notify_raw_json` MEDIUMTEXT DEFAULT NULL,
  `period` VARCHAR(32) DEFAULT NULL,
  `paid_at` DATETIME DEFAULT NULL,
  `closed_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_out_trade_no` (`out_trade_no`),
  UNIQUE KEY `uk_transaction_id` (`transaction_id`),
  KEY `idx_order_id` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='微信支付单表';

CREATE TABLE IF NOT EXISTS `proxy_pay_tokens` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `token` VARCHAR(96) NOT NULL,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `order_no` VARCHAR(64) NOT NULL,
  `store_id` BIGINT UNSIGNED NOT NULL,
  `initiator_user_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `channel_type` VARCHAR(24) NOT NULL DEFAULT 'MINIAPP',
  `share_message` VARCHAR(255) DEFAULT NULL,
  `status` VARCHAR(24) NOT NULL DEFAULT 'ACTIVE' COMMENT 'ACTIVE|PAID|EXPIRED|CANCELLED',
  `expire_at` DATETIME NOT NULL,
  `view_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `payer_openid` VARCHAR(128) DEFAULT NULL,
  `payer_nickname` VARCHAR(64) DEFAULT NULL,
  `paid_payment_order_id` BIGINT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_token` (`token`),
  KEY `idx_order_id` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='微信找人代付令牌表';

CREATE TABLE IF NOT EXISTS `order_shipment_batches` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `batch_no` VARCHAR(64) NOT NULL,
  `batch_seq` INT NOT NULL DEFAULT 1,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `order_no` VARCHAR(64) NOT NULL,
  `store_id` BIGINT UNSIGNED NOT NULL,
  `warehouse_id` BIGINT UNSIGNED NOT NULL DEFAULT 1,
  `dispatch_batch_date` DATE DEFAULT NULL,
  `erp_io_id` VARCHAR(64) DEFAULT NULL,
  `erp_out_id` VARCHAR(64) DEFAULT NULL,
  `logistics_code` VARCHAR(64) DEFAULT NULL,
  `logistics_company` VARCHAR(64) DEFAULT NULL,
  `package_count` INT NOT NULL DEFAULT 0,
  `total_qty` INT NOT NULL DEFAULT 0,
  `batch_status` VARCHAR(24) NOT NULL DEFAULT 'SHIPPED',
  `ship_status` VARCHAR(24) NOT NULL DEFAULT 'SHIPPED',
  `sync_source` VARCHAR(24) NOT NULL DEFAULT 'ERP_OPENAPI',
  `remark` VARCHAR(255) DEFAULT NULL,
  `shipped_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_batch_no` (`batch_no`),
  KEY `idx_order_id` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='订单分批出库批次表';

CREATE TABLE IF NOT EXISTS `order_packages` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `package_no` VARCHAR(64) NOT NULL,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `order_no` VARCHAR(64) NOT NULL,
  `store_id` BIGINT UNSIGNED NOT NULL,
  `warehouse_id` BIGINT UNSIGNED NOT NULL DEFAULT 1,
  `shipment_batch_id` BIGINT UNSIGNED DEFAULT NULL,
  `logistics_code` VARCHAR(64) NOT NULL DEFAULT '',
  `logistics_company` VARCHAR(64) NOT NULL DEFAULT '',
  `tracking_no` VARCHAR(64) NOT NULL,
  `status` VARCHAR(24) NOT NULL DEFAULT 'IN_TRANSIT',
  `package_status` VARCHAR(24) NOT NULL DEFAULT 'IN_TRANSIT' COMMENT 'IN_TRANSIT|RECEIVED',
  `sync_source` VARCHAR(24) NOT NULL DEFAULT 'ERP_OPENAPI',
  `latest_trace_desc` VARCHAR(255) DEFAULT NULL,
  `latest_trace_at` DATETIME DEFAULT NULL,
  `shipped_at` DATETIME DEFAULT NULL,
  `delivered_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_package_no` (`package_no`),
  KEY `idx_order_tracking` (`order_id`, `tracking_no`),
  KEY `idx_tracking_no` (`tracking_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='订单多包裹表';

CREATE TABLE IF NOT EXISTS `order_package_items` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `package_id` BIGINT UNSIGNED NOT NULL,
  `shipment_batch_id` BIGINT UNSIGNED DEFAULT NULL,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `order_item_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `store_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `sku_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `sku_code` VARCHAR(64) NOT NULL DEFAULT '',
  `product_name` VARCHAR(160) NOT NULL DEFAULT '',
  `spec_name` VARCHAR(160) NOT NULL DEFAULT '',
  `qty` INT NOT NULL DEFAULT 0,
  `shipped_qty` INT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_package_id` (`package_id`),
  KEY `idx_order_id` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='包裹内商品明细表';

CREATE TABLE IF NOT EXISTS `logistics_traces` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `package_id` BIGINT UNSIGNED NOT NULL,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `store_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `logistics_code` VARCHAR(64) NOT NULL DEFAULT '',
  `tracking_no` VARCHAR(64) NOT NULL DEFAULT '',
  `trace_time` DATETIME DEFAULT NULL,
  `node_status` VARCHAR(32) NOT NULL DEFAULT '',
  `trace_status` VARCHAR(32) NOT NULL DEFAULT '',
  `location` VARCHAR(128) DEFAULT NULL,
  `description` VARCHAR(255) DEFAULT NULL,
  `trace_desc` VARCHAR(255) DEFAULT NULL,
  `trace_hash` CHAR(64) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_pkg_hash` (`package_id`, `trace_hash`),
  KEY `idx_tracking_time` (`tracking_no`, `trace_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='物流轨迹节点表';

CREATE TABLE IF NOT EXISTS `after_sales` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `after_sale_no` VARCHAR(64) NOT NULL,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `order_no` VARCHAR(64) NOT NULL,
  `store_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `after_sale_type` VARCHAR(24) NOT NULL DEFAULT 'REFUND_ONLY' COMMENT 'REFUND_ONLY|RETURN_REFUND|EXCHANGE|RESEND',
  `status` VARCHAR(32) NOT NULL DEFAULT 'PENDING_AUDIT',
  `reason_code` VARCHAR(64) DEFAULT NULL,
  `reason_desc` VARCHAR(512) DEFAULT NULL,
  `responsibility_party` VARCHAR(32) DEFAULT NULL,
  `apply_refund_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `approved_refund_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `audit_remark` VARCHAR(255) DEFAULT NULL,
  `audited_by` BIGINT UNSIGNED DEFAULT NULL,
  `audited_at` DATETIME DEFAULT NULL,
  `return_logistics_company` VARCHAR(64) DEFAULT NULL,
  `return_tracking_no` VARCHAR(64) DEFAULT NULL,
  `return_shipped_at` DATETIME DEFAULT NULL,
  `warehouse_receiver_id` BIGINT UNSIGNED DEFAULT NULL,
  `warehouse_received_at` DATETIME DEFAULT NULL,
  `erp_as_id` VARCHAR(64) DEFAULT NULL,
  `erp_sync_status` VARCHAR(24) NOT NULL DEFAULT 'PENDING',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_after_sale_no` (`after_sale_no`),
  KEY `idx_order_id` (`order_id`),
  KEY `idx_store_status` (`store_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='售后单主表';

CREATE TABLE IF NOT EXISTS `after_sale_items` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `after_sale_id` BIGINT UNSIGNED NOT NULL,
  `order_item_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `sku_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `product_name` VARCHAR(160) NOT NULL DEFAULT '',
  `spec_name` VARCHAR(160) NOT NULL DEFAULT '',
  `apply_qty` INT NOT NULL DEFAULT 1,
  `unit_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `refund_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_after_sale_id` (`after_sale_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='售后商品明细表';

CREATE TABLE IF NOT EXISTS `after_sale_evidences` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `after_sale_id` BIGINT UNSIGNED NOT NULL,
  `store_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `evidence_type` VARCHAR(24) NOT NULL DEFAULT 'APPLY',
  `file_type` VARCHAR(24) NOT NULL DEFAULT 'IMAGE',
  `file_url` VARCHAR(512) NOT NULL,
  `uploaded_by_type` VARCHAR(24) NOT NULL DEFAULT 'USER',
  `uploaded_by_id` BIGINT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_after_sale_id` (`after_sale_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='售后凭证附件表';

CREATE TABLE IF NOT EXISTS `after_sale_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `after_sale_id` BIGINT UNSIGNED NOT NULL,
  `from_status` VARCHAR(32) NOT NULL DEFAULT '',
  `to_status` VARCHAR(32) NOT NULL DEFAULT '',
  `action` VARCHAR(64) NOT NULL DEFAULT '',
  `operator_type` VARCHAR(24) NOT NULL DEFAULT 'SYSTEM',
  `operator_id` BIGINT UNSIGNED DEFAULT NULL,
  `remark` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_after_sale_id` (`after_sale_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='售后流转日志表';

CREATE TABLE IF NOT EXISTS `refund_orders` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `out_refund_no` VARCHAR(64) NOT NULL,
  `wx_refund_id` VARCHAR(64) DEFAULT NULL,
  `after_sale_id` BIGINT UNSIGNED DEFAULT NULL,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `payment_order_id` BIGINT UNSIGNED NOT NULL,
  `store_id` BIGINT UNSIGNED NOT NULL,
  `refund_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `refund_reason` VARCHAR(255) DEFAULT NULL,
  `status` VARCHAR(24) NOT NULL DEFAULT 'PROCESSING',
  `operator_admin_id` BIGINT UNSIGNED DEFAULT NULL,
  `notify_raw_json` MEDIUMTEXT DEFAULT NULL,
  `refunded_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_out_refund_no` (`out_refund_no`),
  KEY `idx_order_id` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='微信退款单表';

CREATE TABLE IF NOT EXISTS `freight_compensations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `compensation_no` VARCHAR(64) NOT NULL,
  `after_sale_id` BIGINT UNSIGNED NOT NULL,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `store_id` BIGINT UNSIGNED NOT NULL,
  `responsibility_party` VARCHAR(32) NOT NULL DEFAULT 'HQ',
  `compensation_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `express_voucher_url` VARCHAR(512) DEFAULT NULL,
  `payee_type` VARCHAR(24) DEFAULT NULL,
  `payee_account_name` VARCHAR(64) DEFAULT NULL,
  `payee_account_no` VARCHAR(64) DEFAULT NULL,
  `payee_bank_name` VARCHAR(100) DEFAULT NULL,
  `payee_qr_url` VARCHAR(512) DEFAULT NULL,
  `status` VARCHAR(24) NOT NULL DEFAULT 'PENDING_AUDIT',
  `audit_admin_id` BIGINT UNSIGNED DEFAULT NULL,
  `audit_remark` VARCHAR(255) DEFAULT NULL,
  `audited_at` DATETIME DEFAULT NULL,
  `finance_admin_id` BIGINT UNSIGNED DEFAULT NULL,
  `finance_remark` VARCHAR(255) DEFAULT NULL,
  `payout_channel` VARCHAR(32) DEFAULT NULL,
  `payout_transaction_no` VARCHAR(64) DEFAULT NULL,
  `payout_voucher_url` VARCHAR(512) DEFAULT NULL,
  `paid_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_comp_no` (`compensation_no`),
  KEY `idx_after_sale_id` (`after_sale_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='运费补偿登记与打款表';

-- 6. 聚水潭 ERP OpenAPI 集成与监控体系 (15张)
CREATE TABLE IF NOT EXISTS `erp_integrations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `provider` VARCHAR(32) NOT NULL DEFAULT 'JUSHUITAN',
  `driver` VARCHAR(32) NOT NULL DEFAULT 'openapi',
  `env` VARCHAR(16) NOT NULL DEFAULT 'sandbox' COMMENT 'sandbox|prod',
  `api_version` VARCHAR(16) NOT NULL DEFAULT 'v2',
  `base_url` VARCHAR(255) NOT NULL DEFAULT '',
  `shop_id` VARCHAR(64) DEFAULT NULL,
  `rate_limit_per_sec` INT NOT NULL DEFAULT 5,
  `rate_limit_per_min` INT NOT NULL DEFAULT 200,
  `inventory_rule_json` JSON DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 0,
  `updated_by` BIGINT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_provider_env` (`provider`, `env`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='ERP集成通道与环境配置表';

CREATE TABLE IF NOT EXISTS `erp_credentials` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `integration_id` BIGINT UNSIGNED NOT NULL,
  `env` VARCHAR(16) NOT NULL DEFAULT 'sandbox',
  `auth_mode` VARCHAR(32) NOT NULL DEFAULT 'SELF_OWNED_MALL',
  `app_key` VARCHAR(128) NOT NULL DEFAULT '',
  `app_secret_enc` TEXT DEFAULT NULL,
  `access_token_enc` TEXT DEFAULT NULL,
  `refresh_token_enc` TEXT DEFAULT NULL,
  `webhook_secret_enc` TEXT DEFAULT NULL,
  `token_obtained_at` DATETIME DEFAULT NULL,
  `token_expires_at` DATETIME DEFAULT NULL,
  `last_refreshed_at` DATETIME DEFAULT NULL,
  `refresh_fail_count` INT NOT NULL DEFAULT 0,
  `reauth_required` TINYINT(1) NOT NULL DEFAULT 0,
  `circuit_open_until` DATETIME DEFAULT NULL,
  `last_error_msg` VARCHAR(512) DEFAULT NULL,
  `updated_by` BIGINT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_integration_id` (`integration_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='ERP加密凭据与Token表(AES-256-GCM)';

CREATE TABLE IF NOT EXISTS `erp_auth_tokens` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `erp_platform` VARCHAR(32) NOT NULL DEFAULT 'JUSHUITAN',
  `app_key` VARCHAR(128) NOT NULL DEFAULT '',
  `access_token_enc` TEXT DEFAULT NULL,
  `refresh_token_enc` TEXT DEFAULT NULL,
  `token_expires_at` DATETIME DEFAULT NULL,
  `refresh_window_start_at` DATETIME DEFAULT NULL,
  `last_refreshed_at` DATETIME DEFAULT NULL,
  `alert_sent_at` DATETIME DEFAULT NULL,
  `status` VARCHAR(24) NOT NULL DEFAULT 'ACTIVE',
  `last_error_msg` VARCHAR(512) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_platform_app` (`erp_platform`, `app_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='ERP授权Token历史与刷新记录表';

CREATE TABLE IF NOT EXISTS `erp_sku_mappings` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `erp_platform` VARCHAR(32) NOT NULL DEFAULT 'JUSHUITAN',
  `erp_shop_id` VARCHAR(64) DEFAULT NULL,
  `sku_id` BIGINT UNSIGNED NOT NULL,
  `erp_sku_id` VARCHAR(64) NOT NULL,
  `erp_item_id` VARCHAR(64) DEFAULT NULL,
  `is_combine` TINYINT(1) NOT NULL DEFAULT 0,
  `sync_status` VARCHAR(24) NOT NULL DEFAULT 'ACTIVE',
  `last_synced_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_platform_sku` (`erp_platform`, `sku_id`),
  KEY `idx_erp_sku_id` (`erp_sku_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='SKU与聚水潭商品编码映射表';

CREATE TABLE IF NOT EXISTS `erp_warehouse_mappings` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `integration_id` BIGINT UNSIGNED NOT NULL DEFAULT 1,
  `warehouse_id` BIGINT UNSIGNED NOT NULL,
  `erp_wms_co_id` VARCHAR(64) NOT NULL,
  `erp_warehouse_code` VARCHAR(64) DEFAULT NULL,
  `erp_warehouse_name` VARCHAR(100) DEFAULT NULL,
  `is_default` TINYINT(1) NOT NULL DEFAULT 0,
  `sync_inventory_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `status` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_int_wh` (`integration_id`, `warehouse_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='分仓与聚水潭wms_co_id映射表';

CREATE TABLE IF NOT EXISTS `erp_logistics_mappings` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `erp_platform` VARCHAR(32) NOT NULL DEFAULT 'JUSHUITAN',
  `erp_lc_id` VARCHAR(64) NOT NULL,
  `erp_logistics_company` VARCHAR(64) DEFAULT NULL,
  `logistics_code` VARCHAR(64) NOT NULL,
  `logistics_company` VARCHAR(64) NOT NULL,
  `status` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_platform_lc` (`erp_platform`, `erp_lc_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='快递公司与聚水潭lc_id映射表';

CREATE TABLE IF NOT EXISTS `erp_order_syncs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `erp_platform` VARCHAR(32) NOT NULL DEFAULT 'JUSHUITAN',
  `erp_shop_id` VARCHAR(64) DEFAULT NULL,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `order_no` VARCHAR(64) NOT NULL,
  `store_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `erp_order_id` VARCHAR(64) DEFAULT NULL,
  `sync_status` VARCHAR(24) NOT NULL DEFAULT 'PENDING',
  `retry_count` INT NOT NULL DEFAULT 0,
  `max_retry_count` INT NOT NULL DEFAULT 5,
  `next_retry_at` DATETIME DEFAULT NULL,
  `last_error_code` VARCHAR(64) DEFAULT NULL,
  `last_error_msg` VARCHAR(512) DEFAULT NULL,
  `pushed_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_order_platform` (`order_id`, `erp_platform`),
  KEY `idx_status_retry` (`sync_status`, `next_retry_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='订单推送聚水潭状态表';

CREATE TABLE IF NOT EXISTS `erp_after_sale_syncs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `after_sale_id` BIGINT UNSIGNED NOT NULL,
  `erp_as_id` VARCHAR(64) DEFAULT NULL,
  `sync_status` VARCHAR(24) NOT NULL DEFAULT 'PENDING',
  `last_error_msg` VARCHAR(512) DEFAULT NULL,
  `synced_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_after_sale_id` (`after_sale_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='售后单同步聚水潭状态表';

CREATE TABLE IF NOT EXISTS `erp_inventory_snapshots` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sync_batch_no` VARCHAR(64) NOT NULL,
  `sync_mode` VARCHAR(24) NOT NULL DEFAULT 'INCREMENTAL',
  `warehouse_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `sku_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `erp_wms_co_id` VARCHAR(64) DEFAULT NULL,
  `erp_sku_id` VARCHAR(64) NOT NULL,
  `erp_i_id` VARCHAR(64) DEFAULT NULL,
  `erp_qty` INT NOT NULL DEFAULT 0,
  `erp_order_lock` INT NOT NULL DEFAULT 0,
  `erp_pick_lock` INT NOT NULL DEFAULT 0,
  `erp_lock_qty` INT NOT NULL DEFAULT 0,
  `erp_virtual_qty` INT NOT NULL DEFAULT 0,
  `erp_purchase_qty` INT NOT NULL DEFAULT 0,
  `erp_return_qty` INT NOT NULL DEFAULT 0,
  `erp_in_qty` INT NOT NULL DEFAULT 0,
  `erp_defective_qty` INT NOT NULL DEFAULT 0,
  `calc_allocatable_qty` INT NOT NULL DEFAULT 0,
  `mall_stock_before` INT NOT NULL DEFAULT 0,
  `mall_stock_after` INT NOT NULL DEFAULT 0,
  `diff_qty` INT NOT NULL DEFAULT 0,
  `erp_modified` VARCHAR(32) DEFAULT NULL,
  `erp_ts` BIGINT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_batch_sku` (`sync_batch_no`, `sku_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='聚水潭库存同步快照表';

CREATE TABLE IF NOT EXISTS `erp_sync_tasks` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `integration_id` BIGINT UNSIGNED NOT NULL DEFAULT 1,
  `env` VARCHAR(16) NOT NULL DEFAULT 'sandbox',
  `task_type` VARCHAR(32) NOT NULL,
  `biz_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `biz_no` VARCHAR(64) NOT NULL DEFAULT '',
  `idempotency_key` VARCHAR(128) NOT NULL,
  `task_status` VARCHAR(24) NOT NULL DEFAULT 'PENDING',
  `external_id` VARCHAR(64) DEFAULT NULL,
  `payload_snapshot_json` MEDIUMTEXT DEFAULT NULL,
  `retry_count` INT NOT NULL DEFAULT 0,
  `max_retry_count` INT NOT NULL DEFAULT 5,
  `next_retry_at` DATETIME DEFAULT NULL,
  `last_error_code` VARCHAR(64) DEFAULT NULL,
  `last_error_msg` VARCHAR(512) DEFAULT NULL,
  `completed_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_idempotency_key` (`idempotency_key`),
  KEY `idx_status_retry` (`task_status`, `next_retry_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='ERP异步同步任务队列状态表';

CREATE TABLE IF NOT EXISTS `erp_sync_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `integration_id` BIGINT UNSIGNED NOT NULL DEFAULT 1,
  `task_id` BIGINT UNSIGNED DEFAULT NULL,
  `env` VARCHAR(16) NOT NULL DEFAULT 'sandbox',
  `direction` VARCHAR(16) NOT NULL DEFAULT 'OUTBOUND',
  `biz_type` VARCHAR(32) NOT NULL DEFAULT '',
  `biz_no` VARCHAR(64) NOT NULL DEFAULT '',
  `api_path` VARCHAR(160) NOT NULL DEFAULT '',
  `http_status` INT NOT NULL DEFAULT 0,
  `biz_code` INT NOT NULL DEFAULT 0,
  `is_success` TINYINT(1) NOT NULL DEFAULT 0,
  `cost_ms` INT NOT NULL DEFAULT 0,
  `request_headers_json` TEXT DEFAULT NULL,
  `request_body` MEDIUMTEXT DEFAULT NULL,
  `response_body` MEDIUMTEXT DEFAULT NULL,
  `error_msg` VARCHAR(512) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_biz_created` (`biz_type`, `created_at`),
  KEY `idx_biz_no` (`biz_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='ERP OpenAPI同步调用明细日志表';

CREATE TABLE IF NOT EXISTS `erp_api_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `direction` VARCHAR(16) NOT NULL DEFAULT 'OUTBOUND',
  `biz_type` VARCHAR(32) NOT NULL DEFAULT '',
  `biz_no` VARCHAR(64) NOT NULL DEFAULT '',
  `api_name` VARCHAR(128) NOT NULL DEFAULT '',
  `response_http_code` INT NOT NULL DEFAULT 0,
  `is_success` TINYINT(1) NOT NULL DEFAULT 0,
  `cost_ms` INT NOT NULL DEFAULT 0,
  `error_code` VARCHAR(64) DEFAULT NULL,
  `error_msg` VARCHAR(512) DEFAULT NULL,
  `request_headers_json` TEXT DEFAULT NULL,
  `request_body` MEDIUMTEXT DEFAULT NULL,
  `response_body` MEDIUMTEXT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_api_created` (`biz_type`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='ERP通用API请求审计日志表';

CREATE TABLE IF NOT EXISTS `erp_webhook_inbox` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `env` VARCHAR(16) NOT NULL DEFAULT 'prod',
  `method` VARCHAR(64) NOT NULL DEFAULT '',
  `msg_id` VARCHAR(128) DEFAULT NULL,
  `biz_no` VARCHAR(64) DEFAULT NULL,
  `source_ip` VARCHAR(64) DEFAULT NULL,
  `headers_json` TEXT DEFAULT NULL,
  `query_json` TEXT DEFAULT NULL,
  `raw_body` MEDIUMTEXT DEFAULT NULL,
  `verify_status` VARCHAR(24) NOT NULL DEFAULT 'PENDING',
  `process_status` VARCHAR(24) NOT NULL DEFAULT 'PENDING',
  `ack_body` TEXT DEFAULT NULL,
  `error_msg` VARCHAR(512) DEFAULT NULL,
  `retry_count` INT NOT NULL DEFAULT 0,
  `received_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `processed_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_msg_id` (`msg_id`),
  KEY `idx_process_status` (`process_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='聚水潭物流/出库Webhook收件箱表';

CREATE TABLE IF NOT EXISTS `erp_idempotency_events` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `idempotency_key` VARCHAR(128) NOT NULL,
  `event_type` VARCHAR(32) NOT NULL DEFAULT '',
  `biz_no` VARCHAR(64) NOT NULL DEFAULT '',
  `payload_hash` CHAR(64) DEFAULT NULL,
  `process_status` VARCHAR(24) NOT NULL DEFAULT 'PROCESSING',
  `error_msg` VARCHAR(512) DEFAULT NULL,
  `processed_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_idempotency_key` (`idempotency_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='ERP事件幂等去重表';

CREATE TABLE IF NOT EXISTS `erp_alert_records` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `alert_type` VARCHAR(32) NOT NULL,
  `alert_level` VARCHAR(16) NOT NULL DEFAULT 'WARNING',
  `biz_no` VARCHAR(64) DEFAULT NULL,
  `title` VARCHAR(160) NOT NULL,
  `detail` TEXT DEFAULT NULL,
  `status` VARCHAR(24) NOT NULL DEFAULT 'OPEN' COMMENT 'OPEN|RESOLVED',
  `resolved_by` BIGINT UNSIGNED DEFAULT NULL,
  `resolved_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_status_level` (`status`, `alert_level`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='ERP异常告警记录表';

-- 7. 动态配置中心、通知与系统审计日志 (4张)
CREATE TABLE IF NOT EXISTS `system_configs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `config_group` VARCHAR(64) NOT NULL DEFAULT 'general',
  `config_key` VARCHAR(128) NOT NULL,
  `config_value` MEDIUMTEXT DEFAULT NULL,
  `value_type` VARCHAR(24) NOT NULL DEFAULT 'string',
  `is_encrypted` TINYINT(1) NOT NULL DEFAULT 0,
  `description` VARCHAR(255) DEFAULT NULL,
  `updated_by` BIGINT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_config_key` (`config_key`),
  KEY `idx_group` (`config_group`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='系统动态配置中心表';

CREATE TABLE IF NOT EXISTS `login_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `account_type` VARCHAR(24) NOT NULL DEFAULT 'ADMIN',
  `account_id` BIGINT UNSIGNED DEFAULT NULL,
  `account_name` VARCHAR(64) NOT NULL DEFAULT '',
  `terminal` VARCHAR(24) NOT NULL DEFAULT 'PC',
  `login_status` TINYINT(1) NOT NULL DEFAULT 1,
  `fail_reason` VARCHAR(255) DEFAULT NULL,
  `ip` VARCHAR(64) DEFAULT NULL,
  `user_agent` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_account_time` (`account_type`, `account_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='三端登录审计日志表';

CREATE TABLE IF NOT EXISTS `operation_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `admin_name` VARCHAR(64) NOT NULL DEFAULT '',
  `module` VARCHAR(64) NOT NULL DEFAULT '',
  `action` VARCHAR(64) NOT NULL DEFAULT '',
  `target_type` VARCHAR(64) DEFAULT NULL,
  `target_id` VARCHAR(64) DEFAULT NULL,
  `request_method` VARCHAR(16) NOT NULL DEFAULT '',
  `request_path` VARCHAR(255) NOT NULL DEFAULT '',
  `request_params` MEDIUMTEXT DEFAULT NULL,
  `ip` VARCHAR(64) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_admin_time` (`admin_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='后台敏感操作审计日志表';

CREATE TABLE IF NOT EXISTS `wechat_subscribe_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `store_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `user_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `openid` VARCHAR(128) NOT NULL DEFAULT '',
  `scene_code` VARCHAR(64) NOT NULL DEFAULT '',
  `template_id` VARCHAR(128) NOT NULL DEFAULT '',
  `biz_no` VARCHAR(64) DEFAULT NULL,
  `payload_json` TEXT DEFAULT NULL,
  `send_status` VARCHAR(24) NOT NULL DEFAULT 'PENDING',
  `error_msg` VARCHAR(512) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_store_scene` (`store_id`, `scene_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='微信服务通知发送日志表';

SET FOREIGN_KEY_CHECKS = 1;
