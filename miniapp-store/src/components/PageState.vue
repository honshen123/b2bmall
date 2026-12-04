<template>
  <view v-if="loading" class="skeleton-wrap">
    <view v-for="n in skeletonCount" :key="n" class="sk-card">
      <view class="sk-thumb" />
      <view class="sk-lines">
        <view class="sk-line w80" />
        <view class="sk-line w55" />
        <view class="sk-line w40" />
      </view>
    </view>
  </view>
  <view v-else-if="error" class="state-box">
    <view class="state-icon err">
      <DsIcon name="alert" size="lg" color="#DC4C4C" />
    </view>
    <text class="state-title">{{ isNetworkError ? '网络连接异常' : '数据加载失败' }}</text>
    <text class="state-desc">{{ error }}</text>
    <button class="retry-btn" @click="$emit('retry')">重新加载</button>
  </view>
  <view v-else-if="empty" class="state-box">
    <view class="state-icon empty">
      <DsIcon :name="emptyIconName" size="lg" color="#98A2B3" />
    </view>
    <text class="state-title">{{ emptyTitle }}</text>
    <text class="state-desc">{{ emptyDesc }}</text>
    <slot name="empty-action" />
  </view>
  <slot v-else />
</template>

<script setup lang="ts">
import { computed } from 'vue'
import DsIcon from './DsIcon.vue'
import type { DsIconName } from './DsIcon.vue'

const props = withDefaults(
  defineProps<{
    loading?: boolean
    error?: string
    empty?: boolean
    emptyType?: 'default' | 'cart' | 'goods' | 'order' | 'picking'
    emptyTitle?: string
    emptyDesc?: string
    skeletonCount?: number
  }>(),
  {
    loading: false,
    error: '',
    empty: false,
    emptyType: 'default',
    emptyTitle: '暂无相关记录',
    emptyDesc: '当前筛选条件下暂无数据',
    skeletonCount: 3
  }
)

defineEmits<{ (e: 'retry'): void }>()

const isNetworkError = computed(() => /网络|timeout|fail|连接/i.test(props.error || ''))

const emptyIconName = computed<DsIconName>(() => {
  if (props.emptyType === 'cart') return 'cart'
  if (props.emptyType === 'goods') return 'box'
  if (props.emptyType === 'picking') return 'clipboard'
  if (props.emptyType === 'order') return 'receipt'
  return 'box'
})
</script>

<style scoped lang="scss">
.skeleton-wrap {
  display: flex;
  flex-direction: column;
  gap: 20rpx;
  padding: 16rpx 0;
}
.sk-card {
  display: flex;
  gap: 22rpx;
  background: var(--ds-bg-card);
  border-radius: var(--ds-radius-lg);
  padding: 24rpx;
  border: 1rpx solid var(--ds-border);
  animation: b2bPulse 1.4s ease-in-out infinite;
}
.sk-thumb {
  width: 156rpx;
  height: 156rpx;
  border-radius: 18rpx;
  background: var(--ds-surface-muted);
  flex-shrink: 0;
}
.sk-lines {
  flex: 1;
  display: flex;
  flex-direction: column;
  justify-content: center;
  gap: 18rpx;
}
.sk-line {
  height: 24rpx;
  border-radius: 8rpx;
  background: var(--ds-surface-muted);
}
.w80 { width: 82%; }
.w55 { width: 56%; }
.w40 { width: 42%; }

.state-box {
  display: flex;
  flex-direction: column;
  align-items: center;
  padding: 112rpx 48rpx;
  text-align: center;
}
.state-icon {
  width: 104rpx;
  height: 104rpx;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  margin-bottom: 22rpx;
}
.state-icon.err {
  background: var(--ds-error-bg);
}
.state-icon.empty {
  background: var(--ds-surface-muted);
}
.state-title {
  font-size: 30rpx;
  font-weight: 600;
  color: var(--ds-text-primary);
  margin-bottom: 8rpx;
}
.state-desc {
  font-size: 24rpx;
  color: var(--ds-text-secondary);
  margin-bottom: 28rpx;
  line-height: 1.55;
}
.retry-btn {
  background: var(--ds-primary);
  color: #FFFFFF;
  font-size: 26rpx;
  font-weight: 600;
  padding: 0 48rpx;
  height: var(--ds-ctrl-h-lg);
  line-height: var(--ds-ctrl-h-lg);
  border-radius: 999rpx;
  border: none;
  transition: opacity 0.12s ease, background-color 0.12s ease;
}
.retry-btn:active {
  background: var(--ds-primary-dark);
}
</style>
