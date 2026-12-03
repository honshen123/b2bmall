<template>
  <text class="ds-tag" :class="`tone-${spec.tone}`">
    <text class="dot" />{{ label || spec.label }}
  </text>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { resolveStatusSpec, type SemanticTone } from '@/constants/statusMap'

const props = withDefaults(
  defineProps<{
    status?: string
    group?: 'order' | 'picking' | 'erp'
    label?: string
    tone?: SemanticTone
  }>(),
  { status: '', group: 'order', label: '', tone: undefined }
)

const spec = computed(() => {
  if (props.tone) return { label: props.label || props.status, tone: props.tone }
  return resolveStatusSpec(props.status, props.group)
})
</script>

<style scoped lang="scss">
.ds-tag {
  display: inline-flex;
  align-items: center;
  gap: 8rpx;
  padding: 4rpx 14rpx;
  border-radius: var(--ds-radius-sm);
  font-size: 22rpx;
  font-weight: 600;
  line-height: 1.4;
}
.dot { width: 10rpx; height: 10rpx; border-radius: 50%; background: currentColor; }
.tone-success { background: var(--ds-success-bg); color: var(--ds-success); }
.tone-warning { background: var(--ds-warning-bg); color: var(--ds-warning); }
.tone-error   { background: var(--ds-error-bg); color: var(--ds-error); }
.tone-info    { background: var(--ds-info-bg); color: var(--ds-info); }
.tone-neutral { background: var(--ds-bg-subtle); color: var(--ds-text-secondary); }
</style>
