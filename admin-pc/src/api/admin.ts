import { request } from '@/utils/request'

export interface Paginated<T = Record<string, unknown>> {
  list: T[]
  total: number
  page: number
  page_size: number
}

export const adminApi = {
  // 认证与上传
  login: (username: string, password: string) => request<{ token: string }>({ url: '/api/v1/admin/auth/login', method: 'POST', data: { username, password } }),
  profile: () => request<{ id: number; username: string; real_name: string; is_super: number; permissions: string[] }>({ url: '/api/v1/admin/auth/profile' }),
  logout: () => request<null>({ url: '/api/v1/admin/auth/logout', method: 'POST' }),

  // 1. 工作台 & 财务/采购/销售统计
  statsOverview: () => request<Record<string, unknown>>({ url: '/api/v1/admin/stats/overview' }),
  financeReports: (params: Record<string, unknown>) => request<Record<string, unknown>>({ url: '/api/v1/admin/finance/reports', params }),

  // 2-3. 门店管理与入驻审核
  listStores: (params: Record<string, unknown>) => request<Paginated>({ url: '/api/v1/admin/stores', params }),
  getStore: (id: number) => request<Record<string, unknown>>({ url: `/api/v1/admin/stores/${id}` }),
  createStore: (data: Record<string, unknown>) => request<Record<string, unknown>>({ url: '/api/v1/admin/stores', method: 'POST', data }),
  updateStore: (id: number, data: Record<string, unknown>) => request<null>({ url: `/api/v1/admin/stores/${id}`, method: 'PUT', data }),
  batchStoreStatus: (ids: number[], status: number) => request<Record<string, unknown>>({ url: '/api/v1/admin/stores/batch-status', method: 'POST', data: { ids, status } }),
  archiveStore: (id: number) => request<Record<string, unknown>>({ url: `/api/v1/admin/stores/${id}`, method: 'DELETE' }),
  auditStore: (id: number, data: { approved: boolean; remark: string }) => request<null>({ url: `/api/v1/admin/stores/${id}/audit`, method: 'POST', data }),

  // 4-7. 商品、分类、SKU、协议价
  listCategories: () => request<Array<Record<string, unknown>>>({ url: '/api/v1/admin/categories' }),
  createCategory: (data: Record<string, unknown>) => request<null>({ url: '/api/v1/admin/categories', method: 'POST', data }),
  updateCategory: (id: number, data: Record<string, unknown>) => request<null>({ url: `/api/v1/admin/categories/${id}`, method: 'PUT', data }),
  toggleCategoryStatus: (id: number, status: number) => request<Record<string, unknown>>({ url: `/api/v1/admin/categories/${id}/status`, method: 'POST', data: { status } }),
  deleteCategory: (id: number) => request<null>({ url: `/api/v1/admin/categories/${id}`, method: 'DELETE' }),
  listProducts: (params: Record<string, unknown>) => request<Paginated>({ url: '/api/v1/admin/products', params }),
  getProduct: (id: number) => request<Record<string, unknown>>({ url: `/api/v1/admin/products/${id}` }),
  createProduct: (data: Record<string, unknown>) => request<null>({ url: '/api/v1/admin/products', method: 'POST', data }),
  updateProduct: (id: number, data: Record<string, unknown>) => request<null>({ url: `/api/v1/admin/products/${id}`, method: 'PUT', data }),
  toggleProductStatus: (id: number, status: number) => request<null>({ url: `/api/v1/admin/products/${id}/status`, method: 'POST', data: { status } }),
  archiveProduct: (id: number) => request<Record<string, unknown>>({ url: `/api/v1/admin/products/${id}`, method: 'DELETE' }),
  listSkus: (params: Record<string, unknown>) => request<Paginated>({ url: '/api/v1/admin/skus', params }),
  createSku: (data: Record<string, unknown>) => request<Record<string, unknown>>({ url: '/api/v1/admin/skus', method: 'POST', data }),
  updateSku: (id: number, data: Record<string, unknown>) => request<Record<string, unknown>>({ url: `/api/v1/admin/skus/${id}`, method: 'PUT', data }),
  toggleSkuStatus: (id: number, status: number) => request<Record<string, unknown>>({ url: `/api/v1/admin/skus/${id}/status`, method: 'POST', data: { status } }),
  listStorePrices: (params: Record<string, unknown>) => request<Paginated>({ url: '/api/v1/admin/store-prices', params }),
  upsertStorePrice: (data: Record<string, unknown>) => request<null>({ url: '/api/v1/admin/store-prices', method: 'POST', data }),
  deleteStorePrice: (id: number) => request<null>({ url: `/api/v1/admin/store-prices/${id}`, method: 'DELETE' }),

  // 8. 库存管理
  listWarehouses: () => request<Array<Record<string, unknown>>>({ url: '/api/v1/admin/warehouses' }),
  listStocks: (params: Record<string, unknown>) => request<Paginated>({ url: '/api/v1/admin/stocks', params }),
  adjustStock: (data: Record<string, unknown>) => request<null>({ url: '/api/v1/admin/stocks/adjust', method: 'POST', data }),
  updateSafetyStock: (data: { warehouse_id: number; sku_id: number; safety_stock: number }) => request<Record<string, unknown>>({ url: '/api/v1/admin/stocks/safety-stock', method: 'POST', data }),
  listStockLogs: (params: Record<string, unknown>) => request<Paginated>({ url: '/api/v1/admin/stock-logs', params }),

  // 9-10. 配货清单与订单管理
  listOrders: (params: Record<string, unknown>) => request<Paginated>({ url: '/api/v1/admin/orders', params }),
  getOrder: (id: number) => request<Record<string, unknown>>({ url: `/api/v1/admin/orders/${id}` }),
  updateOrderRemark: (id: number, remark: string) => request<null>({ url: `/api/v1/admin/orders/${id}/remark`, method: 'POST', data: { remark, admin_remark: remark } }),
  cancelOrder: (id: number, reason: string) => request<Record<string, unknown>>({ url: `/api/v1/admin/orders/${id}/cancel`, method: 'POST', data: { reason } }),
  manualPushOrderErp: (orderId: number) => request<Record<string, unknown>>({ url: `/api/v1/admin/erp/orders/${orderId}/push`, method: 'POST' }),
  orderShipments: (id: number) => request<Record<string, unknown>>({ url: `/api/v1/admin/orders/${id}/shipments` }),
  manualShipOrder: (id: number, data: Record<string, unknown>) => request<null>({ url: `/api/v1/admin/orders/${id}/shipments`, method: 'POST', data }),

  // 11-12. 支付管理（微信支付后台动态配置 + 支付与代付流水）
  getWechatPayConfig: () => request<Record<string, unknown>>({ url: '/api/v1/admin/payment/wechat-config' }),
  saveWechatPayConfig: (data: Record<string, unknown>) => request<Record<string, unknown>>({ url: '/api/v1/admin/payment/wechat-config', method: 'PUT', data }),
  uploadWechatPem: (certType: 'private_key' | 'platform_cert', file: File) => {
    const fd = new FormData()
    fd.append('cert_type', certType)
    fd.append('file', file)
    return request<Record<string, unknown>>({ url: '/api/v1/admin/payment/wechat-config/upload-pem', method: 'POST', data: fd })
  },
  testWechatPayConfig: () => request<Record<string, unknown>>({ url: '/api/v1/admin/payment/wechat-config/test', method: 'POST' }),
  listPayments: (params: Record<string, unknown>) => request<Paginated>({ url: '/api/v1/admin/finance/payments', params }),

  // 14-16. 售后、退款、运费补偿
  listAfterSales: (params: Record<string, unknown>) => request<Paginated>({ url: '/api/v1/admin/after-sales', params }),
  auditAfterSale: (id: number, data: Record<string, unknown>) => request<null>({ url: `/api/v1/admin/after-sales/${id}/audit`, method: 'POST', data }),
  receiveAfterSale: (id: number) => request<null>({ url: `/api/v1/admin/after-sales/${id}/receive`, method: 'POST' }),
  refundAfterSale: (id: number) => request<null>({ url: `/api/v1/admin/after-sales/${id}/refund`, method: 'POST' }),
  listRefunds: (params: Record<string, unknown>) => request<Paginated>({ url: '/api/v1/admin/finance/refunds', params }),
  listFreightComps: (params: Record<string, unknown>) => request<Paginated>({ url: '/api/v1/admin/freight-compensations', params }),
  payoutFreightComp: (id: number, data: Record<string, unknown>) => request<null>({ url: `/api/v1/admin/freight-compensations/${id}/payout`, method: 'POST', data }),

  // 17. 聚水潭新版 OpenAPI 管理中心 (jst_driver=openapi)
  erpOverview: (env?: string) => request<Record<string, unknown>>({ url: '/api/v1/admin/erp/openapi/overview', params: env ? { env } : {} }),
  erpIntegrations: () => request<Record<string, unknown>>({ url: '/api/v1/admin/erp/openapi/integrations' }),
  erpSaveIntegration: (data: Record<string, unknown>) => request<null>({ url: '/api/v1/admin/erp/openapi/integrations', method: 'PUT', data }),
  erpSaveCredentials: (data: Record<string, unknown>) => request<null>({ url: '/api/v1/admin/erp/openapi/credentials', method: 'PUT', data }),
  erpInitToken: (env: string, code: string) => request<Record<string, unknown>>({ url: '/api/v1/admin/erp/openapi/init-token', method: 'POST', data: { env, code } }),
  erpTestConnection: (env: string) => request<Record<string, unknown>>({ url: '/api/v1/admin/erp/openapi/test-connection', method: 'POST', data: { env } }),
  erpSkuMappings: (params: Record<string, unknown>) => request<Paginated>({ url: '/api/v1/admin/erp/openapi/sku-mappings', params }),
  erpSaveSkuMapping: (data: Record<string, unknown>) => request<Record<string, unknown>>({ url: '/api/v1/admin/erp/openapi/sku-mappings', method: 'POST', data }),
  erpUpdateSkuMapping: (id: number, data: Record<string, unknown>) => request<Record<string, unknown>>({ url: `/api/v1/admin/erp/openapi/sku-mappings/${id}`, method: 'PUT', data }),
  erpToggleSkuMappingStatus: (id: number, sync_status: number) => request<Record<string, unknown>>({ url: `/api/v1/admin/erp/openapi/sku-mappings/${id}/status`, method: 'POST', data: { sync_status } }),
  erpDeleteSkuMapping: (id: number) => request<Record<string, unknown>>({ url: `/api/v1/admin/erp/openapi/sku-mappings/${id}`, method: 'DELETE' }),
  erpTasks: (params: Record<string, unknown>) => request<Paginated>({ url: '/api/v1/admin/erp/openapi/tasks', params }),
  erpTaskDetail: (id: number) => request<Record<string, unknown>>({ url: `/api/v1/admin/erp/openapi/tasks/${id}` }),
  erpWarehouseMappings: () => request<Array<Record<string, unknown>>>({ url: '/api/v1/admin/erp/openapi/warehouse-mappings' }),
  erpSaveWarehouseMapping: (data: Record<string, unknown>) => request<null>({ url: '/api/v1/admin/erp/openapi/warehouse-mappings', method: 'POST', data }),
  erpLogisticsMappings: () => request<Array<Record<string, unknown>>>({ url: '/api/v1/admin/erp/openapi/logistics-mappings' }),
  erpSaveLogisticsMapping: (data: Record<string, unknown>) => request<null>({ url: '/api/v1/admin/erp/openapi/logistics-mappings', method: 'POST', data }),
  erpLogs: (params: Record<string, unknown>) => request<Paginated>({ url: '/api/v1/admin/erp/openapi/logs', params }),
  erpWebhookInbox: (params: Record<string, unknown>) => request<Paginated>({ url: '/api/v1/admin/erp/openapi/webhook-inbox', params }),
  erpInventorySnapshots: (params: Record<string, unknown>) => request<Paginated>({ url: '/api/v1/admin/erp/openapi/inventory-snapshots', params }),
  erpRetryTask: (id: number) => request<Record<string, unknown>>({ url: `/api/v1/admin/erp/openapi/tasks/${id}/retry`, method: 'POST' }),
  erpReplayWebhook: (id: number) => request<Record<string, unknown>>({ url: `/api/v1/admin/erp/openapi/webhook-inbox/${id}/replay`, method: 'POST' }),
  erpTriggerInvSync: (warehouseId: number) => request<Record<string, unknown>>({ url: '/api/v1/admin/erp/openapi/inventory/sync', method: 'POST', data: { warehouse_id: warehouseId } }),
  erpTriggerOutboundReconcile: () => request<Record<string, unknown>>({ url: '/api/v1/admin/erp/openapi/outbound/reconcile', method: 'POST' }),
  erpAlerts: (params: Record<string, unknown>) => request<Paginated>({ url: '/api/v1/admin/erp/openapi/alerts', params }),
  erpResolveAlert: (id: number) => request<null>({ url: `/api/v1/admin/erp/openapi/alerts/${id}/resolve`, method: 'POST' }),

  // 22-25. RBAC、操作日志与动态配置中心
  listAdmins: (params: Record<string, unknown>) => request<Paginated>({ url: '/api/v1/admin/admins', params }),
  createAdmin: (data: Record<string, unknown>) => request<null>({ url: '/api/v1/admin/admins', method: 'POST', data }),
  updateAdmin: (id: number, data: Record<string, unknown>) => request<null>({ url: `/api/v1/admin/admins/${id}`, method: 'PUT', data }),
  listRoles: () => request<Array<Record<string, unknown>>>({ url: '/api/v1/admin/roles' }),
  saveRole: (data: Record<string, unknown>) => request<null>({ url: '/api/v1/admin/roles', method: 'POST', data }),
  updateRole: (id: number, data: Record<string, unknown>) => request<null>({ url: `/api/v1/admin/roles/${id}`, method: 'PUT', data }),
  copyRole: (id: number) => request<Record<string, unknown>>({ url: `/api/v1/admin/roles/${id}/copy`, method: 'POST' }),
  deleteRole: (id: number) => request<null>({ url: `/api/v1/admin/roles/${id}`, method: 'DELETE' }),
  assignRolePermissions: (id: number, permission_ids: number[]) => request<null>({ url: `/api/v1/admin/roles/${id}/permissions`, method: 'PUT', data: { permission_ids } }),
  listPermissions: () => request<Array<Record<string, unknown>>>({ url: '/api/v1/admin/permissions' }),
  resetAdminPassword: (id: number, password: string) => request<null>({ url: `/api/v1/admin/admins/${id}/reset-password`, method: 'POST', data: { password } }),
  listOperationLogs: (params: Record<string, unknown>) => request<Paginated>({ url: '/api/v1/admin/operation-logs', params }),
  listConfigGroups: () => request<Array<{ group: string; label: string; menu: string }>>({ url: '/api/v1/admin/configs/groups' }),
  listConfigs: (group?: string) => request<Array<Record<string, unknown>>>({ url: '/api/v1/admin/configs', params: group ? { group } : {} }),
  batchSaveConfigs: (group: string, items: Record<string, unknown>) => request<null>({ url: '/api/v1/admin/configs/batch', method: 'PUT', data: { group, items } }),
  clearConfigCache: () => request<null>({ url: '/api/v1/admin/configs/cache/clear', method: 'POST' })
}
