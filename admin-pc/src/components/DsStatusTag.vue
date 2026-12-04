<template>
  <span class="ds-status-tag" :class="`tone-${spec.tone}`">
    <span class="dot" />{{ label || spec.label }}
  </span>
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

const spec = computed(() => (props.tone ? { label: props.label || props.status, tone: props.tone } : resolveStatusSpec(props.status, props.group)))
</script>

<style scoped lang="scss">
.ds-status-tag { display: inline-flex; align-items: center; gap: 6px; padding: 2px 10px; border-radius: var(--ds-radius-sm); font-size: 12px; font-weight: 600; line-height: 22px; }
.dot { width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
.tone-success { background: var(--ds-success-bg); color: var(--ds-success); }
.tone-warning { background: var(--ds-warning-bg); color: var(--ds-warning); }
.tone-error   { background: var(--ds-error-bg); color: var(--ds-error); }
.tone-info    { background: var(--ds-info-bg); color: var(--ds-info); }
.tone-neutral { background: var(--ds-bg-subtle); color: var(--ds-text-secondary); }
</style>
