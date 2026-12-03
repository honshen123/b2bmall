<template>
  <scroll-view scroll-x class="timeline-scroll">
    <view class="ds-timeline">
      <view v-for="(node, idx) in activeNodes" :key="node.key" class="tl-item" :class="node.state">
        <view class="tl-track">
          <view class="tl-node">
            <DsIcon v-if="node.state === 'done'" name="check-plain" size="xs" color="#FFFFFF" />
            <text v-else-if="node.state === 'error'" class="tl-check">!</text>
            <view v-else class="tl-core" />
          </view>
          <view v-if="idx < activeNodes.length - 1" class="tl-bar" :class="{ filled: node.state === 'done' }" />
        </view>
        <text class="tl-label">{{ node.label }}</text>
      </view>
    </view>
  </scroll-view>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import DsIcon from './DsIcon.vue'

const props = defineProps<{
  status: string
  erpPushStatus?: string
}>()

const activeNodes = computed(() => {
  if (props.status === 'CANCELLED' || props.status === 'CLOSED') {
    return [
      { key: 'PENDING_CONFIRM', label: '已创建', state: 'done' },
      { key: 'CANCELLED', label: props.status === 'CANCELLED' ? '已取消' : '已关闭', state: 'error' }
    ]
  }
  const flow = [
    { key: 'PENDING_CONFIRM', label: '待确认' },
    { key: 'PENDING_PAY', label: '待付款' },
    { key: 'PAID', label: '已付款' },
    { key: 'ERP_SYNC', label: 'ERP同步' },
    { key: 'PAID_PENDING_SHIP', label: '待出库' },
    { key: 'PARTIAL_SHIPPED', label: '部分发货' },
    { key: 'SHIPPED', label: '已发货' },
    { key: 'COMPLETED', label: '已完成' }
  ]
  const rankMap: Record<string, number> = {
    PENDING_CONFIRM: 0,
    PENDING_PAY: 1,
    PAID_PENDING_SHIP: props.erpPushStatus === 'SUCCESS' ? 4 : 3,
    PARTIAL_SHIPPED: 5,
    SHIPPED: 6,
    PARTIAL_RECEIVED: 6,
    COMPLETED: 7
  }
  const curRank = rankMap[props.status] ?? 1
  return flow
    .filter((n) => n.key !== 'PARTIAL_SHIPPED' || props.status === 'PARTIAL_SHIPPED')
    .map((n) => {
      const idx = flow.findIndex((f) => f.key === n.key)
      return {
        ...n,
        state: idx < curRank ? 'done' : idx === curRank ? 'current' : 'todo'
      }
    })
})
</script>

<style scoped lang="scss">
.timeline-scroll {
  width: 100%;
  white-space: nowrap;
}
.ds-timeline {
  display: inline-flex;
  align-items: flex-start;
  padding: 20rpx 4rpx 8rpx;
  min-width: 100%;
}
.tl-item {
  display: inline-flex;
  flex-direction: column;
  align-items: flex-start;
  min-width: 112rpx;
  flex: 1;
}
.tl-track {
  display: flex;
  align-items: center;
  width: 100%;
  margin-bottom: 12rpx;
}
.tl-node {
  width: 30rpx;
  height: 30rpx;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  background: var(--ds-bg-subtle);
  border: 2rpx solid var(--ds-border-strong);
}
.tl-core {
  width: 10rpx;
  height: 10rpx;
  border-radius: 50%;
  background: var(--ds-text-muted);
}
.tl-check {
  font-size: 18rpx;
  font-weight: 800;
  color: #FFFFFF;
  line-height: 1;
}
.tl-bar {
  flex: 1;
  height: 4rpx;
  background: var(--ds-border);
  margin: 0 6rpx;
  border-radius: 4rpx;
}
.tl-bar.filled {
  background: var(--ds-success);
}
.tl-label {
  font-size: 21rpx;
  color: var(--ds-text-muted);
  font-weight: 500;
}
.tl-item.done .tl-node {
  background: var(--ds-success);
  border-color: var(--ds-success);
}
.tl-item.done .tl-label {
  color: var(--ds-text-secondary);
}
.tl-item.current .tl-node {
  background: var(--ds-primary);
  border-color: var(--ds-primary);
  box-shadow: 0 0 0 6rpx rgba(36, 87, 214, 0.16);
}
.tl-item.current .tl-core {
  background: #FFFFFF;
}
.tl-item.current .tl-label {
  color: var(--ds-primary);
  font-weight: 700;
}
.tl-item.error .tl-node {
  background: var(--ds-error);
  border-color: var(--ds-error);
}
.tl-item.error .tl-label {
  color: var(--ds-error);
  font-weight: 700;
}
</style>
