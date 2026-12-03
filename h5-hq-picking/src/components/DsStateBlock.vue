<template>
  <view v-if="loading" class="state-skeleton">
    <view class="sk-line lg" />
    <view class="sk-line md" />
    <view class="sk-line sm" />
  </view>
  <view v-else-if="error" class="state-box error">
    <view class="st-icon err">
      <DsIcon :name="isNetworkErr ? 'wifi-off' : 'alert'" size="lg" color="#DC4C4C" />
    </view>
    <text class="st-title">{{ isNetworkErr ? '网络连接异常' : '数据加载失败' }}</text>
    <text class="st-desc">{{ error }}</text>
    <button class="hq-btn-outline retry-btn" @click="$emit('retry')">重新加载</button>
  </view>
  <view v-else-if="empty" class="state-box">
    <view class="st-icon empty">
      <DsIcon name="box" size="lg" color="#98A2B3" />
    </view>
    <text class="st-title">{{ emptyTitle }}</text>
    <text v-if="emptyDesc" class="st-desc">{{ emptyDesc }}</text>
    <slot name="action" />
  </view>
  <slot v-else />
</template>

<script setup lang="ts">
import { computed } from 'vue'
import DsIcon from './DsIcon.vue'

const props = withDefaults(
  defineProps<{
    loading?: boolean
    error?: string
    empty?: boolean
    emptyTitle?: string
    emptyDesc?: string
  }>(),
  { loading: false, error: '', empty: false, emptyTitle: '暂无业务数据', emptyDesc: '' }
)
defineEmits<{ (e: 'retry'): void }>()

const isNetworkErr = computed(() => /网络|timeout|fail|连接/i.test(props.error || ''))
</script>

<style scoped lang="scss">
.state-skeleton {
  background: var(--ds-bg-card);
  border: 1rpx solid var(--ds-border);
  border-radius: var(--ds-radius-lg);
  padding: 28rpx 24rpx;
  display: flex;
  flex-direction: column;
  gap: 16rpx;
  animation: hqPulse 1.4s ease-in-out infinite;
}
.sk-line {
  height: 28rpx;
  border-radius: var(--ds-radius-sm);
  background: var(--ds-surface-muted);
}
.sk-line.lg { width: 65%; height: 34rpx; }
.sk-line.md { width: 90%; }
.sk-line.sm { width: 48%; }
.state-box {
  text-align: center;
  padding: 76rpx 32rpx;
  background: var(--ds-bg-card);
  border: 1rpx solid var(--ds-border);
  border-radius: var(--ds-radius-lg);
  display: flex;
  flex-direction: column;
  align-items: center;
}
.state-box.error {
  border-color: rgba(220, 76, 76, 0.3);
  background: var(--ds-danger-bg);
}
.st-icon {
  width: 96rpx;
  height: 96rpx;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  margin-bottom: 18rpx;
}
.st-icon.err { background: var(--ds-error-bg); }
.st-icon.empty { background: var(--ds-surface-muted); }
.st-title { display: block; font-size: 29rpx; font-weight: 700; color: var(--ds-text-primary); }
.st-desc { display: block; font-size: 23rpx; color: var(--ds-text-secondary); margin-top: 10rpx; line-height: 1.5; }
.retry-btn { width: 220rpx; margin: 24rpx auto 0; }
</style>
