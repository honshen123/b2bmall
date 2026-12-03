<template>
  <view class="h5-container wb-page">
    <!-- 1. 顶部：工作台标题与当前配货人员信息 -->
    <view class="wb-topbar">
      <view class="wb-brand">
        <text class="wb-title">总部配货工作台</text>
        <view class="wb-staff-row">
          <text class="wb-staff-name">{{ auth.staff?.real_name || '配货专员' }}</text>
          <text v-if="auth.staff?.department" class="wb-staff-dept">{{ auth.staff.department }}</text>
          <text class="wb-date b2b-num">{{ todayStr }}</text>
        </view>
      </view>
      <view class="wb-top-actions">
        <button class="wb-logout-btn" @click="doLogout">退出</button>
      </view>
    </view>

    <!-- 2. 当前选中门店信息卡片 + 切换入口 -->
    <view class="store-hero-card">
      <view class="sh-head">
        <view class="sh-badge-row">
          <text class="sh-badge">当前配货门店</text>
          <DsSyncStatus
            v-if="activeStore.hasStore"
            :status="cartStore.syncStatus"
            :version="cartStore.version"
            :last-sync-at="cartStore.lastSyncAt"
            @retry="cartStore.fetchCart"
          />
        </view>
        <button class="sh-switch-btn" @click="go('/pages/store/select')">
          {{ activeStore.hasStore ? '切换门店' : '选择门店' }}
        </button>
      </view>

      <view v-if="activeStore.current" class="sh-body">
        <text class="sh-name">{{ activeStore.current.store_name }}</text>
        <text class="sh-meta b2b-num">
          {{ activeStore.current.store_code }} · {{ activeStore.current.warehouse_name || '默认主仓' }} · {{ activeStore.current.contact_name }}
        </text>
        <view class="sh-actions">
          <button class="hq-btn-primary sh-primary-btn" @click="go('/pages/picking/catalog')">继续选品配货</button>
          <button class="hq-btn-outline sh-outline-btn" @click="go('/pages/cart/index')">
            配货车 ({{ cartStore.totalQty }})
          </button>
        </view>
      </view>

      <view v-else class="sh-empty">
        <text class="sh-empty-title">尚未绑定配货门店</text>
        <text class="sh-empty-desc">请先选择目标门店，系统将自动隔离并同步该门店的共享购物车。</text>
        <button class="hq-btn-primary sh-primary-btn" @click="go('/pages/store/select')">立即选择合作门店</button>
      </view>
    </view>

    <!-- 3. 待处理配货任务（手机端紧凑单行 3 项指标 + 异常告警条） -->
    <view class="hq-sheet">
      <view class="hq-sheet-head">
        <text class="hq-section-title">待处理配货任务</text>
        <text class="head-link" @click="go('/pages/picking/history')">查看全部 &gt;</text>
      </view>
      <view class="task-metrics">
        <view class="tm-cell" @click="go('/pages/picking/history')">
          <text class="tm-val b2b-num" :class="{ warn: waitConfirmCount > 0 }">
            {{ activeStore.hasStore ? waitConfirmCount : '—' }}
          </text>
          <text class="tm-lbl">待门店确认</text>
        </view>
        <view class="tm-divider" />
        <view class="tm-cell" @click="go('/pages/store/orders')">
          <text class="tm-val b2b-num" :class="{ primary: waitPayCount > 0 }">
            {{ activeStore.hasStore ? waitPayCount : '—' }}
          </text>
          <text class="tm-lbl">待付款配货单</text>
        </view>
        <view class="tm-divider" />
        <view class="tm-cell" @click="go('/pages/picking/history')">
          <text class="tm-val b2b-num" :class="abnormalCount > 0 ? 'err' : 'ok'">
            {{ activeStore.hasStore ? abnormalCount : '—' }}
          </text>
          <text class="tm-lbl">配货异常/缺货</text>
        </view>
      </view>
    </view>

    <DsAlertBanner
      v-if="abnormalCount > 0"
      tone="warning"
      :title="`存在 ${abnormalCount} 条配货异常或待门店重确认清单`"
      description="请进入配货历史处理缺货替换，避免影响当日 16:00 截单。"
    />

    <!-- 4. 精简经营数据（不堆叠 6 张大卡，聚焦 2 组核心协同实时数） -->
    <view class="compact-kpi-row">
      <DsKpiCard
        label="当前配货车"
        :value="activeStore.hasStore ? `${cartStore.totalQty} 件` : '—'"
        :hint="activeStore.hasStore ? `预估 ${formatCurrency(cartStore.totalAmount)}` : '请先选择门店'"
        tone="primary"
        clickable
        @click="go('/pages/cart/index')"
      />
      <DsKpiCard
        label="已完成转单 / 门店池"
        :value="activeStore.hasStore ? `${completedPickingCount} / ${stores.length}` : `${stores.length} 家`"
        :hint="activeStore.hasStore ? '已转单数 / 可配门店' : '当前可协同合作门店'"
        tone="success"
        clickable
        @click="go('/pages/picking/history')"
      />
    </view>

    <!-- 平板端自动双栏：左侧最近记录，右侧快捷操作与常用门店 -->
    <view class="tablet-split-main">
      <!-- 5. 最近配货记录 -->
      <view class="hq-sheet">
        <view class="hq-sheet-head">
          <text class="hq-section-title">最近配货记录</text>
          <text class="head-link" @click="go('/pages/picking/history')">全部记录 &gt;</text>
        </view>
        <view class="sheet-body">
          <DsStateBlock
            :loading="loading"
            :empty="!loading && (!activeStore.hasStore || pickingLists.length === 0)"
            :empty-title="activeStore.hasStore ? '当前门店暂无配货记录' : '尚未选择配货门店'"
            :empty-desc="activeStore.hasStore ? '可点击「继续选品配货」创建清单' : '请先选择一个合作门店'"
          >
            <view v-for="pl in pickingLists.slice(0, 5)" :key="pl.id" class="task-row" @click="go('/pages/picking/history')">
              <view class="t-left">
                <view class="t-top">
                  <text class="t-no b2b-num">{{ pl.list_no }}</text>
                  <text class="t-ver">v{{ pl.version }}</text>
                </view>
                <text class="t-meta b2b-num">
                  {{ pl.items.length }} 款 · {{ formatDateTime(pl.created_at) }}
                </text>
              </view>
              <view class="t-right">
                <text class="t-amt b2b-num">{{ formatCurrency(pl.total_amount) }}</text>
                <DsStatusTag :status="pl.need_reconfirm ? 'WAIT_RECONFIRM' : pl.status" group="picking" />
              </view>
            </view>
          </DsStateBlock>
        </view>
      </view>

      <!-- 快捷操作入口 -->
      <view class="hq-sheet">
        <view class="hq-sheet-head">
          <text class="hq-section-title">快捷操作入口</text>
        </view>
        <view class="quick-grid">
          <button class="q-cell" @click="go('/pages/store/select')">
            <DsIcon name="store" size="sm" color="#2457A7" />
            <text class="q-t">门店选择</text>
          </button>
          <button v-if="auth.hasPerm('h5:picking:cart')" class="q-cell" @click="go('/pages/picking/catalog')">
            <DsIcon name="box" size="sm" color="#2457A7" />
            <text class="q-t">选品配货</text>
          </button>
          <button class="q-cell" @click="go('/pages/cart/index')">
            <DsIcon name="cart" size="sm" color="#2457A7" />
            <text class="q-t">共享配货车</text>
          </button>
          <button class="q-cell" @click="go('/pages/picking/history')">
            <DsIcon name="history" size="sm" color="#2457A7" />
            <text class="q-t">配货历史</text>
          </button>
          <button v-if="auth.hasPerm('h5:order:view')" class="q-cell" @click="go('/pages/store/orders')">
            <DsIcon name="clipboard" size="sm" color="#2457A7" />
            <text class="q-t">门店订单</text>
          </button>
          <button v-if="auth.hasPerm('h5:stats:view')" class="q-cell" @click="go('/pages/store/stats')">
            <DsIcon name="chart" size="sm" color="#2457A7" />
            <text class="q-t">采购看板</text>
          </button>
        </view>
      </view>
    </view>
  </view>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { h5Api } from '@/api/h5'
import { useHqAuthStore } from '@/stores/auth'
import { useActiveStoreStore } from '@/stores/activeStore'
import { useHqCartStore } from '@/stores/cart'
import { formatCurrency, formatDateTime } from '@/utils/format'
import type { PickingListRecord, StoreSummary } from '@/types/models'
import DsKpiCard from '@/components/DsKpiCard.vue'
import DsSyncStatus from '@/components/DsSyncStatus.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'
import DsStateBlock from '@/components/DsStateBlock.vue'
import DsAlertBanner from '@/components/DsAlertBanner.vue'
import DsIcon from '@/components/DsIcon.vue'

const auth = useHqAuthStore()
const activeStore = useActiveStoreStore()
const cartStore = useHqCartStore()

const stores = ref<StoreSummary[]>([])
const pickingLists = ref<PickingListRecord[]>([])
const loading = ref(false)

const todayStr = new Date().toISOString().slice(0, 10)

const waitConfirmCount = computed(() =>
  pickingLists.value.filter((p) => ['SUBMITTED', 'PUBLISHED', 'WAIT_RECONFIRM'].includes(p.status) || p.need_reconfirm).length
)
const waitPayCount = computed(() =>
  pickingLists.value.filter((p) => ['CONFIRMED', 'WAIT_PAY'].includes(p.status)).length
)
const abnormalCount = computed(() =>
  pickingLists.value.filter((p) => p.status === 'ABNORMAL' || p.need_reconfirm || p.items.some((i) => i.is_out_of_stock)).length
)
const completedPickingCount = computed(() =>
  pickingLists.value.filter((p) => ['PAID', 'CONVERTED', 'COMPLETED'].includes(p.status)).length
)

function go(url: string) {
  if (!activeStore.hasStore && !['/pages/store/select', '/pages/workbench/index'].includes(url)) {
    uni.showToast({ title: '请先选择目标配货门店', icon: 'none' })
    uni.navigateTo({ url: '/pages/store/select' })
    return
  }
  uni.navigateTo({ url })
}

async function doLogout() {
  await auth.logout()
  cartStore.reset()
  uni.reLaunch({ url: '/pages/auth/login' })
}

onMounted(async () => {
  if (!auth.isLoggedIn) {
    uni.reLaunch({ url: '/pages/auth/login' })
    return
  }
  loading.value = true
  try {
    const res = await h5Api.listStores('')
    stores.value = res.list
    if (activeStore.storeId) {
      const [, pls] = await Promise.all([
        cartStore.fetchCart(),
        h5Api.listPickingLists(activeStore.storeId)
      ])
      pickingLists.value = pls
    }
  } finally {
    loading.value = false
  }
})
</script>

<style scoped lang="scss">
.wb-page { padding: 20rpx 24rpx 48rpx; }

.wb-topbar {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 16rpx;
  margin-bottom: 20rpx;
}
.wb-brand { flex: 1; min-width: 0; }
.wb-title { display: block; font-size: 40rpx; font-weight: 700; color: var(--ds-text-primary); line-height: 1.25; }
.wb-staff-row { display: flex; flex-wrap: wrap; align-items: center; gap: 10rpx; margin-top: 8rpx; }
.wb-staff-name { font-size: 24rpx; font-weight: 600; color: var(--ds-primary); }
.wb-staff-dept {
  font-size: 21rpx;
  color: var(--ds-text-secondary);
  background: var(--ds-bg-card);
  border: 1rpx solid var(--ds-border);
  padding: 2rpx 12rpx;
  border-radius: var(--ds-radius-pill);
}
.wb-date { font-size: 22rpx; color: var(--ds-text-muted); }
.wb-logout-btn {
  height: 64rpx;
  line-height: 64rpx;
  padding: 0 22rpx;
  font-size: 24rpx;
  font-weight: 600;
  color: var(--ds-text-secondary);
  background: var(--ds-bg-card);
  border: 1rpx solid var(--ds-border);
  border-radius: var(--ds-radius-md);
  margin: 0;
}

.store-hero-card {
  background: var(--ds-bg-card);
  border: 1rpx solid var(--ds-border);
  border-top: 6rpx solid var(--ds-primary);
  border-radius: var(--ds-radius-lg);
  padding: 24rpx;
  margin-bottom: 18rpx;
  box-shadow: var(--ds-shadow-xs);
}
.sh-head { display: flex; justify-content: space-between; align-items: center; gap: 12rpx; margin-bottom: 14rpx; }
.sh-badge-row { display: flex; align-items: center; flex-wrap: wrap; gap: 10rpx; min-width: 0; }
.sh-badge {
  font-size: 21rpx;
  font-weight: 700;
  color: var(--ds-primary);
  background: var(--ds-primary-light);
  padding: 4rpx 14rpx;
  border-radius: var(--ds-radius-sm);
}
.sh-switch-btn {
  height: 64rpx;
  line-height: 64rpx;
  padding: 0 20rpx;
  font-size: 23rpx;
  font-weight: 600;
  color: var(--ds-primary);
  background: var(--ds-primary-light);
  border: none;
  border-radius: var(--ds-radius-md);
  margin: 0;
  flex-shrink: 0;
}
.sh-name { display: block; font-size: 34rpx; font-weight: 700; color: var(--ds-text-primary); line-height: 1.3; }
.sh-meta { display: block; font-size: 23rpx; color: var(--ds-text-secondary); margin-top: 6rpx; }
.sh-actions { display: flex; gap: 14rpx; margin-top: 20rpx; }
.sh-primary-btn { flex: 1.3; margin: 0; }
.sh-outline-btn { flex: 1; margin: 0; height: var(--ds-ctrl-h-lg); line-height: calc(var(--ds-ctrl-h-lg) - 3rpx); }
.sh-empty-title { display: block; font-size: 30rpx; font-weight: 700; color: var(--ds-text-primary); }
.sh-empty-desc { display: block; font-size: 24rpx; color: var(--ds-text-secondary); margin: 8rpx 0 18rpx; }

.task-metrics {
  display: flex;
  align-items: center;
  padding: 22rpx 12rpx;
}
.tm-cell { flex: 1; text-align: center; padding: 6rpx 0; }
.tm-divider { width: 1rpx; height: 48rpx; background: var(--ds-border); }
.tm-val { display: block; font-size: 38rpx; font-weight: 700; color: var(--ds-text-primary); line-height: 1.2; }
.tm-val.primary { color: var(--ds-primary); }
.tm-val.warn { color: var(--ds-warning); }
.tm-val.err { color: var(--ds-danger); }
.tm-val.ok { color: var(--ds-success); }
.tm-lbl { display: block; font-size: 22rpx; color: var(--ds-text-secondary); margin-top: 6rpx; }

.compact-kpi-row {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 14rpx;
  margin-bottom: 18rpx;
}

.head-link { font-size: 23rpx; color: var(--ds-primary); font-weight: 600; }
.sheet-body { padding: 14rpx 22rpx 20rpx; }
.task-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 14rpx;
  padding: 18rpx 0;
  border-bottom: 1rpx solid var(--ds-border);
}
.task-row:last-child { border-bottom: none; padding-bottom: 4rpx; }
.t-left { flex: 1; min-width: 0; }
.t-top { display: flex; align-items: center; gap: 8rpx; }
.t-no { font-size: 26rpx; font-weight: 700; color: var(--ds-text-primary); }
.t-ver { font-size: 20rpx; color: var(--ds-primary); background: var(--ds-primary-light); padding: 2rpx 10rpx; border-radius: var(--ds-radius-sm); font-weight: 600; }
.t-meta { display: block; font-size: 22rpx; color: var(--ds-text-secondary); margin-top: 4rpx; }
.t-right { display: flex; flex-direction: column; align-items: flex-end; gap: 6rpx; flex-shrink: 0; }
.t-amt { font-size: 27rpx; font-weight: 700; color: var(--ds-text-primary); }

.quick-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12rpx; padding: 18rpx; }
.q-cell {
  min-height: 112rpx;
  background: var(--ds-bg-subtle);
  border: 1rpx solid var(--ds-border);
  border-radius: var(--ds-radius-md);
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 10rpx;
  padding: 14rpx 8rpx;
  margin: 0;
  line-height: 1.2;
}
.q-cell:active { background: var(--ds-primary-light); border-color: var(--ds-primary); }
.q-t { font-size: 24rpx; font-weight: 600; color: var(--ds-text-primary); }
</style>
