<template>
  <view v-if="visible" class="sheet-mask" @click="$emit('cancel')">
    <view class="sheet-card" @click.stop>
      <view class="sheet-head">
        <text class="sheet-title">{{ title }}</text>
        <text v-if="description" class="sheet-desc">{{ description }}</text>
      </view>
      <view class="sheet-body">
        <slot />
      </view>
      <view class="sheet-actions">
        <button class="hq-btn-outline btn" @click="$emit('cancel')">返回核对</button>
        <button class="hq-btn-primary btn" :loading="loading" @click="$emit('confirm')">{{ confirmText }}</button>
      </view>
    </view>
  </view>
</template>

<script setup lang="ts">
withDefaults(
  defineProps<{
    visible: boolean
    title: string
    description?: string
    confirmText?: string
    loading?: boolean
  }>(),
  { description: '', confirmText: '确认提交', loading: false }
)
defineEmits<{ (e: 'cancel'): void; (e: 'confirm'): void }>()
</script>

<style scoped lang="scss">
.sheet-mask {
  position: fixed;
  inset: 0;
  z-index: 60;
  background: rgba(15, 23, 42, 0.52);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 32rpx;
}
.sheet-card {
  width: 100%;
  max-width: 500px;
  background: var(--ds-bg-card);
  border-radius: 20rpx;
  border: 1rpx solid var(--ds-border);
  overflow: hidden;
  box-shadow: 0 16px 40px rgba(15, 23, 42, 0.16);
}
.sheet-head {
  padding: 26rpx 28rpx 20rpx;
  background: var(--ds-bg-subtle);
  border-bottom: 1rpx solid var(--ds-border);
}
.sheet-title {
  display: block;
  font-size: 32rpx;
  font-weight: 700;
  color: var(--ds-text-primary);
}
.sheet-desc {
  display: block;
  font-size: 23rpx;
  color: var(--ds-text-secondary);
  margin-top: 8rpx;
  line-height: 1.55;
}
.sheet-body {
  padding: 24rpx 28rpx;
}
.sheet-actions {
  display: flex;
  gap: 16rpx;
  padding: 18rpx 28rpx 24rpx;
  border-top: 1rpx solid var(--ds-border);
  background: var(--ds-bg-card);
}
.btn { flex: 1; margin: 0; }
</style>
