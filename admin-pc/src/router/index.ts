import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'
import { useAdminAuthStore } from '@/stores/auth'
import AdminLayout from '@/layout/AdminLayout.vue'

const routes: RouteRecordRaw[] = [
  { path: '/login', name: 'Login', component: () => import('@/views/login/index.vue'), meta: { title: '管理员登录' } },
  {
    path: '/',
    component: AdminLayout,
    redirect: '/dashboard',
    children: [
      { path: 'dashboard', component: () => import('@/views/dashboard/index.vue'), meta: { title: '1. 工作台' } },
      { path: 'stores', component: () => import('@/views/store/StoreList.vue'), meta: { title: '2. 门店管理' } },
      { path: 'stores/audit', component: () => import('@/views/store/StoreAudit.vue'), meta: { title: '3. 门店审核' } },
      { path: 'products', component: () => import('@/views/product/ProductList.vue'), meta: { title: '4. 商品管理' } },
      { path: 'categories', component: () => import('@/views/product/CategoryManage.vue'), meta: { title: '5. 商品分类' } },
      { path: 'skus', component: () => import('@/views/product/SkuManage.vue'), meta: { title: '6. SKU管理' } },
      { path: 'prices', component: () => import('@/views/product/PriceManage.vue'), meta: { title: '7. 商品价格管理' } },
      { path: 'inventory', component: () => import('@/views/inventory/InventoryManage.vue'), meta: { title: '8. 库存管理' } },
      { path: 'picking-lists', component: () => import('@/views/picking/PickingListManage.vue'), meta: { title: '9. 配货清单管理' } },
      { path: 'orders', component: () => import('@/views/order/OrderManage.vue'), meta: { title: '10. 订单管理' } },
      { path: 'payment/wechat', component: () => import('@/views/payment/WechatPayConfig.vue'), meta: { title: '11. 支付管理 -> 微信支付' } },
      { path: 'payment/proxy', component: () => import('@/views/payment/ProxyPayManage.vue'), meta: { title: '12. 代付管理' } },
      { path: 'logistics', component: () => import('@/views/logistics/LogisticsManage.vue'), meta: { title: '13. 物流管理' } },
      { path: 'after-sales', component: () => import('@/views/aftersale/AfterSaleManage.vue'), meta: { title: '14. 售后管理' } },
      { path: 'refunds', component: () => import('@/views/aftersale/RefundManage.vue'), meta: { title: '15. 退款管理' } },
      { path: 'freight-comps', component: () => import('@/views/aftersale/FreightCompManage.vue'), meta: { title: '16. 运费补偿' } },
      { path: 'erp/openapi', component: () => import('@/views/erp/ErpOpenApiCenter.vue'), meta: { title: '17. ERP订单同步管理 (聚水潭新版OpenAPI)' } },
      { path: 'finance/reports', component: () => import('@/views/finance/FinanceReports.vue'), meta: { title: '18. 财务统计' } },
      { path: 'stats/stores', component: () => import('@/views/stats/StorePurchaseStats.vue'), meta: { title: '19. 门店采购统计' } },
      { path: 'stats/products', component: () => import('@/views/stats/ProductSalesStats.vue'), meta: { title: '20. 商品销售统计' } },
      { path: 'notify', component: () => import('@/views/notify/NotifyManage.vue'), meta: { title: '21. 消息通知' } },
      { path: 'system/admins', component: () => import('@/views/system/AdminManage.vue'), meta: { title: '22. 管理员管理' } },
      { path: 'system/roles', component: () => import('@/views/system/RoleManage.vue'), meta: { title: '23. 角色权限' } },
      { path: 'system/logs', component: () => import('@/views/system/OperationLogs.vue'), meta: { title: '24. 操作日志' } },
      { path: 'system/configs', component: () => import('@/views/system/SystemConfigs.vue'), meta: { title: '25. 系统设置' } }
    ]
  }
]

const router = createRouter({ history: createWebHistory('/admin/'), routes })

router.beforeEach(async (to) => {
  const auth = useAdminAuthStore()
  if (to.path === '/login') return true
  if (!auth.isLoggedIn) return '/login'
  if (!auth.profile) {
    try { await auth.fetchProfile() } catch { return '/login' }
  }
  return true
})

export default router
