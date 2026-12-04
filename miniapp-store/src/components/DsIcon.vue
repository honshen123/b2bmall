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
  | 'scan'
  | 'bell'
  | 'cart'
  | 'box'
  | 'clipboard'
  | 'receipt'
  | 'alert'
  | 'check'
  | 'truck'
  | 'headset'
  | 'pin'
  | 'chevron-right'
  | 'shield'
  | 'check-plain'

const props = withDefaults(
  defineProps<{
    name: DsIconName
    size?: 'xs' | 'sm' | 'md' | 'lg'
    color?: string
  }>(),
  {
    size: 'md',
    color: '#667085'
  }
)

const SIZE_MAP: Record<'xs' | 'sm' | 'md' | 'lg', string> = {
  xs: '20rpx',
  sm: '32rpx',
  md: '40rpx',
  lg: '56rpx'
}

const PATHS: Record<DsIconName, string> = {
  search: '<circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/>',
  scan: '<path d="M4 8V5a1 1 0 0 1 1-1h3M16 4h3a1 1 0 0 1 1 1v3M20 16v3a1 1 0 0 1-1 1h-3M8 20H5a1 1 0 0 1-1-1v-3M4 12h16"/>',
  bell: '<path d="M18 8a6 6 0 1 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/>',
  cart: '<circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M3 4h2l2.4 11.2a1 1 0 0 0 1 .8h9.8a1 1 0 0 0 1-.8L21 8H7"/>',
  box: '<path d="M12 3l8 4.5v9L12 21l-8-4.5v-9L12 3z"/><path d="M12 12l8-4.5M12 12v9M12 12L4 7.5"/>',
  clipboard: '<path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/><path d="M9 12h6M9 16h4"/>',
  receipt: '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2V3z"/><path d="M9 8h6M9 12h6M9 16h3"/>',
  alert: '<circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16.5h.01"/>',
  check: '<circle cx="12" cy="12" r="9"/><path d="M8.5 12.5l2.3 2.3 4.7-5.1"/>',
  truck: '<path d="M3 7h11v9H3zM14 10h4l3 3v3h-7z"/><circle cx="7.5" cy="17.5" r="1.8"/><circle cx="17.5" cy="17.5" r="1.8"/>',
  headset: '<path d="M4 13a8 8 0 0 1 16 0"/><rect x="3" y="13" width="3.5" height="6" rx="1.5"/><rect x="17.5" y="13" width="3.5" height="6" rx="1.5"/>',
  pin: '<path d="M12 21s6-5.4 6-11a6 6 0 1 0-12 0c0 5.6 6 11 6 11z"/><circle cx="12" cy="10" r="2.2"/>',
  'chevron-right': '<path d="M9 6l6 6-6 6"/>',
  shield: '<path d="M12 3l7 3v5c0 4.5-3 8.2-7 10-4-1.8-7-5.5-7-10V6l7-3z"/><path d="M9.5 12l1.8 1.8 3.4-3.6"/>',
  'check-plain': '<path d="M5 13l4 4L19 7"/>'
}

const pxSize = computed(() => SIZE_MAP[props.size])

const svgDataUri = computed(() => {
  const stroke = props.color || '#667085'
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="${stroke}" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">${PATHS[props.name]}</svg>`
  return `data:image/svg+xml;utf8,${encodeURIComponent(svg)}`
})
</script>

<style scoped lang="scss">
.ds-icon {
  display: inline-block;
  flex-shrink: 0;
  vertical-align: middle;
}
</style>
