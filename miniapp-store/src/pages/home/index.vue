<template>
  <view class="mall-home">
    <!-- 1 & 2 & 3. 顶部门店信息、审核状态与商品搜索 -->
    <view class="mall-header">
      <view class="store-bar">
        <view class="store-left">
          <view class="store-title-row">
            <text class="store-name">{{ storeInfo.storeName }}</text>
            <DsStatusTag
              :label="storeInfo.isApproved ? (storeInfo.profile?.level_name || '已认证门店') : '待总部审核'"
              :tone="storeInfo.isApproved ? 'info' : 'warning'"
            />
          </view>
          <text class="store-addr">
            {{ storeInfo.profile?.warehouse_name || '主仓直供' }}<text v-if="storeInfo.profile?.address"> · {{ storeInfo.profile.address }}</text>
          </text>
        </view>
        <view class="header-ops">
          <view class="scan-btn" @click="go('/pages/logistics/scan')">
            <DsIcon name="scan" size="sm" color="#2457A7" />
            <text>扫码查件</text>
          </view>
        </view>
      </view>

      <view class="search-pill" @click="go('/pages/product/search')">
        <DsIcon name="search" size="sm" color="#98A2B3" />
        <text class="search-ph">搜索商品名称、SKU 编码或规格...</text>
        <text class="search-cta">搜索</text>
      </view>
    </view>

    <!-- 未审核门店提示条（严守未审核门店零售参考价隔离） -->
    <view v-if="storeInfo.profile && !storeInfo.isApproved" class="audit-banner" @click="go('/pages/store/apply')">
      <text class="audit-text">您的门店资质正在审核中，当前仅展示零售参考价；审核通过后自动解锁专属批发价</text>
      <text class="audit-link">查看进度 &gt;</text>
    </view>

    <!-- 4. 总部配货核心提醒卡片（首页第一视觉焦点） -->
    <view class="hq-picking-card" @click="go('/pages/picking/list')">
      <view class="hq-left">
        <view class="hq-badge-row">
          <text class="hq-badge">总部集中配货</text>
          <text v-if="pendingPickingCount > 0" class="hq-new-dot b2b-num">待确认 {{ pendingPickingCount }} 单</text>
        </view>
        <text class="hq-title">
          {{ pendingPickingCount > 0 ? `总部已为您安排 ${pendingPickingItemCount} 款配货商品` : '查看总部配货清单' }}
        </text>
        <text class="hq-sub b2b-num">
          {{ pendingPickingCount > 0 ? `待核对确认 · 预估总额 ¥${pendingPickingAmount}` : '总部 H5 添加的配货商品将实时同步至此' }}
        </text>
      </view>
      <view class="hq-cta">去核对 &gt;</view>
    </view>

    <!-- 5. 订单与采购快捷入口 -->
    <view class="quick-strip">
      <view class="q-chip" @click="goOrderTab('PENDING_PAY')">
        <DsIcon name="receipt" size="sm" color="#2457A7" />
        <text class="q-t">待付款</text>
        <text v-if="pendingPayCount > 0" class="q-badge warn b2b-num">{{ pendingPayCount }}</text>
      </view>
      <view class="q-chip" @click="goOrderTab('SHIPPED')">
        <DsIcon name="truck" size="sm" color="#2457A7" />
        <text class="q-t">配送中</text>
        <text v-if="shippingCount > 0" class="q-badge ok b2b-num">{{ shippingCount }}</text>
      </view>
      <view class="q-chip" @click="goTab('/pages/cart/index')">
        <DsIcon name="cart" size="sm" color="#2457A7" />
        <text class="q-t">购物车</text>
        <text v-if="cartStore.totalQty > 0" class="q-badge b2b-num">{{ cartStore.totalQty }}</text>
      </view>
      <view class="q-chip" @click="go('/pages/purchase/records')">
        <DsIcon name="clipboard" size="sm" color="#2457A7" />
        <text class="q-t">采购记录</text>
      </view>
    </view>

    <!-- 6. 商品分类横向快捷导航 -->
    <scroll-view v-if="categories.length > 0" scroll-x class="cat-scroll">
      <view class="cat-row">
        <text class="cat-pill" :class="{ active: activeCategoryId === 0 }" @click="filterByCategory(0)">全部好货</text>
        <text
          v-for="c in categories"
          :key="c.id"
          class="cat-pill"
          :class="{ active: activeCategoryId === c.id }"
          @click="filterByCategory(c.id)"
        >
          {{ c.name }}
        </text>
      </view>
    </scroll-view>

    <!-- 9. 最近采购商品（基于门店真实历史订单，无数据时自动隐藏） -->
    <view v-if="recentOrders.length > 0" class="recent-wrap">
      <view class="sec-bar">
        <text class="sec-t">最近采购订单</text>
        <text class="sec-more" @click="go('/pages/order/list')">全部订单 &gt;</text>
      </view>
      <scroll-view scroll-x class="recent-scroll">
        <view class="recent-row">
          <view v-for="o in recentOrders" :key="o.id" class="recent-card" @click="go(`/pages/order/detail?id=${o.id}`)">
            <text class="rc-no b2b-num">{{ o.order_no }}</text>
            <text class="rc-amt b2b-num">¥{{ o.payable_amount }}</text>
            <text class="rc-meta">{{ o.order_status }}</text>
          </view>
        </view>
      </scroll-view>
    </view>

    <!-- 7 & 8. 热门采购与常购推荐商品网格 -->
    <view class="catalog-head">
      <view>
        <text class="cat-title">热门与常购推荐</text>
        <text class="cat-sub">{{ storeInfo.isApproved ? '已按门店专属协议/批发价实时展示' : '当前展示零售参考价' }}</text>
      </view>
      <text class="cat-more" @click="goTab('/pages/category/index')">全部分类 &gt;</text>
    </view>

    <view class="grid-wrap">
      <PageState
        :loading="loading && products.length === 0"
        :error="errorMsg"
        :empty="!loading && products.length === 0"
        empty-title="暂无上架商品"
        @retry="refresh"
      >
        <view class="product-grid-2">
          <ProductCard
            v-for="item in products"
            :key="item.id"
            :product="item"
            mode="grid"
            @quick-add="handleQuickAdd"
          />
        </view>
      </PageState>
    </view>
  </view>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { onPullDownRefresh, onReachBottom, onShow } from '@dcloudio/uni-app'
import { catalogApi } from '@/api/catalog'
import { cartApi } from '@/api/cart'
import { orderApi } from '@/api/order'
import { useStoreInfoStore } from '@/stores/store'
import { useCartStore } from '@/stores/cart'
import type { CategoryItem, OrderRecord, ProductItem } from '@/types/models'
import PageState from '@/components/PageState.vue'
import ProductCard from '@/components/ProductCard.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'
import DsIcon from '@/components/DsIcon.vue'

const storeInfo = useStoreInfoStore()
const cartStore = useCartStore()

const categories = ref<CategoryItem[]>([])
const activeCategoryId = ref(0)
const products = ref<ProductItem[]>([])
const recentOrders = ref<OrderRecord[]>([])
const pendingPickingCount = ref(0)
const pendingPickingItemCount = ref(0)
const pendingPickingAmount = ref('0.00')
const pendingPayCount = ref(0)
const shippingCount = ref(0)
const page = ref(1)
const total = ref(0)
const loading = ref(false)
const errorMsg = ref('')

async function loadOperationalReminders() {
  try {
    const [picks, payRes, shipRes, recentRes] = await Promise.all([
      cartApi.listPickingLists().catch(() => []),
      orderApi.list({ status: 'PENDING_PAY', page: 1, page_size: 1 }).catch(() => ({ total: 0, list: [] })),
      orderApi.list({ status: 'SHIPPED', page: 1, page_size: 1 }).catch(() => ({ total: 0, list: [] })),
      orderApi.list({ page: 1, page_size: 4 }).catch(() => ({ total: 0, list: [] }))
    ])
    const activePicks = picks.filter((p) => p.status !== 'CONVERTED')
    pendingPickingCount.value = activePicks.length
    pendingPickingItemCount.value = activePicks.reduce((s, p) => s + (p.items?.length || 0), 0)
    pendingPickingAmount.value = activePicks
      .reduce((s, p) => s + Number(p.total_amount || 0), 0)
      .toFixed(2)
    pendingPayCount.value = payRes.total || 0
    shippingCount.value = shipRes.total || 0
    recentOrders.value = (recentRes.list || []).slice(0, 4)
  } catch {
    // 静默容错不影响商品主列表
  }
}

async function loadProducts(reset = false) {
  if (loading.value) return
  if (reset) page.value = 1
  loading.value = true
  errorMsg.value = ''
  try {
    const res = await catalogApi.listProducts({
      category_id: activeCategoryId.value || undefined,
      page: page.value,
      page_size: 16
    })
    total.value = res.total
    products.value = reset ? res.list : [...products.value, ...res.list]
  } catch (e: unknown) {
    errorMsg.value = (e as Error).message
  } finally {
    loading.value = false
    uni.stopPullDownRefresh()
  }
}

function filterByCategory(id: number) {
  if (activeCategoryId.value === id) return
  activeCategoryId.value = id
  loadProducts(true)
}

async function refresh() {
  storeInfo.fetchProfile().catch(() => {})
  cartStore.fetchCart().catch(() => {})
  catalogApi.listCategories().then((list) => { categories.value = list }).catch(() => {})
  loadOperationalReminders()
  loadProducts(true)
}

async function handleQuickAdd(product: ProductItem) {
  if (!storeInfo.isApproved) return uni.showToast({ title: '门店审核通过后开放批发加购', icon: 'none' })
  const detail = await catalogApi.getProductDetail(product.id)
  const firstSku = detail.skus?.find((s) => s.available_qty > 0)
  if (!firstSku) return uni.showToast({ title: '暂无可售规格', icon: 'none' })
  await cartStore.quickAdd(firstSku.id, Math.max(1, firstSku.min_order_qty || 1))
}

function go(url: string) { uni.navigateTo({ url }) }
function goTab(url: string) { uni.switchTab({ url }) }
function goOrderTab(status: string) {
  uni.setStorageSync('b2b_order_tab_filter', status)
  uni.navigateTo({ url: '/pages/order/list' })
}

onMounted(refresh)
onShow(() => cartStore.syncBadge())
onPullDownRefresh(refresh)
onReachBottom(() => {
  if (products.value.length < total.value) {
    page.value += 1
    loadProducts(false)
  }
})
</script>

<style scoped lang="scss">
.mall-home {
  min-height: 100vh;
  background: var(--ds-bg-page);
  padding-bottom: calc(40rpx + constant(safe-area-inset-bottom));
  padding-bottom: calc(40rpx + env(safe-area-inset-bottom));
}

.mall-header {
  position: sticky;
  top: 0;
  z-index: 20;
  background: var(--ds-bg-card);
  padding: 18rpx 24rpx 20rpx;
  border-bottom: 1rpx solid var(--ds-border);
}
.store-bar { display: flex; justify-content: space-between; align-items: flex-start; gap: 14rpx; margin-bottom: 16rpx; }
.store-left { flex: 1; min-width: 0; }
.store-title-row { display: flex; align-items: center; gap: 10rpx; flex-wrap: wrap; }
.store-name { font-size: 32rpx; font-weight: 700; color: var(--ds-text-primary); }
.store-addr { display: block; font-size: 22rpx; color: var(--ds-text-secondary); margin-top: 6rpx; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.scan-btn {
  display: inline-flex;
  align-items: center;
  gap: 6rpx;
  height: 60rpx;
  padding: 0 18rpx;
  border-radius: var(--ds-radius-pill);
  background: var(--ds-primary-light);
  color: var(--ds-primary);
  font-size: 22rpx;
  font-weight: 600;
  flex-shrink: 0;
}

.search-pill {
  height: var(--ds-ctrl-h-md);
  border-radius: var(--ds-radius-pill);
  background: var(--ds-surface-muted);
  padding: 0 12rpx 0 22rpx;
  display: flex;
  align-items: center;
  gap: 10rpx;
}
.search-ph { flex: 1; font-size: 25rpx; color: var(--ds-text-muted); }
.search-cta {
  height: 58rpx;
  line-height: 58rpx;
  padding: 0 26rpx;
  border-radius: var(--ds-radius-pill);
  background: var(--ds-primary);
  color: #FFFFFF;
  font-size: 23rpx;
  font-weight: 600;
}

.audit-banner {
  margin: 18rpx 24rpx 0;
  padding: 16rpx 20rpx;
  border-radius: var(--ds-radius-md);
  background: var(--ds-warning-bg);
  border: 1rpx solid rgba(233, 162, 59, 0.35);
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12rpx;
}
.audit-text { flex: 1; font-size: 22rpx; color: var(--ds-text-primary); line-height: 1.45; }
.audit-link { font-size: 22rpx; font-weight: 700; color: var(--ds-warning); flex-shrink: 0; }

.hq-picking-card {
  margin: 20rpx 24rpx 16rpx;
  padding: 24rpx;
  border-radius: var(--ds-radius-lg);
  background: linear-gradient(135deg, var(--ds-primary) 0%, var(--ds-primary-dark) 100%);
  color: #FFFFFF;
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 16rpx;
  box-shadow: var(--ds-shadow-sm);
}
.hq-left { flex: 1; min-width: 0; }
.hq-badge-row { display: flex; align-items: center; gap: 10rpx; margin-bottom: 10rpx; }
.hq-badge { font-size: 20rpx; font-weight: 700; background: rgba(255, 255, 255, 0.18); padding: 4rpx 12rpx; border-radius: var(--ds-radius-sm); }
.hq-new-dot { font-size: 20rpx; font-weight: 700; background: var(--ds-warning); color: #172033; padding: 4rpx 12rpx; border-radius: var(--ds-radius-pill); }
.hq-title { display: block; font-size: 30rpx; font-weight: 700; line-height: 1.35; }
.hq-sub { display: block; font-size: 22rpx; opacity: 0.88; margin-top: 6rpx; }
.hq-cta {
  padding: 12rpx 22rpx;
  border-radius: var(--ds-radius-pill);
  background: #FFFFFF;
  color: var(--ds-primary);
  font-size: 23rpx;
  font-weight: 700;
  flex-shrink: 0;
}

.quick-strip {
  margin: 0 24rpx 18rpx;
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12rpx;
}
.q-chip {
  position: relative;
  background: var(--ds-bg-card);
  border: 1rpx solid var(--ds-border);
  border-radius: var(--ds-radius-md);
  padding: 18rpx 8rpx;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8rpx;
}
.q-t { font-size: 23rpx; font-weight: 600; color: var(--ds-text-primary); }
.q-badge {
  position: absolute;
  top: 8rpx;
  right: 10rpx;
  min-width: 30rpx;
  height: 30rpx;
  line-height: 30rpx;
  padding: 0 8rpx;
  border-radius: var(--ds-radius-pill);
  background: var(--ds-primary);
  color: #FFFFFF;
  font-size: 18rpx;
  font-weight: 700;
  text-align: center;
}
.q-badge.warn { background: var(--ds-warning); color: #172033; }
.q-badge.ok { background: var(--ds-success); }

.cat-scroll { white-space: nowrap; margin-bottom: 18rpx; }
.cat-row { display: inline-flex; gap: 12rpx; padding: 0 24rpx; }
.cat-pill {
  white-space: nowrap;
  flex-shrink: 0;
  padding: 10rpx 24rpx;
  border-radius: var(--ds-radius-pill);
  background: var(--ds-bg-card);
  border: 1rpx solid var(--ds-border);
  color: var(--ds-text-secondary);
  font-size: 24rpx;
  font-weight: 600;
}
.cat-pill.active { background: var(--ds-primary); border-color: var(--ds-primary); color: #FFFFFF; }

.recent-wrap { margin: 0 24rpx 20rpx; }
.sec-bar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 12rpx; }
.sec-t { font-size: 28rpx; font-weight: 700; color: var(--ds-text-primary); }
.sec-more { font-size: 22rpx; color: var(--ds-primary); font-weight: 600; }
.recent-scroll { white-space: nowrap; }
.recent-row { display: inline-flex; gap: 12rpx; }
.recent-card {
  width: 240rpx;
  background: var(--ds-bg-card);
  border: 1rpx solid var(--ds-border);
  border-radius: var(--ds-radius-md);
  padding: 16rpx 18rpx;
  display: flex;
  flex-direction: column;
  gap: 6rpx;
}
.rc-no { font-size: 21rpx; color: var(--ds-text-secondary); overflow: hidden; text-overflow: ellipsis; }
.rc-amt { font-size: 28rpx; font-weight: 700; color: var(--ds-primary); }
.rc-meta { font-size: 20rpx; color: var(--ds-text-muted); }

.catalog-head {
  padding: 4rpx 24rpx 14rpx;
  display: flex;
  justify-content: space-between;
  align-items: flex-end;
}
.cat-title { display: block; font-size: 30rpx; font-weight: 700; color: var(--ds-text-primary); }
.cat-sub { display: block; font-size: 21rpx; color: var(--ds-text-muted); margin-top: 2rpx; }
.cat-more { font-size: 23rpx; color: var(--ds-primary); font-weight: 600; }

.grid-wrap { padding: 0 24rpx; }
.product-grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16rpx; }
</style>
