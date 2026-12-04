-- =====================================================================
-- B2B 供应链商城 V14.7-R3 Token 并发刷新 Fencing Token 防覆盖与告警环境隔离迁移（008）
-- 历史迁移 001~007 保持只读不变，本迁移 100% 幂等兼容 MySQL 8
-- =====================================================================

-- 1. erp_credentials 补充动态 TTL、乐观锁版本号 token_version 与 fencing token 字段
SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'erp_credentials' AND COLUMN_NAME = 'token_ttl_seconds');
SET @s = IF(@c = 0, "ALTER TABLE `erp_credentials` ADD COLUMN `token_ttl_seconds` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '官方返回的动态Token有效期(秒)' AFTER `token_obtained_at`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'erp_credentials' AND COLUMN_NAME = 'token_version');
SET @s = IF(@c = 0, "ALTER TABLE `erp_credentials` ADD COLUMN `token_version` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Token刷新单调递增版本号(Fencing防旧Worker覆盖)' AFTER `token_ttl_seconds`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'erp_credentials' AND COLUMN_NAME = 'refresh_fencing_token');
SET @s = IF(@c = 0, "ALTER TABLE `erp_credentials` ADD COLUMN `refresh_fencing_token` VARCHAR(64) DEFAULT NULL COMMENT '当前合法持锁刷新Worker的Fencing Token' AFTER `token_version`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. erp_alert_records 补充 env 字段，支持按 sandbox / prod 环境精确统计与筛选告警
SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'erp_alert_records' AND COLUMN_NAME = 'env');
SET @s = IF(@c = 0, "ALTER TABLE `erp_alert_records` ADD COLUMN `env` VARCHAR(16) NOT NULL DEFAULT '' COMMENT '所属ERP环境: sandbox|prod|空(全局)' AFTER `alert_type`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'erp_alert_records' AND INDEX_NAME = 'idx_env_status');
SET @s = IF(@idx = 0, "ALTER TABLE `erp_alert_records` ADD KEY `idx_env_status` (`env`, `status`)", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;
