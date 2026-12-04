<template>
  <view class="category-shell b2b-fade-in">
    <!-- 顶部快捷搜索条 -->
    <view class="cat-top-bar">
      <view class="search-pill" @click="goSearch">
        <DsIcon name="search" size="sm" color="#98A2B3" />
        <text class="s-ph">搜索商品名称、编码或规格...</text>
      </view>
    </view>

    <view class="category-body">
      <!-- 左侧淡灰分类导航轨 -->
      <scroll-view scroll-y class="left-nav">
        <view
          v-for="cat in categories"
          :key="cat.id"
          class="nav-item"
          :class="{ active: activeCatId === cat.id }"
          @click="selectCategory(cat.id)"
        >
          <text class="nav-text">{{ cat.name }}</text>
        </view>
      </scroll-view>

      <!-- 右侧清爽白底商品流 -->
      <scroll-view scroll-y class="right-content" @scrolltolower="loadMore">
        <view class="cat-sub-head">
          <view>
            <text class="cur-cat-name">{{ currentCategoryName }}</text>
            <text class="cur-cat-count b2b-num">共 {{ visibleProducts.length }} 款</text>
          </view>
          <view class="filter-ops">
            <view class="stock-chip" :class="{ active: sortBy !== '' }" @click="togglePriceSort">
              {{ sortBy === 'price_asc' ? '价格↑' : sortBy === 'price_desc' ? '价格↓' : '价格排序' }}
            </view>
            <view class="stock-chip" :class="{ active: onlyInStock }" @click="onlyInStock = !onlyInStock">
              仅看有货
            </view>
          </view>
        </view>

        <PageState
          :loading="loading && products.length === 0"
          :error="errorMsg"
          :empty="!loading && visibleProducts.length === 0"
          empty-type="goods"
          empty-title="该分类暂无商品"
          empty-desc="请切换其他分类或取消“仅看有货”筛选"
          @retry="loadProducts(true)"
        >
          <view class="list-pad">
            <ProductCard
              v-for="p in visibleProducts"
              :key="p.id"
              :product="p"
              mode="list"
              @quick-add="handleQuickAdd"
            />
          </view>
        </PageState>
      </scroll-view>
    </view>
  </view>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { catalogApi } from '@/api/catalog'
import { useCartStore } from '@/stores/cart'
import { useStoreInfoStore } from '@/stores/store'
import type { CategoryItem, ProductItem } from '@/types/models'
import PageState from '@/components/PageState.vue'
import ProductCard from '@/components/ProductCard.vue'
import DsIcon from '@/components/DsIcon.vue'

const cartStore = useCartStore()
const storeStore = useStoreInfoStore()
const sortBy = ref<'' | 'price_asc' | 'price_desc'>('')
const categories = ref<CategoryItem[]>([])
const activeCatId = ref<number>(0)
const onlyInStock = ref(false)
const products = ref<ProductItem[]>([])
const page = ref(1)
const total = ref(0)
const loading = ref(false)
const errorMsg = ref('')

const currentCategoryName = computed(
  () => categories.value.find((c) => c.id === activeCatId.value)?.name || '全部商品'
)

const visibleProducts = computed(() =>
  onlyInStock.value ? products.value.filter((p) => p.total_available_qty > 0) : products.value
)

function goSearch() {
  uni.navigateTo({ url: '/pages/product/search' })
}

async function initCategories() {
  categories.value = await catalogApi.listCategories()
  if (categories.value.length > 0) {
    activeCatId.value = categories.value[0].id
    await loadProducts(true)
  }
}

function togglePriceSort() {
  sortBy.value = sortBy.value === '' ? 'price_asc' : sortBy.value === 'price_asc' ? 'price_desc' : ''
  loadProducts(true)
}

function selectCategory(id: number) {
  if (activeCatId.value === id) return
  activeCatId.value = id
  loadProducts(true)
}

async function loadProducts(reset = false) {
  if (loading.value) return
  if (reset) page.value = 1
  loading.value = true
  errorMsg.value = ''
  try {
    const res = await catalogApi.listProducts({ category_id: activeCatId.value, sort: sortBy.value || undefined, page: page.value, page_size: 15 })
    total.value = res.total
    products.value = reset ? res.list : [...products.value, ...res.list]
  } catch (e: unknown) {
    errorMsg.value = (e as Error).message
  } finally {
    loading.value = false
  }
}

function loadMore() {
  if (products.value.length < total.value) {
    page.value += 1
    loadProducts(false)
  }
}

async function handleQuickAdd(product: ProductItem) {
  if (!storeStore.isApproved) return uni.showToast({ title: '门店审核通过后开放批发加购', icon: 'none' })
  const detail = await catalogApi.getProductDetail(product.id)
  const sku = detail.skus?.find((s) => s.available_qty > 0)
  if (!sku) return uni.showToast({ title: '该商品暂时缺货', icon: 'none' })
  await cartStore.quickAdd(sku.id, Math.max(1, sku.min_order_qty || 1))
}

onMounted(initCategories)
</script>

<style scoped lang="scss">
.category-shell {
  display: flex;
  flex-direction: column;
  height: 100vh;
  background: var(--ds-bg-card);
}
.cat-top-bar {
  padding: 16rpx 24rpx;
  background: var(--ds-bg-card);
  border-bottom: 1rpx solid var(--ds-border);
}
.search-pill {
  height: var(--ds-ctrl-h-md);
  border-radius: 999rpx;
  background: var(--ds-surface-muted);
  padding: 0 24rpx;
  display: flex;
  align-items: center;
  gap: 10rpx;
}
.s-icon { font-size: 26rpx; color: var(--ds-text-muted); }
.s-ph { font-size: 24rpx; color: var(--ds-text-muted); }

.category-body {
  flex: 1;
  display: flex;
  min-height: 0;
}
.left-nav {
  width: 172rpx;
  background: var(--ds-surface-muted);
  height: 100%;
  flex-shrink: 0;
}
.nav-item {
  position: relative;
  padding: 30rpx 16rpx;
  font-size: 25rpx;
  color: var(--ds-text-secondary);
  text-align: center;
  line-height: 1.35;
}
.nav-item.active {
  background: var(--ds-bg-card);
  color: var(--ds-primary);
  font-weight: 700;
}
.nav-item.active::before {
  content: '';
  position: absolute;
  left: 0;
  top: 26rpx;
  bottom: 26rpx;
  width: 6rpx;
  border-radius: 0 6rpx 6rpx 0;
  background: var(--ds-primary);
}
.right-content {
  flex: 1;
  height: 100%;
  background: var(--ds-bg-page);
}
.cat-sub-head {
  position: sticky;
  top: 0;
  z-index: 10;
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 18rpx 20rpx;
  background: var(--ds-bg-card);
  border-bottom: 1rpx solid var(--ds-border);
}
.cur-cat-name { font-size: 27rpx; font-weight: 700; color: var(--ds-text-primary); margin-right: 10rpx; }
.cur-cat-count { font-size: 21rpx; color: var(--ds-text-muted); }
.stock-chip {
  font-size: 21rpx;
  font-weight: 600;
  color: var(--ds-text-secondary);
  background: var(--ds-surface-muted);
  padding: 6rpx 16rpx;
  border-radius: 999rpx;
}
.stock-chip.active {
  color: var(--ds-primary);
  background: var(--ds-primary-soft);
}
.list-pad { padding: 16rpx 16rpx calc(40rpx + env(safe-area-inset-bottom)); }
.filter-ops { display: flex; align-items: center; gap: 12rpx; }
</style>
