<template>
  <view class="ds-bottom-spacer" />
  <view class="ds-bottom-bar">
    <view class="bar-inner">
      <slot />
    </view>
  </view>
</template>

<script setup lang="ts"></script>

<style scoped lang="scss">
.ds-bottom-spacer { height: 132rpx; }
.ds-bottom-bar {
  position: fixed;
  left: 0;
  right: 0;
  bottom: 0;
  z-index: 30;
  background: var(--ds-bg-card);
  border-top: 1rpx solid var(--ds-border);
  padding: 16rpx 24rpx calc(16rpx + constant(safe-area-inset-bottom));
  padding: 16rpx 24rpx calc(16rpx + env(safe-area-inset-bottom));
  box-shadow: var(--ds-dock-shadow);
}
.bar-inner { max-width: 1120px; margin: 0 auto; display: flex; align-items: center; justify-content: space-between; gap: 16rpx; }
</style>
