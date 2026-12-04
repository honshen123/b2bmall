<template>
  <view class="ds-kpi" :class="[`accent-${tone}`, { clickable }]" @click="clickable && $emit('click')">
    <view class="kpi-top">
      <text class="kpi-label">{{ label }}</text>
      <text class="kpi-dot" :class="`dot-${tone}`" />
    </view>
    <text class="kpi-val b2b-num" :class="`tone-${tone}`">{{ value }}</text>
    <text v-if="hint" class="kpi-hint">{{ hint }}</text>
  </view>
</template>

<script setup lang="ts">
withDefaults(
  defineProps<{
    label: string
    value: string | number
    hint?: string
    tone?: 'default' | 'primary' | 'success' | 'warning' | 'error'
    clickable?: boolean
  }>(),
  { hint: '', tone: 'default', clickable: false }
)
defineEmits<{ (e: 'click'): void }>()
</script>

<style scoped lang="scss">
.ds-kpi {
  background: var(--ds-bg-card);
  border: 1rpx solid var(--ds-border);
  border-top: 6rpx solid var(--ds-border);
  border-radius: 16rpx;
  padding: 20rpx 22rpx;
  box-shadow: var(--ds-shadow-xs);
}
.ds-kpi.accent-primary { border-top-color: var(--ds-primary); }
.ds-kpi.accent-success { border-top-color: var(--ds-success); }
.ds-kpi.accent-warning { border-top-color: var(--ds-warning); }
.ds-kpi.accent-error   { border-top-color: var(--ds-error); }
.ds-kpi.clickable:active { background: var(--ds-bg-subtle); }
.kpi-top { display: flex; justify-content: space-between; align-items: center; gap: 8rpx; }
.kpi-label { font-size: 22rpx; color: var(--ds-text-secondary); font-weight: 600; }
.kpi-dot { width: 10rpx; height: 10rpx; border-radius: 50%; background: var(--ds-border-strong); flex-shrink: 0; }
.dot-primary { background: var(--ds-primary); }
.dot-success { background: var(--ds-success); }
.dot-warning { background: var(--ds-warning); }
.dot-error   { background: var(--ds-error); }
.kpi-val {
  display: block;
  font-size: 38rpx;
  font-weight: 700;
  color: var(--ds-text-primary);
  margin-top: 10rpx;
  line-height: 1.2;
}
.kpi-val.tone-primary { color: var(--ds-primary); }
.kpi-val.tone-success { color: var(--ds-success); }
.kpi-val.tone-warning { color: var(--ds-warning); }
.kpi-val.tone-error   { color: var(--ds-error); }
.kpi-hint { display: block; font-size: 20rpx; color: var(--ds-text-muted); margin-top: 6rpx; }
</style>
