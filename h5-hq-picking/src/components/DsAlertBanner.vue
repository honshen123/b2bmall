<template>
  <view class="ds-alert" :class="`tone-${tone}`">
    <view class="alert-head">
      <text class="alert-dot" />
      <text class="alert-title">{{ title }}</text>
    </view>
    <text v-if="description" class="alert-desc">{{ description }}</text>
    <slot />
  </view>
</template>

<script setup lang="ts">
withDefaults(
  defineProps<{
    title: string
    description?: string
    tone?: 'info' | 'warning' | 'error' | 'success'
  }>(),
  { description: '', tone: 'info' }
)
</script>

<style scoped lang="scss">
.ds-alert {
  border-radius: 14rpx;
  padding: 16rpx 20rpx;
  margin-bottom: 16rpx;
  border: 1rpx solid transparent;
}
.tone-info { background: var(--ds-info-bg); border-color: rgba(57, 132, 214, 0.25); color: var(--ds-primary-dark); }
.tone-warning { background: var(--ds-warning-bg); border-color: rgba(233, 154, 36, 0.32); color: #8A5300; }
.tone-error { background: var(--ds-error-bg); border-color: rgba(229, 72, 77, 0.3); color: var(--ds-error); }
.tone-success { background: var(--ds-success-bg); border-color: rgba(22, 163, 106, 0.25); color: var(--ds-success); }
.alert-head { display: flex; align-items: center; gap: 10rpx; }
.alert-dot { width: 10rpx; height: 10rpx; border-radius: 50%; background: currentColor; flex-shrink: 0; }
.alert-title { font-size: 24rpx; font-weight: 700; }
.alert-desc { display: block; font-size: 22rpx; opacity: 0.9; margin-top: 6rpx; line-height: 1.5; }
</style>
