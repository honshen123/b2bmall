<template>
  <view class="search-page">
    <!-- 顶部现代电商搜索栏 -->
    <view class="search-header">
      <view class="input-pill">
        <text class="s-icon">⌕</text>
        <input
          v-model="keyword"
          confirm-type="search"
          focus
          placeholder="搜索商品名称、SKU 编码或规格"
          class="search-input"
          @confirm="doSearch(true)"
        />
        <text v-if="keyword" class="clear-x" @click="resetSearch">×</text>
      </view>
      <text class="search-cta" @click="doSearch(true)">搜索</text>
    </view>

    <!-- 搜索前：历史记录 + 门店热门常购商品 -->
    <template v-if="!searched">
      <view v-if="history.length > 0" class="section-block">
        <view class="sec-head">
          <text class="sec-title">搜索历史</text>
          <text class="clear-btn" @click="clearHistory">清空</text>
        </view>
        <view class="history-tags">
          <text v-for="h in history" :key="h" class="h-tag" @click="pickHistory(h)">{{ h }}</text>
        </view>
      </view>

      <view v-if="hotProducts.length > 0" class="section-block">
        <view class="sec-head">
          <text class="sec-title">热门常购推荐</text>
          <text class="sec-sub">点击直达或快速加购</text>
        </view>
        <view class="grid-2">
          <ProductCard
            v-for="p in hotProducts"
            :key="p.id"
            :product="p"
            mode="grid"
            @quick-add="handleQuickAdd"
          />
        </view>
      </view>
    </template>

    <!-- 搜索结果：筛选排序条 + 商品流 -->
    <template v-else>
      <view class="sort-bar">
        <text class="sort-tab" :class="{ active: sortBy === 'default' }" @click="sortBy = 'default'">综合排序</text>
        <text class="sort-tab" :class="{ active: sortBy === 'price_asc' }" @click="sortBy = 'price_asc'">价格最低</text>
        <text class="sort-tab" :class="{ active: onlyInStock }" @click="onlyInStock = !onlyInStock">仅看有货</text>
        <text class="view-toggle" @click="viewMode = viewMode === 'grid' ? 'list' : 'grid'">
          {{ viewMode === 'grid' ? '列表视图' : '双列大图' }}
        </text>
      </view>

      <view class="result-wrap">
        <PageState
          :loading="loading && products.length === 0"
          :error="errorMsg"
          :empty="!loading && displayProducts.length === 0"
          empty-title="未找到相关商品"
          empty-desc="请尝试更换商品关键词或取消“仅看有货”筛选"
          @retry="doSearch(true)"
        >
          <view :class="viewMode === 'grid' ? 'grid-2' : ''">
            <ProductCard
              v-for="p in displayProducts"
              :key="p.id"
              :product="p"
              :mode="viewMode"
              @quick-add="handleQuickAdd"
            />
          </view>
        </PageState>
      </view>
    </template>
  </view>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { catalogApi } from '@/api/catalog'
import { useCartStore } from '@/stores/cart'
import type { ProductItem } from '@/types/models'
import PageState from '@/components/PageState.vue'
import ProductCard from '@/components/ProductCard.vue'

const cartStore = useCartStore()
const keyword = ref('')
const searched = ref(false)
const loading = ref(false)
const errorMsg = ref('')
const products = ref<ProductItem[]>([])
const hotProducts = ref<ProductItem[]>([])
const sortBy = ref<'default' | 'price_asc'>('default')
const onlyInStock = ref(false)
const viewMode = ref<'grid' | 'list'>('grid')
const history = ref<string[]>((uni.getStorageSync('b2b_search_history') as string[]) || [])

const displayProducts = computed(() => {
  let list = onlyInStock.value ? products.value.filter((p) => p.total_available_qty > 0) : [...products.value]
  if (sortBy.value === 'price_asc') {
    list.sort((a, b) => Number(a.final_price || 0) - Number(b.final_price || 0))
  }
  return list
})

async function doSearch(reset = true) {
  const kw = keyword.value.trim()
  if (!kw) {
    uni.showToast({ title: '请输入搜索关键词', icon: 'none' })
    return
  }
  searched.value = true
  loading.value = true
  errorMsg.value = ''
  if (!history.value.includes(kw)) {
    history.value = [kw, ...history.value].slice(0, 10)
    uni.setStorageSync('b2b_search_history', history.value)
  }
  try {
    const res = await catalogApi.listProducts({ keyword: kw, page: 1, page_size: 30 })
    products.value = reset ? res.list : [...products.value, ...res.list]
  } catch (e: unknown) {
    errorMsg.value = (e as Error).message
  } finally {
    loading.value = false
  }
}

function resetSearch() {
  keyword.value = ''
  searched.value = false
}

function pickHistory(h: string) {
  keyword.value = h
  doSearch(true)
}

function clearHistory() {
  history.value = []
  uni.removeStorageSync('b2b_search_history')
}

async function handleQuickAdd(product: ProductItem) {
  const detail = await catalogApi.getProductDetail(product.id)
  const sku = detail.skus?.find((s) => s.available_qty > 0)
  if (!sku) return uni.showToast({ title: '当前缺货', icon: 'none' })
  await cartStore.quickAdd(sku.id, Math.max(1, sku.min_order_qty || 1))
}

onMounted(async () => {
  try {
    const res = await catalogApi.listProducts({ page: 1, page_size: 6 })
    hotProducts.value = res.list
  } catch {
    // 静默容错
  }
})
</script>

<style scoped lang="scss">
.search-page {
  min-height: 100vh;
  background: var(--ds-bg-page);
}
.search-header {
  position: sticky;
  top: 0;
  z-index: 20;
  display: flex;
  align-items: center;
  gap: 16rpx;
  padding: 16rpx 24rpx;
  background: var(--ds-bg-card);
  border-bottom: 1rpx solid var(--ds-border);
}
.input-pill {
  flex: 1;
  height: 74rpx;
  border-radius: 999rpx;
  background: var(--ds-surface-muted);
  padding: 0 22rpx;
  display: flex;
  align-items: center;
  gap: 10rpx;
}
.s-icon { font-size: 26rpx; color: var(--ds-text-muted); }
.search-input { flex: 1; font-size: 26rpx; color: var(--ds-text-primary); }
.clear-x { font-size: 32rpx; color: var(--ds-text-muted); padding: 0 6rpx; }
.search-cta { font-size: 27rpx; font-weight: 700; color: var(--ds-primary); }

.section-block { padding: 24rpx 20rpx 8rpx; }
.sec-head { display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 16rpx; padding: 0 4rpx; }
.sec-title { font-size: 29rpx; font-weight: 700; color: var(--ds-text-primary); }
.sec-sub { font-size: 21rpx; color: var(--ds-text-muted); }
.clear-btn { font-size: 23rpx; color: var(--ds-text-secondary); }
.history-tags { display: flex; flex-wrap: wrap; gap: 12rpx; }
.h-tag {
  background: var(--ds-bg-card);
  padding: 10rpx 24rpx;
  border-radius: 999rpx;
  font-size: 23rpx;
  color: var(--ds-text-primary);
}

.sort-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 18rpx 28rpx;
  background: var(--ds-bg-card);
  border-bottom: 1rpx solid var(--ds-border);
}
.sort-tab { font-size: 24rpx; color: var(--ds-text-secondary); font-weight: 500; }
.sort-tab.active { color: var(--ds-primary); font-weight: 700; }
.view-toggle {
  font-size: 22rpx;
  color: var(--ds-text-secondary);
  background: var(--ds-surface-muted);
  padding: 6rpx 16rpx;
  border-radius: 999rpx;
}

.result-wrap { padding: 20rpx 20rpx 40rpx; }
.grid-2 {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16rpx;
}
</style>
