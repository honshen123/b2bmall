<template>
  <view class="h5-container">
    <ActiveStoreBanner />

    <view class="body">
      <DsStateBlock :loading="loading" :empty="!loading && !product" empty-title="未找到该商品" empty-desc="请返回选品列表重新选择商品">
      <template v-if="product">
        <view class="hq-card hero-card">
          <image :src="product.cover_image" mode="aspectFill" class="hero-img" />
          <view class="hero-meta">
            <view class="tag-line">
              <DsStatusTag
                :label="product.price_source === 'AGREEMENT' ? '门店协议价生效' : '总部统一批发价'"
                :tone="product.price_source === 'AGREEMENT' ? 'info' : 'neutral'"
              />
              <DsStatusTag
                :label="product.total_available_qty > 0 ? `总可配 ${product.total_available_qty}` : '缺货'"
                :tone="product.total_available_qty > 0 ? 'success' : 'error'"
              />
            </view>
            <text class="title">{{ product.name }}</text>
            <view class="price-band">
              <text class="main-price b2b-num">{{ formatCurrency(product.final_price) }}</text>
              <text class="retail-price b2b-num">建议零售 {{ formatCurrency(product.retail_price) }}</text>
            </view>
            <text class="sub">
              起订量 {{ product.min_order_qty }}{{ product.unit || '件' }} ·
              {{ product.is_whole_case_only ? `仅限整箱 (${product.case_pack_qty}/箱)` : `支持散件 (箱规 ${product.case_pack_qty})` }}
            </text>
          </view>
        </view>

        <view class="hq-card">
          <view class="sec-head">
            <text class="sec-title">规格与批量加购矩阵</text>
            <text class="sec-sub">可同时勾选多个 SKU 一次性写入该门店共享购物车</text>
          </view>

          <view v-for="sku in product.skus || []" :key="sku.id" class="sku-row">
            <view class="sku-left">
              <view class="sku-title-row">
                <text class="sku-name">{{ sku.sku_name }}</text>
                <text class="sku-code">{{ sku.sku_code }}</text>
              </view>
              <text class="sku-spec">{{ sku.spec_text }}</text>
              <view class="sku-meta-row">
                <text class="sku-price b2b-num">{{ formatCurrency(sku.final_price) }}</text>
                <text class="sku-stock" :class="sku.available_qty > 0 ? 'ok' : 'oos'">
                  库存 {{ sku.available_qty }}
                </text>
                <text class="sku-rule">
                  起订 {{ sku.min_order_qty }} · {{ sku.is_whole_case_only ? `整箱 ${sku.case_pack_qty}` : '可散件' }}
                </text>
              </view>
            </view>

            <view class="sku-right">
              <DsQtyStepper
                :model-value="qtyMap[sku.id] || 0"
                :min-order-qty="sku.min_order_qty || 1"
                :case-pack-qty="sku.case_pack_qty || 1"
                :whole-case-only="Boolean(sku.is_whole_case_only)"
                :max="sku.available_qty"
                :disabled="sku.available_qty <= 0"
                @update:model-value="(v) => (qtyMap[sku.id] = v)"
                @below-min="() => (qtyMap[sku.id] = 0)"
              />
              <text v-if="(qtyMap[sku.id] || 0) > 0" class="line-sub b2b-num">
                小计 {{ formatCurrency((qtyMap[sku.id] || 0) * Number(sku.final_price || 0)) }}
              </text>
            </view>
          </view>
        </view>
      </template>
      </DsStateBlock>
    </view>

    <DsBottomBar v-if="product">
      <view class="bar-left">
        <text class="bar-label">已选 {{ selectedSkuCount }} 个规格 / {{ selectedTotalQty }} 件</text>
        <text class="bar-amt b2b-num">{{ formatCurrency(selectedTotalAmount) }}</text>
      </view>
      <button
        class="hq-btn-primary bar-btn"
        :loading="submitting"
        :disabled="selectedTotalQty <= 0"
        @click="batchAdd"
      >
        批量加入配货车
      </button>
    </DsBottomBar>
  </view>
</template>

<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import { h5Api } from '@/api/h5'
import { useActiveStoreStore } from '@/stores/activeStore'
import { useHqCartStore } from '@/stores/cart'
import { formatCurrency } from '@/utils/format'
import type { ProductItem } from '@/types/models'
import ActiveStoreBanner from '@/components/ActiveStoreBanner.vue'
import DsBottomBar from '@/components/DsBottomBar.vue'
import DsQtyStepper from '@/components/DsQtyStepper.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'
import DsStateBlock from '@/components/DsStateBlock.vue'

const activeStore = useActiveStoreStore()
const cartStore = useHqCartStore()

const productId = ref(0)
const product = ref<ProductItem | null>(null)
const qtyMap = reactive<Record<number, number>>({})
const loading = ref(false)
const submitting = ref(false)

const selectedSkuCount = computed(() => Object.values(qtyMap).filter((q) => q > 0).length)
const selectedTotalQty = computed(() => Object.values(qtyMap).reduce((sum, q) => sum + (q > 0 ? q : 0), 0))
const selectedTotalAmount = computed(() => {
  if (!product.value?.skus) return 0
  return product.value.skus.reduce((sum, sku) => {
    const q = qtyMap[sku.id] || 0
    return sum + q * Number(sku.final_price || 0)
  }, 0)
})

async function loadDetail() {
  loading.value = true
  try {
    const res = await h5Api.listStoreProducts(activeStore.storeId, { page: 1, page_size: 100 })
    product.value = res.list.find((p) => p.id === productId.value) || null
  } finally {
    loading.value = false
  }
}

async function batchAdd() {
  const items = Object.entries(qtyMap)
    .filter(([, q]) => q > 0)
    .map(([sku_id, qty]) => ({ sku_id: Number(sku_id), qty }))
  if (!items.length) return uni.showToast({ title: '请先选择配货数量', icon: 'none' })
  submitting.value = true
  try {
    cartStore.snapshot = await h5Api.batchAddCart(activeStore.storeId, items)
    uni.showToast({ title: '已同步至门店共享购物车', icon: 'success' })
    uni.redirectTo({ url: '/pages/cart/index' })
  } finally {
    submitting.value = false
  }
}

onLoad((opts) => {
  productId.value = Number(opts?.id || 0)
  if (productId.value && activeStore.storeId) loadDetail()
})
</script>

<style scoped lang="scss">
.body {
  padding: 20rpx 24rpx 24rpx;
}

.hero-card {
  padding: 24rpx;
}

.hero-img {
  width: 100%;
  height: 400rpx;
  border-radius: 14rpx;
  background: var(--ds-bg-subtle);
  margin-bottom: 18rpx;
}

.tag-line {
  display: flex;
  align-items: center;
  gap: 10rpx;
  margin-bottom: 12rpx;
}

.title {
  display: block;
  font-size: 34rpx;
  font-weight: 700;
  color: var(--ds-text-primary);
  line-height: 1.35;
}

.price-band {
  display: flex;
  align-items: baseline;
  gap: 14rpx;
  margin-top: 12rpx;
}

.main-price {
  font-size: 38rpx;
  font-weight: 700;
  color: var(--ds-primary);
}

.retail-price {
  font-size: 23rpx;
  color: var(--ds-text-muted);
  text-decoration: line-through;
}

.sub {
  display: block;
  font-size: 23rpx;
  color: var(--ds-text-secondary);
  margin-top: 10rpx;
}

.sec-head {
  margin-bottom: 14rpx;
}

.sec-title {
  display: block;
  font-size: 29rpx;
  font-weight: 700;
  color: var(--ds-text-primary);
}

.sec-sub {
  display: block;
  font-size: 22rpx;
  color: var(--ds-text-secondary);
  margin-top: 4rpx;
}

.sku-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 16rpx;
  padding: 20rpx 0;
  border-bottom: 2rpx solid var(--ds-border);
}

.sku-row:last-child {
  border-bottom: none;
}

.sku-left {
  flex: 1;
  min-width: 0;
}

.sku-title-row {
  display: flex;
  align-items: center;
  gap: 8rpx;
  flex-wrap: wrap;
}

.sku-name {
  font-size: 27rpx;
  font-weight: 700;
  color: var(--ds-text-primary);
}

.sku-code {
  font-size: 20rpx;
  color: var(--ds-text-muted);
}

.sku-spec {
  display: block;
  font-size: 22rpx;
  color: var(--ds-text-secondary);
  margin-top: 4rpx;
}

.sku-meta-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 12rpx;
  margin-top: 8rpx;
}

.sku-price {
  font-size: 26rpx;
  font-weight: 700;
  color: var(--ds-primary);
}

.sku-stock {
  font-size: 22rpx;
  font-weight: 600;
}

.sku-stock.ok {
  color: var(--ds-success);
}

.sku-stock.oos {
  color: var(--ds-error);
}

.sku-rule {
  font-size: 21rpx;
  color: var(--ds-text-muted);
}

.sku-right {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 8rpx;
}

.line-sub {
  font-size: 21rpx;
  color: var(--ds-text-secondary);
}

.bar-left {
  display: flex;
  flex-direction: column;
}

.bar-label {
  font-size: 22rpx;
  color: var(--ds-text-secondary);
}

.bar-amt {
  font-size: 34rpx;
  font-weight: 700;
  color: var(--ds-primary);
}

.bar-btn {
  width: 290rpx;
  margin: 0;
}
</style>
