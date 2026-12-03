<template>
  <view class="prod-card" :class="`mode-${mode}`" @click="goDetail">
    <view class="media-wrap">
      <image v-if="product.cover_image" :src="product.cover_image" mode="aspectFill" class="media-img" />
      <view v-else class="media-placeholder">SKU</view>

      <text v-if="product.total_available_qty <= 0" class="corner-pill err">已售罄</text>
      <text v-else-if="product.total_available_qty <= 20" class="corner-pill warn">库存紧张</text>
      <text v-else-if="product.is_whole_case_only" class="corner-pill primary">整箱 {{ product.case_pack_qty }}</text>

      <text v-if="canSeeWholesale && product.price_source === 'AGREEMENT'" class="corner-right-pill">协议价</text>
    </view>

    <view class="info">
      <view class="top-block">
        <text class="title">{{ product.name }}</text>
        <view class="meta-line">
          <text class="meta-tag">起订 {{ product.min_order_qty }}{{ product.unit || '件' }}</text>
          <text class="meta-stock b2b-num" :class="stockTone">
            {{ product.total_available_qty > 0 ? `可配 ${product.total_available_qty}` : '已售罄' }}
          </text>
        </view>
      </view>

      <view class="bottom-row">
        <view class="price-box b2b-num">
          <view class="price-main">
            <text class="yen">¥</text>
            <text class="int">{{ displayPriceParts.i }}</text>
            <text class="dec">.{{ displayPriceParts.d }}</text>
            <text v-if="product.unit" class="unit">/{{ product.unit }}</text>
          </view>
          <text v-if="canSeeWholesale && Number(product.retail_price) > Number(product.final_price)" class="retail">
            零售 ¥{{ Number(product.retail_price).toFixed(2) }}
          </text>
          <text v-else-if="!canSeeWholesale" class="audit-tag">零售价 · 审核享批发</text>
        </view>

        <view
          class="cart-fab"
          :class="{ disabled: product.total_available_qty <= 0 }"
          @click.stop="onQuickAdd"
        >
          <text class="fab-plus">+</text>
        </view>
      </view>
    </view>
  </view>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useStoreInfoStore } from '@/stores/store'
import type { ProductItem } from '@/types/models'

const props = withDefaults(
  defineProps<{
    product: ProductItem
    mode?: 'grid' | 'list'
  }>(),
  { mode: 'grid' }
)
const emit = defineEmits<{ (e: 'quick-add', product: ProductItem): void }>()

const storeInfo = useStoreInfoStore()
const canSeeWholesale = computed(() => !storeInfo.profile || storeInfo.isApproved)

const displayPriceParts = computed(() => {
  const raw = canSeeWholesale.value ? props.product.final_price : (props.product.retail_price || props.product.final_price)
  const n = Number(raw || 0)
  const fixed = Number.isNaN(n) ? '0.00' : n.toFixed(2)
  const [i, d] = fixed.split('.')
  return { i: Number(i).toLocaleString('zh-CN'), d }
})

const stockTone = computed(() => {
  if (props.product.total_available_qty <= 0) return 'oos'
  if (props.product.total_available_qty <= 20) return 'low'
  return 'ok'
})

function goDetail() {
  uni.navigateTo({ url: `/pages/product/detail?id=${props.product.id}` })
}
function onQuickAdd() {
  if (props.product.total_available_qty <= 0) {
    uni.showToast({ title: '该商品当前已售罄', icon: 'none' })
    return
  }
  emit('quick-add', props.product)
}
</script>

<style scoped lang="scss">
.prod-card {
  background: var(--ds-bg-card);
  border-radius: var(--ds-radius-lg);
  overflow: hidden;
  box-shadow: var(--ds-shadow-xs);
}
.prod-card:active { opacity: 0.94; }

.prod-card.mode-grid { display: flex; flex-direction: column; }
.mode-grid .media-wrap { position: relative; width: 100%; height: 328rpx; background: var(--ds-bg-subtle); }
.mode-grid .info { padding: 18rpx; flex: 1; display: flex; flex-direction: column; justify-content: space-between; }

.prod-card.mode-list { display: flex; gap: 20rpx; padding: 18rpx; margin-bottom: 18rpx; }
.mode-list .media-wrap { position: relative; width: 200rpx; height: 200rpx; border-radius: 16rpx; overflow: hidden; background: var(--ds-bg-subtle); flex-shrink: 0; }
.mode-list .info { flex: 1; min-width: 0; display: flex; flex-direction: column; justify-content: space-between; }

.media-img { width: 100%; height: 100%; display: block; }
.media-placeholder { width: 100%; height: 100%; display: flex; align-items: center; justify-content: center; color: var(--ds-text-muted); font-size: 24rpx; font-weight: 700; }
.corner-pill {
  position: absolute;
  left: 12rpx;
  top: 12rpx;
  font-size: 19rpx;
  font-weight: 700;
  color: #FFFFFF;
  padding: 4rpx 12rpx;
  border-radius: 999rpx;
}
.corner-pill.primary { background: rgba(24, 60, 120, 0.88); }
.corner-pill.warn { background: rgba(217, 130, 24, 0.92); }
.corner-pill.err { background: rgba(220, 62, 66, 0.92); }
.corner-right-pill {
  position: absolute;
  right: 12rpx;
  bottom: 12rpx;
  font-size: 19rpx;
  font-weight: 700;
  color: var(--ds-primary);
  background: rgba(255, 255, 255, 0.94);
  padding: 3rpx 10rpx;
  border-radius: var(--ds-radius-sm);
  box-shadow: 0 2rpx 6rpx rgba(23, 32, 51, 0.12);
}

.title {
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
  font-size: 27rpx;
  font-weight: 600;
  line-height: 1.38;
  color: var(--ds-text-primary);
}
.meta-line { display: flex; align-items: center; justify-content: space-between; gap: 8rpx; margin-top: 10rpx; }
.meta-tag { font-size: 20rpx; color: var(--ds-text-secondary); background: var(--ds-surface-muted); padding: 2rpx 10rpx; border-radius: 6rpx; }
.meta-stock { font-size: 20rpx; font-weight: 600; }
.meta-stock.ok { color: var(--ds-success); }
.meta-stock.low { color: var(--ds-warning); }
.meta-stock.oos { color: var(--ds-error); }

.bottom-row { display: flex; align-items: flex-end; justify-content: space-between; gap: 8rpx; margin-top: 14rpx; }
.price-box { min-width: 0; }
.price-main { display: flex; align-items: baseline; line-height: 1.1; }
.yen { font-size: 22rpx; font-weight: 700; color: var(--ds-primary); margin-right: 2rpx; }
.int { font-size: 38rpx; font-weight: 800; color: var(--ds-primary); letter-spacing: -0.5rpx; }
.dec { font-size: 22rpx; font-weight: 700; color: var(--ds-primary); }
.unit { font-size: 20rpx; color: var(--ds-text-muted); margin-left: 3rpx; }
.retail { display: block; font-size: 20rpx; color: var(--ds-text-muted); text-decoration: line-through; margin-top: 4rpx; }
.audit-tag { display: block; font-size: 19rpx; color: var(--ds-warning); font-weight: 600; margin-top: 4rpx; }

.cart-fab {
  width: 60rpx;
  height: 60rpx;
  border-radius: 50%;
  background: var(--ds-primary);
  color: #FFFFFF;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  box-shadow: 0 4rpx 12rpx rgba(36, 87, 167, 0.25);
}
.cart-fab.disabled { background: var(--ds-surface-muted); color: var(--ds-text-muted); box-shadow: none; }
.fab-plus { font-size: 34rpx; font-weight: 700; line-height: 1; margin-top: -2rpx; }
</style>
