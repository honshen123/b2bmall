-- =====================================================================
-- B2B 供应链商城 V14.7 第二轮整改：统一 ERP 权限码(erp:config)与历史状态对齐迁移（007）
-- 历史迁移 001~006 保持只读不变，本迁移 100% 幂等兼容 MySQL 8
-- =====================================================================

-- 1. 补充 erp:config 权限码（与 system:configs 对齐，确保具备 ERP 配置权限的管理员前后端一致）
INSERT IGNORE INTO `permissions` (`parent_id`, `code`, `name`, `type`, `module`, `sort`, `status`, `created_at`, `updated_at`) VALUES
(0, 'erp:config', 'ERP通道授权与环境配置', 'API', 'erp', 799, 1, NOW(), NOW());

-- 2. 自动为 SUPER_ADMIN / HQ_ADMIN 授予 erp:config，并为已拥有 system:configs 的历史角色自动补授 erp:config
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r
JOIN `permissions` p ON p.code = 'erp:config'
WHERE r.code IN ('SUPER_ADMIN', 'HQ_ADMIN');

INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT rp.role_id, p_new.id
FROM `role_permissions` rp
JOIN `permissions` p_old ON p_old.id = rp.permission_id AND p_old.code = 'system:configs'
JOIN `permissions` p_new ON p_new.code = 'erp:config';

-- 3. 统一历史 MANUAL_INTERVENE 状态为标准状态机 MANUAL_VERIFY（非破坏性对齐，不删除业务记录）
UPDATE `erp_sync_tasks`
SET `task_status` = 'MANUAL_VERIFY', `updated_at` = NOW()
WHERE `task_status` = 'MANUAL_INTERVENE';

UPDATE `orders`
SET `erp_push_status` = 'MANUAL_VERIFY', `updated_at` = NOW()
WHERE `erp_push_status` = 'MANUAL_INTERVENE';
