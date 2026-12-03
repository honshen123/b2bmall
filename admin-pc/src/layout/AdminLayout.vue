<template>
  <el-container class="admin-shell">
    <!-- 深海军蓝企业级侧边栏（统一 16px 线性 SVG 图标 + 分组标题 + 左侧激活指示条） -->
    <el-aside :width="collapsed ? '64px' : '232px'" class="sidebar">
      <div class="logo" @click="router.push('/dashboard')">
        <span class="logo-mark" aria-hidden="true">
          <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z" />
            <polyline points="3.27 6.96 12 12.01 20.73 6.96" />
            <line x1="12" y1="22.08" x2="12" y2="12" />
          </svg>
        </span>
        <div v-if="!collapsed" class="logo-text">
          <div class="logo-name">B2B Mall</div>
          <div class="logo-sub">供应链订货 ERP</div>
        </div>
      </div>

      <el-scrollbar class="menu-scroll">
        <el-menu
          :default-active="route.path"
          :collapse="collapsed"
          :collapse-transition="false"
          router
          class="side-menu"
        >
          <div v-if="!collapsed" class="menu-group-label">经营总览</div>
          <el-menu-item index="/dashboard">
            <svg class="nav-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/></svg>
            <template #title>工作台</template>
          </el-menu-item>

          <div v-if="!collapsed" class="menu-group-label">渠道与商品</div>
          <el-sub-menu index="grp-store">
            <template #title>
              <svg class="nav-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l2-5h14l2 5"/><path d="M3 9v11a1 1 0 0 0 1 1h16a1 1 0 0 0 1-1V9"/><path d="M9 21v-6h6v6"/></svg>
              <span>门店管理</span>
            </template>
            <el-menu-item index="/stores">门店列表</el-menu-item>
            <el-menu-item index="/stores/audit">门店审核</el-menu-item>
          </el-sub-menu>

          <el-sub-menu index="grp-product">
            <template #title>
              <svg class="nav-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg>
              <span>商品与库存</span>
            </template>
            <el-menu-item index="/products">商品管理</el-menu-item>
            <el-menu-item index="/categories">商品分类</el-menu-item>
            <el-menu-item index="/skus">SKU 管理</el-menu-item>
            <el-menu-item index="/prices">门店协议价</el-menu-item>
            <el-menu-item index="/inventory">库存管理</el-menu-item>
          </el-sub-menu>

          <div v-if="!collapsed" class="menu-group-label">履约与结算</div>
          <el-sub-menu index="grp-order">
            <template #title>
              <svg class="nav-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/><line x1="9" y1="12" x2="15" y2="12"/><line x1="9" y1="16" x2="13" y2="16"/></svg>
              <span>配货与订单</span>
            </template>
            <el-menu-item index="/picking-lists">配货工作台</el-menu-item>
            <el-menu-item index="/orders">订单管理</el-menu-item>
            <el-menu-item index="/logistics">物流管理</el-menu-item>
          </el-sub-menu>

          <el-sub-menu index="grp-payment">
            <template #title>
              <svg class="nav-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>
              <span>支付管理</span>
            </template>
            <el-menu-item index="/payment/wechat">微信支付</el-menu-item>
            <el-menu-item index="/payment/proxy">代付管理</el-menu-item>
          </el-sub-menu>

          <el-sub-menu index="grp-aftersale">
            <template #title>
              <svg class="nav-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
              <span>售后与退款</span>
            </template>
            <el-menu-item index="/after-sales">售后管理</el-menu-item>
            <el-menu-item index="/refunds">退款管理</el-menu-item>
            <el-menu-item index="/freight-comps">运费补偿</el-menu-item>
          </el-sub-menu>

          <div v-if="!collapsed" class="menu-group-label">集成与系统</div>
          <el-sub-menu index="grp-erp">
            <template #title>
              <svg class="nav-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/></svg>
              <span>ERP 集成</span>
            </template>
            <el-menu-item index="/erp/openapi">聚水潭 ERP 中心</el-menu-item>
          </el-sub-menu>

          <el-sub-menu index="grp-stats">
            <template #title>
              <svg class="nav-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
              <span>财务与报表</span>
            </template>
            <el-menu-item index="/finance/reports">财务统计</el-menu-item>
            <el-menu-item index="/stats/stores">门店采购统计</el-menu-item>
            <el-menu-item index="/stats/products">商品销售统计</el-menu-item>
          </el-sub-menu>

          <el-sub-menu index="grp-system">
            <template #title>
              <svg class="nav-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9c.26.604.852.997 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
              <span>系统管理</span>
            </template>
            <el-menu-item index="/notify">消息通知</el-menu-item>
            <el-menu-item index="/system/admins">管理员管理</el-menu-item>
            <el-menu-item index="/system/roles">角色权限</el-menu-item>
            <el-menu-item index="/system/logs">操作日志</el-menu-item>
            <el-menu-item index="/system/configs">系统配置</el-menu-item>
          </el-sub-menu>
        </el-menu>
      </el-scrollbar>
    </el-aside>

    <el-container class="right-shell">
      <el-header class="top-header">
        <div class="header-left">
          <button class="icon-toggle" @click="collapsed = !collapsed" :title="collapsed ? '展开菜单' : '收起菜单'">
            <svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
          </button>
          <span class="v-divider" />
          <el-breadcrumb separator="/" class="header-breadcrumb">
            <el-breadcrumb-item :to="{ path: '/dashboard' }">供应链后台</el-breadcrumb-item>
            <el-breadcrumb-item v-if="currentMenuGroup">{{ currentMenuGroup }}</el-breadcrumb-item>
            <el-breadcrumb-item>{{ cleanTitle(String(route.meta.title || '工作台')) }}</el-breadcrumb-item>
          </el-breadcrumb>
        </div>

        <div class="header-right">
          <el-select
            v-model="quickJump"
            filterable
            clearable
            size="default"
            placeholder="快速跳转功能菜单..."
            class="global-search"
            @change="handleQuickJump"
          >
            <el-option
              v-for="item in menuDirectory"
              :key="item.path"
              :label="`${item.group} · ${item.title}`"
              :value="item.path"
            />
          </el-select>

          <button
            class="header-pill-btn"
            :class="`erp-${erpState}`"
            title="点击前往聚水潭 ERP 同步中心"
            @click="router.push('/erp/openapi')"
          >
            <span class="live-dot" />
            <span>{{ erpPillLabel }}</span>
          </button>

          <button class="header-icon-btn" title="消息通知" @click="router.push('/notify')">
            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 1 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
          </button>

          <el-dropdown @command="onUserCommand">
            <div class="user-pill">
              <span class="avatar">{{ userInitial }}</span>
              <div class="user-meta">
                <span class="admin-name">{{ auth.profile?.real_name || auth.profile?.username || '管理员' }}</span>
                <span class="admin-role">{{ auth.profile?.is_super === 1 ? '超级管理员' : '运营专员' }}</span>
              </div>
            </div>
            <template #dropdown>
              <el-dropdown-menu>
                <el-dropdown-item command="configs">系统设置</el-dropdown-item>
                <el-dropdown-item command="logs">操作日志</el-dropdown-item>
                <el-dropdown-item divided command="logout">退出登录</el-dropdown-item>
              </el-dropdown-menu>
            </template>
          </el-dropdown>
        </div>
      </el-header>

      <div class="tabs-bar">
        <div class="tabs-list">
          <div
            v-for="t in visitedTabs"
            :key="t.path"
            class="page-tab"
            :class="{ active: route.path === t.path }"
            @click="router.push(t.path)"
          >
            <span class="tab-label">{{ t.title }}</span>
            <span v-if="t.path !== '/dashboard'" class="tab-close" @click.stop="closeTab(t.path)">×</span>
          </div>
        </div>
        <button v-if="visitedTabs.length > 2" class="tabs-clear-btn" @click="closeOtherTabs">关闭其他</button>
      </div>

      <el-main class="main-view">
        <router-view />
      </el-main>
    </el-container>
  </el-container>
</template>

<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAdminAuthStore } from '@/stores/auth'
import { adminApi } from '@/api/admin'

const route = useRoute()
const router = useRouter()
const auth = useAdminAuthStore()

const collapsed = ref(false)
const quickJump = ref('')
const erpState = ref<'ok' | 'warn' | 'unknown'>('unknown')
const erpFailCount = ref(0)

const menuDirectory = [
  { path: '/dashboard', group: '经营总览', title: '工作台' },
  { path: '/stores', group: '门店管理', title: '门店列表' },
  { path: '/stores/audit', group: '门店管理', title: '门店审核' },
  { path: '/products', group: '商品与库存', title: '商品管理' },
  { path: '/categories', group: '商品与库存', title: '商品分类' },
  { path: '/skus', group: '商品与库存', title: 'SKU 管理' },
  { path: '/prices', group: '商品与库存', title: '门店协议价' },
  { path: '/inventory', group: '商品与库存', title: '库存管理' },
  { path: '/picking-lists', group: '配货与订单', title: '配货工作台' },
  { path: '/orders', group: '配货与订单', title: '订单管理' },
  { path: '/logistics', group: '配货与订单', title: '物流管理' },
  { path: '/payment/wechat', group: '支付管理', title: '微信支付' },
  { path: '/payment/proxy', group: '支付管理', title: '代付管理' },
  { path: '/after-sales', group: '售后与退款', title: '售后管理' },
  { path: '/refunds', group: '售后与退款', title: '退款管理' },
  { path: '/freight-comps', group: '售后与退款', title: '运费补偿' },
  { path: '/erp/openapi', group: 'ERP 集成', title: '聚水潭 ERP 中心' },
  { path: '/finance/reports', group: '财务与报表', title: '财务统计' },
  { path: '/stats/stores', group: '财务与报表', title: '门店采购统计' },
  { path: '/stats/products', group: '财务与报表', title: '商品销售统计' },
  { path: '/notify', group: '系统管理', title: '消息通知' },
  { path: '/system/admins', group: '系统管理', title: '管理员管理' },
  { path: '/system/roles', group: '系统管理', title: '角色权限' },
  { path: '/system/logs', group: '系统管理', title: '操作日志' },
  { path: '/system/configs', group: '系统管理', title: '系统配置' }
]

const visitedTabs = ref<Array<{ path: string; title: string }>>([{ path: '/dashboard', title: '工作台' }])

const userInitial = computed(() => (auth.profile?.real_name || auth.profile?.username || 'A').slice(0, 1).toUpperCase())
const currentMenuGroup = computed(() => {
  const hit = menuDirectory.find((m) => m.path === route.path)
  return hit && hit.path !== '/dashboard' ? hit.group : ''
})
const erpPillLabel = computed(() => {
  if (erpState.value === 'warn') return `ERP 异常 (${erpFailCount.value})`
  if (erpState.value === 'ok') return 'ERP 已连接'
  return 'ERP 监控'
})

function cleanTitle(raw: string): string {
  return raw.replace(/^\d+\.\s*/, '')
}

async function refreshErpStatus() {
  try {
    const ov = await adminApi.erpOverview()
    const fails = Number((ov as Record<string, unknown>)?.last_24h_failures ?? (ov as Record<string, unknown>)?.failed_count ?? 0)
    const driverErr = (ov as Record<string, unknown>)?.driver_status === 'ERROR'
    erpFailCount.value = fails
    erpState.value = driverErr || fails > 0 ? 'warn' : 'ok'
  } catch {
    erpState.value = 'unknown'
  }
}

onMounted(() => {
  if (typeof window !== 'undefined' && window.innerWidth <= 1280) {
    collapsed.value = true
  }
  refreshErpStatus()
})

watch(
  () => route.path,
  (p) => {
    if (!p || p === '/login') return
    if (!visitedTabs.value.some((t) => t.path === p)) {
      visitedTabs.value.push({ path: p, title: cleanTitle(String(route.meta.title || p)) })
      if (visitedTabs.value.length > 10) visitedTabs.value.splice(1, 1)
    }
  },
  { immediate: true }
)

function closeTab(path: string) {
  const idx = visitedTabs.value.findIndex((t) => t.path === path)
  if (idx === -1) return
  visitedTabs.value.splice(idx, 1)
  if (route.path === path) {
    router.push(visitedTabs.value[Math.max(0, idx - 1)]?.path || '/dashboard')
  }
}

function closeOtherTabs() {
  visitedTabs.value = visitedTabs.value.filter((t) => t.path === '/dashboard' || t.path === route.path)
}

function handleQuickJump(path: string) {
  if (!path) return
  router.push(path)
  quickJump.value = ''
}

async function onUserCommand(cmd: string) {
  if (cmd === 'configs') return router.push('/system/configs')
  if (cmd === 'logs') return router.push('/system/logs')
  if (cmd === 'logout') {
    await auth.logout()
    router.replace('/login')
  }
}
</script>

<style scoped lang="scss">
.admin-shell { height: 100vh; background: var(--ds-bg-page); overflow: hidden; }
.sidebar {
  background: linear-gradient(180deg, var(--ds-sidebar-bg) 0%, var(--ds-sidebar-sub-bg) 100%);
  border-right: 1px solid var(--ds-sidebar-border);
  display: flex;
  flex-direction: column;
  transition: width 0.2s ease;
  overflow: hidden;
  flex-shrink: 0;
}
.logo {
  height: 64px;
  padding: 0 16px;
  display: flex;
  align-items: center;
  gap: 11px;
  border-bottom: 1px solid var(--ds-sidebar-border);
  cursor: pointer;
  flex-shrink: 0;
}
.logo-mark {
  width: 36px;
  height: 36px;
  border-radius: var(--ds-radius-md);
  background: linear-gradient(135deg, var(--ds-primary) 0%, var(--ds-primary-dark) 100%);
  color: #FFFFFF;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.22);
}
.logo-name { font-size: 15px; font-weight: 700; color: #FFFFFF; line-height: 1.2; white-space: nowrap; letter-spacing: -0.2px; }
.logo-sub { font-size: 11px; color: rgba(255, 255, 255, 0.58); margin-top: 2px; white-space: nowrap; }
.menu-scroll { flex: 1; }
.menu-group-label {
  padding: 12px 12px 4px;
  font-size: 11px;
  font-weight: 600;
  color: rgba(255, 255, 255, 0.42);
  letter-spacing: 0.4px;
}
.side-menu {
  border-right: none;
  padding: 4px 8px 16px;
  background: transparent;
  --el-menu-bg-color: transparent;
  --el-menu-hover-bg-color: var(--ds-sidebar-hover);
  --el-menu-text-color: var(--ds-sidebar-text);
  --el-menu-active-color: #FFFFFF;
}
.nav-svg { width: 16px; height: 16px; margin-right: 10px; flex-shrink: 0; opacity: 0.78; transition: opacity 0.14s ease; }
:deep(.el-menu-item:hover) .nav-svg, :deep(.el-menu-item.is-active) .nav-svg, :deep(.el-sub-menu__title:hover) .nav-svg { opacity: 1; }

:deep(.el-menu),
:deep(.el-menu--inline) {
  background: transparent !important;
}
:deep(.el-menu--inline) {
  background: var(--ds-sidebar-sub-bg) !important;
  border-radius: var(--ds-radius-md);
  margin: 2px 0 6px;
  padding: 4px 0;
}
:deep(.el-menu-item),
:deep(.el-sub-menu__title) {
  height: 40px;
  line-height: 40px;
  border-radius: var(--ds-radius-md);
  margin-bottom: 2px;
  transition: background-color 0.14s ease, color 0.14s ease;
  color: var(--ds-sidebar-text);
  font-size: 13px;
  font-weight: 500;
}
:deep(.el-menu-item.is-active) {
  position: relative;
  background: linear-gradient(90deg, var(--ds-primary) 0%, var(--ds-primary-hover) 100%) !important;
  color: #FFFFFF !important;
  font-weight: 600;
}
:deep(.el-menu-item.is-active)::before {
  content: '';
  position: absolute;
  left: 0;
  top: 8px;
  bottom: 8px;
  width: 3px;
  border-radius: 0 3px 3px 0;
  background: var(--ds-primary-light);
}
:deep(.el-menu-item:hover),
:deep(.el-sub-menu__title:hover) {
  background: var(--ds-sidebar-hover) !important;
  color: #FFFFFF !important;
}

.right-shell { min-width: 0; display: flex; flex-direction: column; overflow: hidden; }
.top-header {
  height: 56px;
  background: var(--ds-bg-card);
  border-bottom: 1px solid var(--ds-border);
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 0 20px;
  gap: 12px;
  flex-shrink: 0;
}
.header-left { display: flex; align-items: center; gap: 10px; min-width: 0; overflow: hidden; }
.header-breadcrumb { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.icon-toggle {
  width: 32px;
  height: 32px;
  border-radius: var(--ds-radius-md);
  border: 1px solid var(--ds-border);
  background: var(--ds-bg-card);
  color: var(--ds-text-secondary);
  display: inline-flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  flex-shrink: 0;
}
.icon-toggle:hover { background: var(--ds-primary-light); color: var(--ds-primary); border-color: var(--ds-primary); }
.v-divider { width: 1px; height: 16px; background: var(--ds-border); flex-shrink: 0; }
.header-right { display: flex; align-items: center; gap: 10px; flex-shrink: 0; }
.global-search { width: 210px; }
.header-pill-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  height: 32px;
  padding: 0 12px;
  border-radius: var(--ds-radius-pill);
  border: 1px solid var(--ds-border);
  background: var(--ds-bg-subtle);
  color: var(--ds-text-secondary);
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  white-space: nowrap;
}
.header-pill-btn.erp-ok {
  border-color: rgba(22, 163, 106, 0.28);
  background: var(--ds-success-bg);
  color: var(--ds-success);
}
.header-pill-btn.erp-warn {
  border-color: rgba(220, 76, 76, 0.3);
  background: var(--ds-danger-bg);
  color: var(--ds-danger);
}
.header-pill-btn .live-dot { width: 7px; height: 7px; border-radius: 50%; background: currentColor; }
.header-icon-btn {
  width: 32px;
  height: 32px;
  border-radius: var(--ds-radius-md);
  border: 1px solid var(--ds-border);
  background: var(--ds-bg-card);
  color: var(--ds-text-secondary);
  display: inline-flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
}
.header-icon-btn:hover { background: var(--ds-primary-light); color: var(--ds-primary); border-color: var(--ds-primary); }
.user-pill {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 3px 10px 3px 4px;
  border-radius: var(--ds-radius-pill);
  border: 1px solid var(--ds-border);
  background: var(--ds-bg-subtle);
  cursor: pointer;
}
.avatar {
  width: 26px;
  height: 26px;
  border-radius: 50%;
  background: var(--ds-primary);
  color: #FFFFFF;
  font-size: 12px;
  font-weight: 700;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}
.user-meta { display: flex; flex-direction: column; line-height: 1.15; }
.admin-name { font-size: 12px; font-weight: 600; color: var(--ds-text-primary); white-space: nowrap; }
.admin-role { font-size: 10px; color: var(--ds-text-muted); white-space: nowrap; }

.tabs-bar {
  background: var(--ds-bg-card);
  border-bottom: 1px solid var(--ds-border);
  padding: 0 20px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-shrink: 0;
}
.tabs-list { display: flex; align-items: center; gap: 4px; overflow-x: auto; min-width: 0; }
.page-tab {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  height: 38px;
  padding: 0 14px;
  border-bottom: 2px solid transparent;
  background: transparent;
  color: var(--ds-text-secondary);
  font-size: 12px;
  font-weight: 500;
  cursor: pointer;
  white-space: nowrap;
  transition: background-color 0.14s ease, color 0.14s ease;
}
.page-tab:hover { background: var(--ds-bg-subtle); color: var(--ds-text-primary); }
.page-tab.active {
  background: var(--ds-primary-light);
  border-bottom-color: var(--ds-primary);
  color: var(--ds-primary);
  font-weight: 600;
}
.tab-close { font-size: 14px; line-height: 1; opacity: 0.6; }
.tab-close:hover { opacity: 1; color: var(--ds-danger); }
.tabs-clear-btn {
  border: none;
  background: transparent;
  color: var(--ds-text-muted);
  font-size: 12px;
  cursor: pointer;
  white-space: nowrap;
  flex-shrink: 0;
}
.tabs-clear-btn:hover { color: var(--ds-primary); }
.main-view { padding: 18px 20px 32px; overflow-y: auto; overflow-x: hidden; background: var(--ds-bg-page); min-width: 0; }

@media (max-width: 1366px) {
  .global-search { width: 170px; }
  .top-header { padding: 0 16px; }
  .tabs-bar { padding: 0 16px; }
  .main-view { padding: 14px 16px 28px; }
}

@media (max-width: 1280px) {
  .global-search { width: 148px; }
  .admin-role { display: none; }
}
</style>
