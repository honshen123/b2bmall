<template>
  <DsStatusTag :label="meta.label" :tone="tone" />
</template>

<script setup lang="ts">
import { computed } from 'vue'
import DsStatusTag from './DsStatusTag.vue'
import { getOrderStatusMeta } from '@/constants/orderStatus'

const props = defineProps<{ status: string }>()
const meta = computed(() => getOrderStatusMeta(props.status))

const tone = computed<'success' | 'warning' | 'error' | 'info' | 'neutral'>(() => {
  const s = (props.status || '').toUpperCase()
  if (['COMPLETED', 'PAID', 'SHIPPED', 'RECEIVED'].includes(s)) return 'success'
  if (['PENDING_CONFIRM', 'PENDING_PAY', 'PARTIAL_SHIPPED', 'PARTIAL_RECEIVED'].includes(s)) return 'warning'
  if (['CANCELLED', 'CLOSED', 'FAILED', 'REJECTED'].includes(s)) return 'error'
  if (['PAID_PENDING_SHIP', 'PROCESSING'].includes(s)) return 'info'
  return 'neutral'
})
</script>
