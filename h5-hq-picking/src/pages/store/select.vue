<template>
  <view class="h5-container select-page">
    <DsPageHeader
      eyebrow="门店上下文"
      title="选择目标配货门店"
      subtitle="切换门店前需二次确认，系统将自动隔离并重载该门店的共享购物车"
    >
      <template #actions>
        <button v-if="activeStore.hasStore" class="hq-btn-ghost back-btn" @click="goWorkbench">返回工作台</button>
      </template>
    </DsPageHeader>

    <view class="scope-guard-tip">仅展示您已获授权的合作门店；切换门店受后端 StoreIsolationMiddleware 严格校验，严禁越权串店操作。</view>

    <!-- 吸顶搜索框与等级筛选 -->
    <view class="filter-band">
      <view class="search-box">
        <input
          v-model="keyword"
          placeholder="搜索门店名称 / 编码 / 联系人 / 电话"
          class="hq-input input"
          @confirm="loadStores"
        />
        <button class="hq-btn-primary s-btn" @click="loadStores">搜索</button>
      </view>

      <scroll-view v-if="levelOptions.length > 0" scroll-x class="level-bar">
        <text class="level-pill" :class="{ active: selectedLevel === 'ALL' }" @click="selectedLevel = 'ALL'">
          全部 ({{ stores.length }})
        </text>
        <text
          v-for="lv in levelOptions"
          :key="lv"
          class="level-pill"
          :class="{ active: selectedLevel === lv }"
          @click="selectedLevel = lv"
        >
          {{ lv }}
        </text>
      </scroll-view>
    </view>

    <!-- 最近配货 / 常用门店快捷分组（基于真实历史切换门店，无 Mock） -->
    <view v-if="recentStores.length > 0 && !keyword.trim()" class="recent-section">
      <text class="group-title">最近配货 / 常用门店</text>
      <scroll-view scroll-x class="recent-scroll">
        <view
          v-for="rs in recentStores"
          :key="rs.id"
          class="recent-chip"
          :class="{ current: activeStore.storeId === rs.id }"
          @click="requestSelectStore(rs)"
        >
          <text class="rc-name">{{ rs.store_name }}</text>
          <text class="rc-code b2b-num">{{ rs.store_code }} · {{ rs.warehouse_name || '主仓' }}</text>
        </view>
      </scroll-view>
    </view>

    <DsStateBlock
      :loading="loading && stores.length === 0"
      :error="errorMsg"
      :empty="!loading && filteredStores.length === 0"
      empty-title="未查询到匹配门店"
      empty-desc="请尝试更换门店名称、编码或清空筛选条件"
      @retry="loadStores"
    >
      <text class="group-title">全部合作门店 ({{ filteredStores.length }})</text>
      <view class="tablet-grid-2">
        <view
          v-for="s in filteredStores"
          :key="s.id"
          class="hq-card store-item"
          :class="{ current: activeStore.storeId === s.id }"
          @click="requestSelectStore(s)"
        >
          <view class="top">
            <view class="title-wrap">
              <text class="name">{{ s.store_name }}</text>
              <text class="code b2b-num">{{ s.store_code }}</text>
            </view>
            <DsStatusTag
              :label="activeStore.storeId === s.id ? '当前配货中' : '正常合作'"
              :tone="activeStore.storeId === s.id ? 'info' : 'success'"
            />
          </view>

          <view class="info-grid">
            <view class="meta-row">
              <text class="meta-k">联系人</text>
              <text class="meta-v b2b-num">{{ s.contact_name }} ({{ s.contact_mobile }})</text>
            </view>
            <view class="meta-row">
              <text class="meta-k">归属仓库</text>
              <text class="meta-v">{{ s.warehouse_name || '默认主仓' }}</text>
            </view>
            <view class="meta-row">
              <text class="meta-k">区域 / 等级</text>
              <text class="meta-v">{{ s.city || '默认区域' }} · {{ s.level_name || '标准门店' }}</text>
            </view>
          </view>

          <view class="card-foot" @click.stop>
            <button class="detail-btn" @click="previewStore = s">查看档案</button>
            <button class="enter-btn" @click="requestSelectStore(s)">
              {{ activeStore.storeId === s.id ? '继续当前配货' : '切换至该门店' }}
            </button>
          </view>
        </view>
      </view>
    </DsStateBlock>

    <!-- 切换门店强制二次确认弹窗 / 门店档案 -->
    <DsConfirmSheet
      :visible="Boolean(previewStore)"
      :title="activeStore.storeId === previewStore?.id ? `${previewStore?.store_name}` : `确认切换至「${previewStore?.store_name || ''}」`"
      :description="activeStore.hasStore && activeStore.storeId !== previewStore?.id
        ? `当前已选门店「${activeStore.current?.store_name}」，切换后将隔离本地缓存并实时重载目标门店的服务端共享购物车，严禁跨店串货。`
        : '确认进入该门店后，系统将实时拉取该门店专属协议价与服务端共享购物车。'"
      :confirm-text="activeStore.storeId === previewStore?.id ? '继续配货' : '确认切换并进入配货'"
      :loading="switching"
      @cancel="previewStore = null"
      @confirm="confirmPreviewEnter"
    >
      <view v-if="previewStore" class="detail-kv">
        <view class="kv-row"><text class="k">门店编码</text><text class="v b2b-num">{{ previewStore.store_code }}</text></view>
        <view class="kv-row"><text class="k">店长联系人</text><text class="v">{{ previewStore.contact_name }}</text></view>
        <view class="kv-row"><text class="k">联系电话</text><text class="v b2b-num">{{ previewStore.contact_mobile }}</text></view>
        <view class="kv-row"><text class="k">所属区域</text><text class="v">{{ previewStore.city || '未配置' }}</text></view>
        <view class="kv-row"><text class="k">归属仓库</text><text class="v">{{ previewStore.warehouse_name || '默认主仓' }}</text></view>
        <view class="kv-row"><text class="k">门店等级</text><text class="v">{{ previewStore.level_name || '标准门店' }}</text></view>
      </view>
    </DsConfirmSheet>
  </view>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { h5Api } from '@/api/h5'
import { useHqAuthStore } from '@/stores/auth'
import { useActiveStoreStore } from '@/stores/activeStore'
import { useHqCartStore } from '@/stores/cart'
import type { StoreSummary } from '@/types/models'
import DsPageHeader from '@/components/DsPageHeader.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'
import DsStateBlock from '@/components/DsStateBlock.vue'
import DsConfirmSheet from '@/components/DsConfirmSheet.vue'

const RECENT_KEY = 'hq_recent_stores'

const auth = useHqAuthStore()
const activeStore = useActiveStoreStore()
const cartStore = useHqCartStore()

const keyword = ref('')
const selectedLevel = ref('ALL')
const stores = ref<StoreSummary[]>([])
const recentStores = ref<StoreSummary[]>([])
const loading = ref(false)
const switching = ref(false)
const errorMsg = ref('')
const previewStore = ref<StoreSummary | null>(null)

const levelOptions = computed(() => {
  const set = new Set<string>()
  stores.value.forEach((s) => {
    if (s.level_name) set.add(s.level_name)
  })
  return Array.from(set)
})

const filteredStores = computed(() => {
  if (selectedLevel.value === 'ALL') return stores.value
  return stores.value.filter((s) => s.level_name === selectedLevel.value)
})

function loadRecentFromStorage() {
  const saved = uni.getStorageSync(RECENT_KEY)
  if (Array.isArray(saved)) recentStores.value = saved.slice(0, 5)
}

function recordRecentStore(store: StoreSummary) {
  const next = [store, ...recentStores.value.filter((s) => s.id !== store.id)].slice(0, 5)
  recentStores.value = next
  uni.setStorageSync(RECENT_KEY, next)
}

async function loadStores() {
  loading.value = true
  errorMsg.value = ''
  try {
    const res = await h5Api.listStores(keyword.value.trim())
    stores.value = res.list
  } catch (e: unknown) {
    errorMsg.value = (e as Error).message || '加载门店列表失败'
  } finally {
    loading.value = false
  }
}

function requestSelectStore(store: StoreSummary) {
  if (activeStore.storeId === store.id) {
    enterStoreDirectly(store)
    return
  }
  previewStore.value = store
}

async function enterStoreDirectly(store: StoreSummary) {
  switching.value = true
  try {
    cartStore.reset()
    activeStore.selectStore(store)
    recordRecentStore(store)
    await cartStore.fetchCart()
    uni.redirectTo({ url: '/pages/picking/catalog' })
  } finally {
    switching.value = false
  }
}

async function confirmPreviewEnter() {
  if (!previewStore.value) return
  const target = previewStore.value
  await enterStoreDirectly(target)
  previewStore.value = null
}

function goWorkbench() {
  uni.navigateTo({ url: '/pages/workbench/index' })
}

onMounted(() => {
  if (!auth.isLoggedIn) {
    uni.reLaunch({ url: '/pages/auth/login' })
    return
  }
  loadRecentFromStorage()
  loadStores()
})
</script>

<style scoped lang="scss">
.select-page { padding: 20rpx 24rpx 56rpx; }
.scope-guard-tip { margin-bottom: 16rpx; padding: 14rpx 18rpx; border-radius: 12rpx; background: #EEF4FC; color: #2457A7; font-size: 22rpx; line-height: 1.45; border: 1rpx solid rgba(36, 87, 167, 0.2); }
.back-btn { padding: 0 22rpx; margin: 0; }
.filter-band {
  position: sticky;
  top: 0;
  z-index: 15;
  background: var(--ds-bg-card);
  border: 1rpx solid var(--ds-border);
  border-radius: var(--ds-radius-lg);
  padding: 18rpx 20rpx;
  margin-bottom: 20rpx;
  box-shadow: var(--ds-shadow-xs);
}
.search-box { display: flex; gap: 12rpx; }
.input { flex: 1; }
.s-btn { width: 136rpx; height: var(--ds-ctrl-h-md); line-height: var(--ds-ctrl-h-md); margin: 0; font-size: 26rpx; }
.level-bar { white-space: nowrap; margin-top: 14rpx; }
.level-pill {
  display: inline-block;
  padding: 8rpx 22rpx;
  border-radius: var(--ds-radius-pill);
  background: var(--ds-surface-muted);
  color: var(--ds-text-secondary);
  font-size: 22rpx;
  font-weight: 600;
  margin-right: 10rpx;
}
.level-pill.active { background: var(--ds-primary); color: #FFFFFF; }

.group-title {
  display: block;
  font-size: 24rpx;
  font-weight: 700;
  color: var(--ds-text-secondary);
  margin: 4rpx 0 12rpx;
}
.recent-section { margin-bottom: 20rpx; }
.recent-scroll { white-space: nowrap; }
.recent-chip {
  display: inline-flex;
  flex-direction: column;
  gap: 4rpx;
  background: var(--ds-bg-card);
  border: 1rpx solid var(--ds-border);
  border-radius: var(--ds-radius-md);
  padding: 14rpx 20rpx;
  margin-right: 12rpx;
  min-width: 240rpx;
}
.recent-chip.current { border-color: var(--ds-primary); background: var(--ds-primary-light); }
.rc-name { font-size: 25rpx; font-weight: 700; color: var(--ds-text-primary); }
.rc-code { font-size: 21rpx; color: var(--ds-text-secondary); }

.store-item { margin-bottom: 16rpx; }
.store-item.current { border-color: var(--ds-primary); background: var(--ds-primary-light); }
.top { display: flex; justify-content: space-between; align-items: flex-start; gap: 12rpx; margin-bottom: 14rpx; }
.title-wrap { display: flex; align-items: center; flex-wrap: wrap; gap: 8rpx; flex: 1; min-width: 0; }
.name { font-size: 30rpx; font-weight: 700; color: var(--ds-text-primary); word-break: break-all; }
.code {
  font-size: 20rpx;
  color: var(--ds-primary);
  background: var(--ds-bg-card);
  border: 1rpx solid var(--ds-border);
  padding: 2rpx 10rpx;
  border-radius: var(--ds-radius-sm);
  font-weight: 600;
}
.info-grid { display: flex; flex-direction: column; gap: 8rpx; }
.meta-row { display: flex; justify-content: space-between; gap: 16rpx; font-size: 23rpx; }
.meta-k { color: var(--ds-text-muted); flex-shrink: 0; }
.meta-v { color: var(--ds-text-secondary); font-weight: 500; text-align: right; word-break: break-all; }
.card-foot {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 14rpx;
  margin-top: 18rpx;
  padding-top: 16rpx;
  border-top: 1rpx solid var(--ds-border);
}
.detail-btn {
  height: var(--ds-ctrl-h-md);
  line-height: var(--ds-ctrl-h-md);
  padding: 0 24rpx;
  border-radius: var(--ds-radius-md);
  border: 1rpx solid var(--ds-border-strong);
  background: var(--ds-bg-card);
  color: var(--ds-text-secondary);
  font-size: 24rpx;
  font-weight: 600;
  margin: 0;
}
.enter-btn {
  flex: 1;
  background: var(--ds-primary);
  color: #FFFFFF;
  font-size: 25rpx;
  font-weight: 600;
  height: var(--ds-ctrl-h-md);
  line-height: var(--ds-ctrl-h-md);
  padding: 0 24rpx;
  border-radius: var(--ds-radius-md);
  margin: 0;
  border: none;
}
.detail-kv { background: var(--ds-bg-subtle); border-radius: var(--ds-radius-md); padding: 16rpx 18rpx; display: flex; flex-direction: column; gap: 10rpx; }
.kv-row { display: flex; justify-content: space-between; gap: 12rpx; font-size: 24rpx; }
.k { color: var(--ds-text-secondary); flex-shrink: 0; }
.v { color: var(--ds-text-primary); font-weight: 600; text-align: right; }
</style>
