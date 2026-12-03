<template>
  <view class="sync-pill" :class="status" @click="handleClick">
    <DsIcon :name="iconName" size="sm" :color="iconColor" />
    <text class="sync-text">{{ labelText }}</text>
    <text v-if="status === 'synced' && lastSyncAt" class="sync-time b2b-num">{{ lastSyncAt }}</text>
    <text v-if="status === 'failed' || status === 'offline'" class="sync-retry">点击重试</text>
  </view>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import DsIcon from './DsIcon.vue'
import type { DsIconName } from './DsIcon.vue'

export type SyncState = 'idle' | 'syncing' | 'synced' | 'failed' | 'offline' | 'updating'

const props = withDefaults(
  defineProps<{
    status?: SyncState
    version?: number
    lastSyncAt?: string
  }>(),
  { status: 'idle', version: 0, lastSyncAt: '' }
)

const emit = defineEmits<{ (e: 'retry'): void }>()

const iconName = computed<DsIconName>(() => {
  if (props.status === 'synced') return 'check'
  if (props.status === 'failed') return 'alert'
  if (props.status === 'offline') return 'wifi-off'
  return 'sync'
})

const iconColor = computed(() => {
  if (props.status === 'synced') return '#16A36A'
  if (props.status === 'failed' || props.status === 'offline') return '#DC4C4C'
  if (props.status === 'syncing' || props.status === 'updating') return '#2457A7'
  return '#667085'
})

const labelText = computed(() => {
  if (props.status === 'syncing') return '正在同步至门店...'
  if (props.status === 'updating') return '配货数据更新中...'
  if (props.status === 'synced') return props.version ? `已同步 v${props.version}` : '已同步至门店'
  if (props.status === 'failed') return '同步失败'
  if (props.status === 'offline') return '网络异常'
  return props.version ? `版本 v${props.version}` : '实时同步就绪'
})

function handleClick() {
  if (props.status === 'failed' || props.status === 'offline') {
    emit('retry')
  }
}
</script>

<style scoped lang="scss">
.sync-pill {
  display: inline-flex;
  align-items: center;
  gap: 8rpx;
  padding: 8rpx 16rpx;
  border-radius: var(--ds-radius-pill);
  min-height: 48rpx;
  font-size: 22rpx;
  font-weight: 600;
  background: var(--ds-surface-muted);
  color: var(--ds-text-secondary);
}
.sync-pill.synced {
  background: var(--ds-success-bg);
  color: var(--ds-success);
}
.sync-pill.syncing,
.sync-pill.updating {
  background: var(--ds-primary-soft);
  color: var(--ds-primary);
}
.sync-pill.failed,
.sync-pill.offline {
  background: var(--ds-error-bg);
  color: var(--ds-error);
}
.sync-time {
  font-size: 20rpx;
  opacity: 0.85;
}
.sync-retry {
  text-decoration: underline;
  margin-left: 4rpx;
}
</style>
