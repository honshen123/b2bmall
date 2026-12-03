<template>
  <image
    class="ds-icon"
    :src="svgDataUri"
    mode="aspectFit"
    :style="{ width: pxSize, height: pxSize }"
    aria-hidden="true"
  />
</template>

<script setup lang="ts">
import { computed } from 'vue'

export type DsIconName =
  | 'search'
  | 'box'
  | 'clipboard'
  | 'cart'
  | 'sync'
  | 'check'
  | 'alert'
  | 'wifi-off'
  | 'store'
  | 'history'
  | 'chevron-right'
  | 'trash'
  | 'chart'

const props = withDefaults(
  defineProps<{
    name: DsIconName
    size?: 'sm' | 'md' | 'lg'
    color?: string
  }>(),
  { size: 'md', color: '#667085' }
)

const SIZE_MAP: Record<'sm' | 'md' | 'lg', string> = {
  sm: '30rpx',
  md: '38rpx',
  lg: '52rpx'
}

const PATHS: Record<DsIconName, string> = {
  search: '<circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/>',
  box: '<path d="M12 3l8 4.5v9L12 21l-8-4.5v-9L12 3z"/><path d="M12 12l8-4.5M12 12v9M12 12L4 7.5"/>',
  clipboard: '<path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/><path d="M9 12h6M9 16h4"/>',
  cart: '<circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M3 4h2l2.4 11.2a1 1 0 0 0 1 .8h9.8a1 1 0 0 0 1-.8L21 8H7"/>',
  sync: '<path d="M21 12a9 9 0 0 1-15.4 6.3M3 12a9 9 0 0 1 15.4-6.3"/><path d="M21 5v5h-5M3 19v-5h5"/>',
  check: '<circle cx="12" cy="12" r="9"/><path d="M8.5 12.5l2.3 2.3 4.7-5.1"/>',
  alert: '<circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16.5h.01"/>',
  'wifi-off': '<path d="M2 2l20 20M8.5 16.5a5 5 0 0 1 7 0M5 13a10 10 0 0 1 5.2-2.6M19 13a10 10 0 0 0-2.5-1.7M12 20h.01"/>',
  store: '<path d="M3 9l1.5-5h15L21 9M4 9v11h16V9M9 20v-6h6v6"/>',
  history: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3.5 2"/>',
  'chevron-right': '<path d="M9 6l6 6-6 6"/>',
  trash: '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 12a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2l1-12M9 7V4h6v3"/>',
  chart: '<line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/>'
}

const pxSize = computed(() => SIZE_MAP[props.size])
const svgDataUri = computed(() => {
  const stroke = props.color || '#667085'
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="${stroke}" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">${PATHS[props.name]}</svg>`
  return `data:image/svg+xml;utf8,${encodeURIComponent(svg)}`
})
</script>

<style scoped lang="scss">
.ds-icon { display: inline-block; flex-shrink: 0; vertical-align: middle; }
</style>
