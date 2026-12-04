<template>
  <view class="ds-thumb" :style="{ width: size, height: size }">
    <image v-if="src" :src="src" mode="aspectFill" class="img" />
    <view v-else class="placeholder">
      <text class="ph-code">SKU</text>
    </view>
    <text v-if="badge" class="corner-badge" :class="`tone-${badgeTone}`">{{ badge }}</text>
  </view>
</template>

<script setup lang="ts">
withDefaults(
  defineProps<{
    src?: string
    size?: string
    badge?: string
    badgeTone?: 'primary' | 'warning' | 'error'
  }>(),
  { src: '', size: '160rpx', badge: '', badgeTone: 'primary' }
)
</script>

<style scoped lang="scss">
.ds-thumb {
  position: relative;
  border-radius: 14rpx;
  overflow: hidden;
  background: var(--ds-bg-subtle);
  border: 1rpx solid var(--ds-border);
  flex-shrink: 0;
}
.img { width: 100%; height: 100%; display: block; }
.placeholder {
  width: 100%;
  height: 100%;
  display: flex;
  align-items: center;
  justify-content: center;
  background: linear-gradient(135deg, #F8FAFC 0%, #EEF2F7 100%);
}
.ph-code { font-size: 22rpx; font-weight: 700; color: var(--ds-text-muted); letter-spacing: 1rpx; }
.corner-badge {
  position: absolute;
  left: 8rpx;
  top: 8rpx;
  font-size: 18rpx;
  font-weight: 700;
  padding: 2rpx 8rpx;
  border-radius: 6rpx;
  line-height: 1.3;
}
.tone-primary { background: rgba(23, 59, 143, 0.88); color: #FFFFFF; }
.tone-warning { background: rgba(233, 154, 36, 0.92); color: #FFFFFF; }
.tone-error { background: rgba(229, 72, 77, 0.92); color: #FFFFFF; }
</style>
