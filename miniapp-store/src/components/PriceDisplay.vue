<template>
  <view class="price-wrap b2b-num">
    <!-- 严格门店审核权限防护：未审核通过仅展示零售价，绝不泄露批发/协议价 -->
    <template v-if="canSeeWholesale">
      <view class="main-row">
        <text class="tag" :class="priceSource === 'AGREEMENT' ? 'tag-agreement' : 'tag-wholesale'">
          {{ priceSource === 'AGREEMENT' ? '协议价' : '批发价' }}
        </text>
        <text class="yen">¥</text>
        <text class="int-part">{{ intPart }}</text>
        <text class="dec-part">.{{ decPart }}</text>
        <text v-if="unit" class="unit">/{{ unit }}</text>
      </view>
      <view v-if="retailPrice && Number(retailPrice) > Number(finalPrice)" class="retail-row">
        <text class="retail-label">零售参考</text>
        <text class="retail-val">¥{{ Number(retailPrice).toFixed(2) }}</text>
      </view>
    </template>
    <template v-else>
      <view class="main-row">
        <text class="tag tag-retail">零售价</text>
        <text class="yen">¥</text>
        <text class="int-part">{{ retailParts.i }}</text>
        <text class="dec-part">.{{ retailParts.d }}</text>
        <text v-if="unit" class="unit">/{{ unit }}</text>
      </view>
      <view class="audit-hint">门店审核通过后解锁批发价</view>
    </template>
  </view>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useStoreInfoStore } from '@/stores/store'

const props = defineProps<{
  finalPrice: string | number
  retailPrice?: string | number
  priceSource?: 'AGREEMENT' | 'WHOLESALE'
  unit?: string
}>()

const storeInfo = useStoreInfoStore()
const canSeeWholesale = computed(() => !storeInfo.profile || storeInfo.isApproved)

function splitNum(val: string | number | undefined) {
  const n = Number(val || 0)
  const fixed = Number.isNaN(n) ? '0.00' : n.toFixed(2)
  const [i, d] = fixed.split('.')
  return { i: Number(i).toLocaleString('zh-CN'), d }
}

const formattedParts = computed(() => splitNum(props.finalPrice))
const retailParts = computed(() => splitNum(props.retailPrice ?? props.finalPrice))

const intPart = computed(() => formattedParts.value.i)
const decPart = computed(() => formattedParts.value.d)
</script>

<style scoped lang="scss">
.price-wrap { display: flex; flex-direction: column; gap: 4rpx; }
.main-row { display: flex; align-items: baseline; line-height: 1.1; }
.tag {
  font-size: 19rpx;
  padding: 3rpx 10rpx;
  border-radius: var(--ds-radius-sm);
  margin-right: 8rpx;
  font-weight: 600;
  align-self: center;
}
.tag-agreement { background: var(--ds-primary-soft); color: var(--ds-primary); }
.tag-wholesale { background: var(--ds-surface-muted); color: var(--ds-text-secondary); }
.tag-retail { background: var(--ds-warning-bg); color: var(--ds-warning); }
.yen { font-size: 22rpx; font-weight: 700; color: var(--ds-primary); margin-right: 2rpx; }
.int-part { font-size: 36rpx; font-weight: 800; color: var(--ds-primary); letter-spacing: -0.5rpx; }
.dec-part { font-size: 22rpx; font-weight: 700; color: var(--ds-primary); }
.unit { font-size: 20rpx; color: var(--ds-text-muted); margin-left: 4rpx; font-weight: 500; }
.retail-row { display: flex; align-items: center; gap: 6rpx; font-size: 20rpx; color: var(--ds-text-muted); }
.retail-val { text-decoration: line-through; }
.audit-hint { font-size: 19rpx; color: var(--ds-warning); font-weight: 600; }
</style>
