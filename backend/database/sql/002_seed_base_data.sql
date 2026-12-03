-- ============================================================================
-- B2B 供应链门店订货商城 — 基础业务数据初始化脚本 (幂等可重入)
-- ============================================================================
SET NAMES utf8mb4;

INSERT IGNORE INTO `warehouses` (`id`, `code`, `name`, `province`, `city`, `address`, `is_default`, `status`) VALUES
(1, 'WH-EAST-01', '华东中心主仓', '上海市', '上海市', '青浦区供应链物流园 A 座', 1, 1);

INSERT IGNORE INTO `store_levels` (`id`, `code`, `name`, `discount_rate`, `sort`, `status`) VALUES
(1, 'STANDARD', '标准合作门店', 100.00, 10, 1),
(2, 'AGREEMENT', '核心协议门店', 95.00, 20, 1);

INSERT IGNORE INTO `dispatch_rules` (`id`, `warehouse_id`, `rule_name`, `cutoff_time`, `dispatch_weekdays`, `lead_days_before_cutoff`, `lead_days_after_cutoff`, `allow_order_after_cutoff`, `status`) VALUES
(1, 1, '默认 16:00 截单规则', '16:00', '1,2,3,4,5,6,7', 0, 1, 1, 1);

INSERT IGNORE INTO `roles` (`id`, `code`, `name`, `description`, `status`) VALUES
(1, 'super_admin', '超级管理员', '拥有全部 25 个后台菜单与系统配置权限', 1),
(2, 'hq_picker', '总部配货专员', '负责 H5 总部配货工作台与门店共享购物车协同', 1),
(3, 'finance_auditor', '财务对账员', '负责财务报表、微信支付流水、退款与运费补偿审核', 1);

INSERT IGNORE INTO `permissions` (`id`, `parent_id`, `code`, `name`, `type`, `path`, `sort`, `status`) VALUES
(1, 0, 'dashboard:view', '工作台', 'MENU', '/dashboard', 10, 1),
(2, 0, 'store:list', '门店管理', 'MENU', '/stores', 20, 1),
(3, 0, 'store:audit', '门店审核', 'MENU', '/stores/audit', 21, 1),
(4, 0, 'product:list', '商品管理', 'MENU', '/products', 30, 1),
(5, 0, 'category:list', '商品分类', 'MENU', '/categories', 31, 1),
(6, 0, 'sku:list', 'SKU 管理', 'MENU', '/skus', 32, 1),
(7, 0, 'price:list', '门店协议价', 'MENU', '/prices', 33, 1),
(8, 0, 'inventory:list', '库存管理', 'MENU', '/inventory', 34, 1),
(9, 0, 'picking:list', '配货管理', 'MENU', '/picking-lists', 40, 1),
(10, 0, 'order:list', '订单管理', 'MENU', '/orders', 41, 1),
(11, 0, 'logistics:list', '物流管理', 'MENU', '/logistics', 42, 1),
(12, 0, 'payment:wechat', '微信支付', 'MENU', '/payment/wechat', 50, 1),
(13, 0, 'payment:proxy', '代付管理', 'MENU', '/payment/proxy', 51, 1),
(14, 0, 'aftersale:list', '售后管理', 'MENU', '/after-sales', 60, 1),
(15, 0, 'refund:list', '退款管理', 'MENU', '/refunds', 61, 1),
(16, 0, 'freight:list', '运费补偿', 'MENU', '/freight-comps', 62, 1),
(17, 0, 'erp:openapi', '聚水潭ERP', 'MENU', '/erp/openapi', 70, 1),
(18, 0, 'finance:reports', '财务统计', 'MENU', '/finance/reports', 80, 1),
(19, 0, 'stats:stores', '门店采购统计', 'MENU', '/stats/stores', 81, 1),
(20, 0, 'stats:products', '商品销售统计', 'MENU', '/stats/products', 82, 1),
(21, 0, 'notify:manage', '消息通知', 'MENU', '/notify', 90, 1),
(22, 0, 'system:admins', '管理员管理', 'MENU', '/system/admins', 91, 1),
(23, 0, 'system:roles', '角色权限', 'MENU', '/system/roles', 92, 1),
(24, 0, 'system:logs', '操作日志', 'MENU', '/system/logs', 93, 1),
(25, 0, 'system:configs', '系统配置', 'MENU', '/system/configs', 94, 1);

INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT 1, `id` FROM `permissions`;

INSERT IGNORE INTO `erp_integrations` (`id`, `provider`, `driver`, `env`, `api_version`, `base_url`, `rate_limit_per_sec`, `rate_limit_per_min`, `is_active`) VALUES
(1, 'JUSHUITAN', 'openapi', 'sandbox', 'v2', 'https://dev-api.jushuitan.com', 5, 200, 1),
(2, 'JUSHUITAN', 'openapi', 'prod', 'v2', 'https://openapi.jushuitan.com', 5, 200, 0);

INSERT IGNORE INTO `system_configs` (`config_group`, `config_key`, `config_value`, `value_type`, `is_encrypted`, `description`) VALUES
('order', 'order.cutoff_time', '16:00', 'string', 0, '每日发运截单时间'),
('order', 'order.stock_lock_minutes', '15', 'int', 0, '待付款库存预占时长(分钟)'),
('payment', 'wxpay_enabled', '0', 'bool', 0, '微信支付总开关(配置真实凭据后开启)'),
('payment', 'proxy_pay_miniapp_enabled', '1', 'bool', 0, '启用微信小程序找人代付'),
('payment', 'proxy_pay_expire_minutes', '15', 'int', 0, '代付链接有效分钟数'),
('erp', 'jst_driver', 'openapi', 'string', 0, '聚水潭主通道固定为新版 OpenAPI'),
('notify', 'notify_picking_enabled', '1', 'bool', 0, '总部发布配货清单提醒开关'),
('notify', 'notify_erp_alert_enabled', '1', 'bool', 0, '聚水潭 ERP 同步异常告警开关');
