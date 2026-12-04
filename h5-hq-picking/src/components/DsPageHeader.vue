<template>
  <view class="ds-page-header">
    <view class="head-main">
      <view class="title-row">
        <text v-if="eyebrow" class="eyebrow">{{ eyebrow }}</text>
        <text class="title">{{ title }}</text>
      </view>
      <text v-if="subtitle" class="subtitle">{{ subtitle }}</text>
    </view>
    <view v-if="$slots.actions" class="head-actions">
      <slot name="actions" />
    </view>
  </view>
</template>

<script setup lang="ts">
defineProps<{
  title: string
  subtitle?: string
  eyebrow?: string
}>()
</script>

<style scoped lang="scss">
.ds-page-header {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 16rpx;
  flex-wrap: wrap;
  margin-bottom: 20rpx;
}
.head-main { flex: 1; min-width: 240rpx; }
.title-row { display: flex; align-items: center; gap: 12rpx; flex-wrap: wrap; }
.eyebrow {
  font-size: 20rpx;
  font-weight: 700;
  color: var(--ds-primary);
  background: var(--ds-primary-soft);
  padding: 3rpx 12rpx;
  border-radius: var(--ds-radius-sm);
}
.title { font-size: 36rpx; font-weight: 700; color: var(--ds-text-primary); line-height: 1.3; }
.subtitle { display: block; font-size: 23rpx; color: var(--ds-text-secondary); margin-top: 6rpx; line-height: 1.45; }
.head-actions { display: flex; align-items: center; gap: 12rpx; flex-shrink: 0; }
</style>
