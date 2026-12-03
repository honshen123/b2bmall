<template>
  <view class="h5-container catalog-page">
    <ActiveStoreBanner active="pages/picking/catalog" />

    <!-- 吸顶搜索栏、横向滚动分类与有货筛选 -->
    <view class="filter-panel">
      <view class="toolbar">
        <input
          v-model="keyword"
          placeholder="搜索商品名称 / SKU 编码 / 规格"
          class="hq-input search-input"
          @confirm="loadProducts(true)"
        />
        <button class="hq-btn-primary q-btn" @click="loadProducts(true)">搜索</button>
      </view>

      <view class="filter-strip">
        <scroll-view scroll-x class="cat-bar">
          <text class="cat-pill" :class="{ active: activeCatId === 0 }" @click="selectCat(0)">全部商品</text>
          <text
            v-for="c in categories"
            :key="c.id"
            class="cat-pill"
            :class="{ active: activeCatId === c.id }"
            @click="selectCat(c.id)"
          >
            {{ c.name }}
          </text>
        </scroll-view>
        <view class="stock-toggle" :class="{ active: onlyInStock }" @click="onlyInStock = !onlyInStock">
          <text>仅看有货</text>
        </view>
      </view>
    </view>

    <!-- 商品列表：手机端紧凑单列（左图右信息），平板端 >=768px 自动双列网格 -->
    <view class="body">
      <DsStateBlock
        :loading="loading && products.length === 0"
        :empty="!loading && visibleProducts.length === 0"
        empty-title="暂无符合条件的商品"
        empty-desc="请切换商品分类、调整关键词或取消“仅看有货”筛选"
      >
        <view class="tablet-grid-2">
          <view v-for="p in visibleProducts" :key="p.id" class="prod-card">
            <view class="thumb-wrap" @click="goDetail(p.id)">
              <image :src="p.cover_image" mode="aspectFill" class="thumb" />
              <text
                v-if="p.total_available_qty <= 0 || p.is_whole_case_only"
                class="thumb-badge"
                :class="p.total_available_qty <= 0 ? 'err' : 'primary'"
              >
                {{ p.total_available_qty <= 0 ? '缺货' : '整箱' }}
              </text>
            </view>

            <view class="info">
              <view class="head-block" @click="goDetail(p.id)">
                <view class="name-line">
                  <text class="name">{{ p.name }}</text>
                  <text v-if="inCartQty(p.id) > 0" class="in-cart-pill b2b-num">已配 {{ inCartQty(p.id) }}</text>
                </view>
                <text v-if="p.skus?.[0]?.sku_name" class="sku-sub">
                  {{ p.skus.length > 1 ? `共 ${p.skus.length} 个规格 · ${p.skus[0].sku_name}` : p.skus[0].sku_name }}
                </text>
                <view class="rule-tags">
                  <text class="rule-chip">MOQ {{ p.min_order_qty }}{{ p.unit || '件' }}</text>
                  <text class="rule-chip">
                    {{ p.is_whole_case_only ? `整箱 ${p.case_pack_qty}` : `可散件 · 箱规${p.case_pack_qty}` }}
                  </text>
                </view>
              </view>

              <view class="price-row b2b-num">
                <text class="price-tag" :class="p.price_source === 'AGREEMENT' ? 'agree' : 'wholesale'">
                  {{ p.price_source === 'AGREEMENT' ? '协议价' : '批发价' }}
                </text>
                <text class="price-yen">¥</text>
                <text class="price-int">{{ splitPrice(p.final_price).i }}</text>
                <text class="price-dec">.{{ splitPrice(p.final_price).d }}</text>
                <text class="retail">零售 ¥{{ Number(p.retail_price || 0).toFixed(2) }}</text>
              </view>

              <view class="foot">
                <DsStatusTag
                  :label="p.total_available_qty > 0 ? `可配 ${p.total_available_qty}` : '暂时缺货'"
                  :tone="p.total_available_qty > 20 ? 'success' : p.total_available_qty > 0 ? 'warning' : 'error'"
                />
                <button
                  v-if="p.skus && p.skus.length === 1"
                  class="quick-add-btn"
                  :disabled="p.total_available_qty <= 0 || addingId === p.id"
                  @click.stop="quickAddSingle(p)"
                >
                  {{ addingId === p.id ? '加入中...' : `+ 加 ${calcDefaultQty(p.skus[0])}` }}
                </button>
                <button
                  v-else-if="auth.hasPerm('h5:picking:cart')"
                  class="quick-add-btn"
                  :disabled="p.total_available_qty <= 0"
                  @click.stop="openSkuDrawer(p)"
                >
                  + 选规格
                </button>
              </view>
            </view>
          </view>
        </view>
      </DsStateBlock>
    </view>

    <!-- 多规格不跳页快速批量加购抽屉 -->
    <view v-if="drawerProduct" class="drawer-mask" @click="closeSkuDrawer">
      <view class="drawer-panel" @click.stop>
        <view class="drawer-head">
          <view class="drawer-head-main">
            <text class="drawer-title">{{ drawerProduct.name }}</text>
            <text class="drawer-sub">连续多规格加购 · 自动校验 MOQ 与整箱步进</text>
          </view>
          <button class="drawer-close-btn" @click="closeSkuDrawer">关闭</button>
        </view>

        <scroll-view scroll-y class="drawer-list">
          <view v-for="sku in drawerProduct.skus || []" :key="sku.id" class="sku-row">
            <view class="sku-info">
              <view class="sku-top">
                <text class="sku-name">{{ sku.sku_name }}</text>
                <text class="sku-code b2b-num">{{ sku.sku_code }}</text>
              </view>
              <text class="sku-spec">{{ sku.spec_text }}</text>
              <view class="sku-meta-row">
                <text class="sku-price b2b-num">{{ formatCurrency(sku.final_price) }}</text>
                <text class="sku-stock b2b-num" :class="sku.available_qty > 0 ? 'ok' : 'oos'">
                  库存 {{ sku.available_qty }}
                </text>
                <text class="sku-rule">
                  起订{{ sku.min_order_qty }} · {{ sku.is_whole_case_only ? `整箱${sku.case_pack_qty}` : '可散件' }}
                </text>
              </view>
            </view>
            <DsQtyStepper
              :model-value="drawerQty[sku.id] || 0"
              :min-order-qty="sku.min_order_qty || 1"
              :case-pack-qty="sku.case_pack_qty || 1"
              :whole-case-only="Boolean(sku.is_whole_case_only)"
              :max="sku.available_qty"
              :disabled="sku.available_qty <= 0"
              @update:model-value="(v) => (drawerQty[sku.id] = v)"
              @below-min="() => (drawerQty[sku.id] = 0)"
            />
          </view>
        </scroll-view>

        <view class="drawer-foot">
          <view>
            <text class="d-sum-label b2b-num">已选 {{ drawerSelectedQty }} 件</text>
            <text class="d-sum-amt b2b-num">{{ formatCurrency(drawerSelectedAmount) }}</text>
          </view>
          <button
            class="hq-btn-primary d-submit"
            :loading="drawerSubmitting"
            :disabled="drawerSelectedQty <= 0"
            @click="submitDrawerBatch"
          >
            加入该门店配货车
          </button>
        </view>
      </view>
    </view>

    <!-- 底部固定配货汇总入口 -->
    <DsBottomBar>
      <view class="bar-summary" @click="goCart">
        <view class="bar-top">
          <text class="bar-pill b2b-num">{{ cartStore.items.length }} 款</text>
          <text class="bar-qty b2b-num">共 {{ cartStore.totalQty }} 件</text>
        </view>
        <text class="bar-amt b2b-num">{{ formatCurrency(cartStore.totalAmount) }}</text>
      </view>
      <button class="hq-btn-primary bar-cta" @click="goCart">去配货车核对</button>
    </DsBottomBar>
  </view>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { h5Api } from '@/api/h5'
import { useActiveStoreStore } from '@/stores/activeStore'
import { useHqAuthStore } from '@/stores/auth'
import { useHqCartStore } from '@/stores/cart'
import { formatCurrency } from '@/utils/format'
import type { CategoryItem, ProductItem, ProductSku } from '@/types/models'
import ActiveStoreBanner from '@/components/ActiveStoreBanner.vue'
import DsBottomBar from '@/components/DsBottomBar.vue'
import DsQtyStepper from '@/components/DsQtyStepper.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'
import DsStateBlock from '@/components/DsStateBlock.vue'

const activeStore = useActiveStoreStore()
const auth = useHqAuthStore()
const cartStore = useHqCartStore()

const categories = ref<CategoryItem[]>([])
const activeCatId = ref(0)
const keyword = ref('')
const onlyInStock = ref(false)
const products = ref<ProductItem[]>([])
const loading = ref(false)
const addingId = ref(0)

const drawerProduct = ref<ProductItem | null>(null)
const drawerQty = reactive<Record<number, number>>({})
const drawerSubmitting = ref(false)

const visibleProducts = computed(() =>
  onlyInStock.value ? products.value.filter((p) => p.total_available_qty > 0) : products.value
)

const drawerSelectedQty = computed(() =>
  Object.values(drawerQty).reduce((acc, q) => acc + (q > 0 ? q : 0), 0)
)

const drawerSelectedAmount = computed(() => {
  if (!drawerProduct.value?.skus) return 0
  return drawerProduct.value.skus.reduce((sum, sku) => {
    const q = drawerQty[sku.id] || 0
    return sum + q * Number(sku.final_price || 0)
  }, 0)
})

function splitPrice(val: string | number) {
  const n = Number(val || 0)
  const fixed = Number.isNaN(n) ? '0.00' : n.toFixed(2)
  const [i, d] = fixed.split('.')
  return { i: Number(i).toLocaleString('zh-CN'), d }
}

function calcDefaultQty(sku: ProductSku): number {
  const unit = sku.is_whole_case_only ? Math.max(1, sku.case_pack_qty || 1) : 1
  return Math.max(unit, sku.min_order_qty || unit)
}

async function loadProducts(reset = true) {
  if (!activeStore.storeId) {
    uni.reLaunch({ url: '/pages/store/select' })
    return
  }
  loading.value = true
  try {
    const res = await h5Api.listStoreProducts(activeStore.storeId, {
      category_id: activeCatId.value || undefined,
      keyword: keyword.value.trim() || undefined,
      page: 1,
      page_size: 40
    })
    products.value = reset ? res.list : [...products.value, ...res.list]
  } finally {
    loading.value = false
  }
}

function selectCat(id: number) {
  activeCatId.value = id
  loadProducts(true)
}

function inCartQty(productId: number) {
  return cartStore.items.filter((i) => i.product_id === productId).reduce((s, i) => s + i.qty, 0)
}

function goDetail(id: number) {
  uni.navigateTo({ url: `/pages/product/detail?id=${id}` })
}

function goCart() {
  uni.redirectTo({ url: '/pages/cart/index' })
}

async function quickAddSingle(p: ProductItem) {
  const sku = p.skus?.[0]
  if (!sku) return goDetail(p.id)
  const qty = calcDefaultQty(sku)
  if (qty > sku.available_qty) {
    return uni.showToast({ title: `当前可用库存仅剩 ${sku.available_qty}`, icon: 'none' })
  }
  addingId.value = p.id
  try {
    cartStore.snapshot = await h5Api.batchAddCart(activeStore.storeId, [{ sku_id: sku.id, qty }])
    uni.showToast({ title: `已加购 ${qty} 件`, icon: 'success' })
  } finally {
    addingId.value = 0
  }
}

function openSkuDrawer(p: ProductItem) {
  if (!p.skus || p.skus.length === 0) {
    goDetail(p.id)
    return
  }
  Object.keys(drawerQty).forEach((k) => delete drawerQty[Number(k)])
  drawerProduct.value = p
}

function closeSkuDrawer() {
  drawerProduct.value = null
}

async function submitDrawerBatch() {
  const items = Object.entries(drawerQty)
    .filter(([, q]) => q > 0)
    .map(([sku_id, qty]) => ({ sku_id: Number(sku_id), qty }))
  if (!items.length) return
  drawerSubmitting.value = true
  try {
    cartStore.snapshot = await h5Api.batchAddCart(activeStore.storeId, items)
    uni.showToast({ title: '已批量同步至门店配货车', icon: 'success' })
    closeSkuDrawer()
  } finally {
    drawerSubmitting.value = false
  }
}

onMounted(async () => {
  if (!activeStore.storeId) {
    uni.reLaunch({ url: '/pages/store/select' })
    return
  }
  categories.value = await h5Api.listCategories()
  await Promise.all([loadProducts(true), cartStore.fetchCart()])
})
</script>

<style scoped lang="scss">
.filter-panel {
  position: sticky;
  top: 0;
  z-index: 20;
  background: var(--ds-bg-card);
  border-bottom: 1rpx solid var(--ds-border);
  box-shadow: var(--ds-shadow-xs);
}
.toolbar { display: flex; gap: 12rpx; padding: 16rpx 24rpx 10rpx; }
.search-input { flex: 1; }
.q-btn { width: 132rpx; height: var(--ds-ctrl-h-md); line-height: var(--ds-ctrl-h-md); margin: 0; font-size: 25rpx; }
.filter-strip { display: flex; align-items: center; gap: 12rpx; padding: 8rpx 24rpx 16rpx; }
.cat-bar { flex: 1; white-space: nowrap; overflow: hidden; }
.cat-pill {
  display: inline-block;
  padding: 10rpx 22rpx;
  border-radius: var(--ds-radius-pill);
  background: var(--ds-surface-muted);
  color: var(--ds-text-secondary);
  font-size: 23rpx;
  font-weight: 600;
  margin-right: 10rpx;
}
.cat-pill.active { background: var(--ds-primary); color: #FFFFFF; }
.stock-toggle {
  flex-shrink: 0;
  height: 56rpx;
  line-height: 56rpx;
  padding: 0 18rpx;
  border-radius: var(--ds-radius-sm);
  border: 1.5rpx solid var(--ds-border);
  background: var(--ds-bg-card);
  color: var(--ds-text-secondary);
  font-size: 22rpx;
  font-weight: 600;
}
.stock-toggle.active {
  border-color: var(--ds-primary);
  background: var(--ds-primary-light);
  color: var(--ds-primary);
}

.body { padding: 20rpx 24rpx 36rpx; }
.prod-card {
  display: flex;
  gap: 18rpx;
  padding: 20rpx;
  background: var(--ds-bg-card);
  border: 1rpx solid var(--ds-border);
  border-radius: var(--ds-radius-lg);
  margin-bottom: 16rpx;
  box-shadow: var(--ds-shadow-xs);
}
.thumb-wrap {
  position: relative;
  width: 176rpx;
  height: 176rpx;
  border-radius: var(--ds-radius-md);
  overflow: hidden;
  border: 1rpx solid var(--ds-border);
  background: var(--ds-bg-subtle);
  flex-shrink: 0;
}
.thumb { width: 100%; height: 100%; display: block; }
.thumb-badge {
  position: absolute;
  left: 8rpx;
  top: 8rpx;
  font-size: 19rpx;
  font-weight: 700;
  color: #FFFFFF;
  padding: 2rpx 10rpx;
  border-radius: var(--ds-radius-sm);
}
.thumb-badge.primary { background: rgba(23, 59, 112, 0.9); }
.thumb-badge.err { background: rgba(220, 76, 76, 0.92); }
.info { flex: 1; min-width: 0; display: flex; flex-direction: column; justify-content: space-between; gap: 10rpx; }
.name-line { display: flex; align-items: flex-start; justify-content: space-between; gap: 8rpx; }
.name { font-size: 28rpx; font-weight: 700; color: var(--ds-text-primary); line-height: 1.35; word-break: break-all; }
.in-cart-pill { flex-shrink: 0; font-size: 21rpx; font-weight: 700; color: var(--ds-primary); background: var(--ds-primary-light); padding: 4rpx 12rpx; border-radius: var(--ds-radius-pill); }
.sku-sub { display: block; font-size: 22rpx; color: var(--ds-text-secondary); margin-top: 4rpx; }
.rule-tags { display: flex; flex-wrap: wrap; gap: 8rpx; margin-top: 8rpx; }
.rule-chip {
  font-size: 20rpx;
  color: var(--ds-text-secondary);
  background: var(--ds-bg-subtle);
  border: 1rpx solid var(--ds-border);
  padding: 2rpx 10rpx;
  border-radius: var(--ds-radius-sm);
}
.price-row { display: flex; align-items: baseline; flex-wrap: wrap; gap: 4rpx; }
.price-tag { font-size: 19rpx; font-weight: 600; padding: 2rpx 8rpx; border-radius: var(--ds-radius-sm); margin-right: 6rpx; align-self: center; }
.price-tag.agree { background: var(--ds-primary-light); color: var(--ds-primary); }
.price-tag.wholesale { background: var(--ds-surface-muted); color: var(--ds-text-secondary); }
.price-yen { font-size: 22rpx; font-weight: 700; color: var(--ds-text-primary); }
.price-int { font-size: 36rpx; font-weight: 700; color: var(--ds-text-primary); }
.price-dec { font-size: 22rpx; font-weight: 600; color: var(--ds-text-primary); }
.retail { font-size: 21rpx; color: var(--ds-text-muted); text-decoration: line-through; margin-left: 8rpx; }
.foot { display: flex; justify-content: space-between; align-items: center; gap: 10rpx; }
.quick-add-btn {
  background: var(--ds-primary);
  color: #FFFFFF;
  font-size: 24rpx;
  font-weight: 600;
  padding: 0 24rpx;
  height: var(--ds-ctrl-h-sm);
  line-height: var(--ds-ctrl-h-sm);
  border-radius: var(--ds-radius-md);
  margin: 0;
  border: none;
  flex-shrink: 0;
}
.quick-add-btn[disabled] { background: var(--ds-surface-muted); color: var(--ds-text-muted); }

.drawer-mask { position: fixed; inset: 0; z-index: 50; background: rgba(23, 32, 51, 0.5); display: flex; align-items: flex-end; justify-content: center; }
.drawer-panel { width: 100%; max-width: 720px; background: var(--ds-bg-card); border-radius: 24rpx 24rpx 0 0; overflow: hidden; max-height: 82vh; display: flex; flex-direction: column; }
.drawer-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12rpx; padding: 24rpx 24rpx 18rpx; background: var(--ds-bg-subtle); border-bottom: 1rpx solid var(--ds-border); }
.drawer-head-main { flex: 1; min-width: 0; }
.drawer-title { display: block; font-size: 30rpx; font-weight: 700; color: var(--ds-text-primary); }
.drawer-sub { display: block; font-size: 22rpx; color: var(--ds-text-secondary); margin-top: 4rpx; }
.drawer-close-btn { height: 56rpx; line-height: 56rpx; padding: 0 18rpx; font-size: 23rpx; color: var(--ds-text-secondary); background: var(--ds-bg-card); border: 1rpx solid var(--ds-border); border-radius: var(--ds-radius-sm); margin: 0; }
.drawer-list { max-height: 50vh; padding: 4rpx 24rpx; }
.sku-row { display: flex; justify-content: space-between; align-items: center; gap: 14rpx; padding: 18rpx 0; border-bottom: 1rpx solid var(--ds-border); }
.sku-info { flex: 1; min-width: 0; }
.sku-top { display: flex; align-items: center; gap: 8rpx; flex-wrap: wrap; }
.sku-name { font-size: 26rpx; font-weight: 600; color: var(--ds-text-primary); }
.sku-code { font-size: 20rpx; color: var(--ds-text-muted); }
.sku-spec { display: block; font-size: 21rpx; color: var(--ds-text-secondary); margin-top: 4rpx; }
.sku-meta-row { display: flex; align-items: center; flex-wrap: wrap; gap: 12rpx; margin-top: 8rpx; }
.sku-price { font-size: 26rpx; font-weight: 700; color: var(--ds-primary); }
.sku-stock { font-size: 21rpx; font-weight: 600; }
.sku-stock.ok { color: var(--ds-success); }
.sku-stock.oos { color: var(--ds-danger); }
.sku-rule { font-size: 20rpx; color: var(--ds-text-muted); }
.drawer-foot {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 16rpx;
  padding: 18rpx 24rpx calc(20rpx + constant(safe-area-inset-bottom));
  padding: 18rpx 24rpx calc(20rpx + env(safe-area-inset-bottom));
  border-top: 1rpx solid var(--ds-border);
  background: var(--ds-bg-card);
}
.d-sum-label { display: block; font-size: 22rpx; color: var(--ds-text-secondary); }
.d-sum-amt { display: block; font-size: 34rpx; font-weight: 700; color: var(--ds-primary); }
.d-submit { width: 320rpx; margin: 0; }

.bar-summary { display: flex; flex-direction: column; gap: 4rpx; }
.bar-top { display: flex; align-items: center; gap: 10rpx; }
.bar-pill { font-size: 20rpx; font-weight: 700; color: var(--ds-primary); background: var(--ds-primary-light); padding: 2rpx 10rpx; border-radius: var(--ds-radius-pill); }
.bar-qty { font-size: 22rpx; color: var(--ds-text-secondary); }
.bar-amt { font-size: 36rpx; font-weight: 700; color: var(--ds-primary); line-height: 1.15; }
.bar-cta { width: 290rpx; margin: 0; }
</style>
