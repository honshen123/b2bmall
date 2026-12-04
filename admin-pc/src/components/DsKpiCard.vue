<template>
  <div
    class="ds-kpi-card"
    :class="[`accent-${tone}`, { clickable, 'soft-bg': softBg, featured }]"
    @click="clickable && $emit('click')"
  >
    <div class="kpi-body">
      <div class="kpi-left">
        <div v-if="icon" class="kpi-icon-circle" :class="`ic-${tone}`" aria-hidden="true">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" v-html="iconSvg" />
        </div>
        <div class="kpi-text">
          <div class="kpi-top">
            <span class="kpi-label">{{ label }}</span>
            <span v-if="statusText" class="kpi-pill" :class="`pill-${tone}`">{{ statusText }}</span>
          </div>
          <div class="kpi-value b2b-num" :class="valueToneClass">{{ value }}</div>
          <div v-if="trend" class="kpi-trend-line b2b-num" :class="`tr-${trendTone}`">
            {{ trendTone === 'up' ? '↑' : trendTone === 'down' ? '↓' : '' }} {{ trend }}
          </div>
          <div v-else-if="sub" class="kpi-sub">{{ sub }}</div>
        </div>
      </div>

      <!-- 微型趋势折线面积图（仅在传入真实序列数据时渲染） -->
      <svg
        v-if="sparkPaths"
        class="spark-svg"
        viewBox="0 0 96 42"
        preserveAspectRatio="none"
        aria-hidden="true"
      >
        <defs>
          <linearGradient :id="gradId" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0%" :stop-color="sparkStroke" stop-opacity="0.26" />
            <stop offset="100%" :stop-color="sparkStroke" stop-opacity="0.01" />
          </linearGradient>
        </defs>
        <path :d="sparkPaths.area" :fill="`url(#${gradId})`" />
        <path :d="sparkPaths.line" fill="none" :stroke="sparkStroke" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" />
      </svg>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue'

export type KpiIconName = 'cart' | 'yen' | 'wallet' | 'box' | 'truck' | 'store' | 'alert' | 'check'

const props = withDefaults(
  defineProps<{
    label: string
    value: string | number
    sub?: string
    icon?: KpiIconName | ''
    tone?: 'default' | 'primary' | 'success' | 'warning' | 'error'
    sparkline?: number[]
    sparkColor?: string
    softBg?: boolean
    featured?: boolean
    statusText?: string
    trend?: string
    trendTone?: 'up' | 'down' | 'flat'
    clickable?: boolean
  }>(),
  {
    sub: '',
    icon: '',
    tone: 'primary',
    sparkline: undefined,
    sparkColor: '',
    softBg: false,
    featured: false,
    statusText: '',
    trend: '',
    trendTone: 'flat',
    clickable: false
  }
)
defineEmits<{ (e: 'click'): void }>()

const ICON_MAP: Record<KpiIconName, string> = {
  cart: '<circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M3 4h2l2.4 11.2a1 1 0 0 0 1 .8h9.8a1 1 0 0 0 1-.8L21 8H7"/>',
  yen: '<path d="M6 4l6 8 6-8M12 12v9M7 14h10M7 18h10"/>',
  wallet: '<rect x="3" y="6" width="18" height="13" rx="2"/><path d="M16 12h4"/>',
  box: '<path d="M12 3l8 4.5v9L12 21l-8-4.5v-9L12 3z"/><path d="M12 12l8-4.5M12 12v9M12 12L4 7.5"/>',
  truck: '<path d="M3 7h11v9H3zM14 10h4l3 3v3h-7z"/><circle cx="7.5" cy="17.5" r="1.8"/><circle cx="17.5" cy="17.5" r="1.8"/>',
  store: '<path d="M3 9l1.5-5h15L21 9M4 9v11h16V9M9 20v-6h6v6"/>',
  alert: '<path d="M10.3 3.9L1.8 18.5a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/>',
  check: '<path d="M20 6L9 17l-5-5"/>'
}

const iconSvg = computed(() => (props.icon ? ICON_MAP[props.icon] : ''))
const gradId = `spk-${Math.random().toString(36).slice(2, 8)}`

const sparkStroke = computed(() => {
  if (props.sparkColor) return props.sparkColor
  if (props.tone === 'warning') return '#E9A23B'
  if (props.tone === 'error') return '#DC4C4C'
  if (props.tone === 'success') return '#16A36A'
  return '#2457A7'
})

const sparkPaths = computed(() => {
  const arr = props.sparkline
  if (!arr || arr.length < 2) return null
  const w = 96, h = 42, pad = 4
  const min = Math.min(...arr)
  const max = Math.max(...arr)
  const span = max - min || 1
  const pts = arr.map((v, i) => ({
    x: (i / (arr.length - 1)) * w,
    y: h - pad - ((v - min) / span) * (h - pad * 2)
  }))
  const line = pts.map((p, i) => `${i === 0 ? 'M' : 'L'} ${p.x.toFixed(1)} ${p.y.toFixed(1)}`).join(' ')
  const area = `${line} L ${w} ${h} L 0 ${h} Z`
  return { line, area }
})

const valueToneClass = computed(() => {
  if (props.featured) return 'tone-primary'
  if (props.tone === 'warning') return 'tone-warning'
  if (props.tone === 'error') return 'tone-error'
  return 'tone-default'
})
</script>

<style scoped lang="scss">
.ds-kpi-card {
  position: relative;
  min-height: 108px;
  background: var(--ds-bg-card);
  border: 1px solid var(--ds-border);
  border-radius: var(--ds-radius-lg);
  padding: 16px 16px 14px;
  box-shadow: var(--ds-shadow-xs);
  transition: border-color 0.14s ease, box-shadow 0.14s ease;
}
.ds-kpi-card.featured {
  background: var(--ds-bg-subtle);
  border-color: rgba(36, 87, 167, 0.22);
}
.ds-kpi-card.soft-bg.accent-warning {
  background: var(--ds-warning-bg);
  border-color: rgba(233, 162, 59, 0.34);
}
.ds-kpi-card.soft-bg.accent-error {
  background: var(--ds-error-bg);
  border-color: rgba(220, 76, 76, 0.32);
}
.ds-kpi-card.clickable { cursor: pointer; }
.ds-kpi-card.clickable:hover {
  border-color: rgba(36, 87, 167, 0.38);
  box-shadow: var(--ds-shadow-sm);
}

.kpi-body {
  display: flex;
  justify-content: space-between;
  align-items: flex-end;
  gap: 8px;
}
.kpi-left {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  min-width: 0;
}
.kpi-icon-circle {
  width: 36px;
  height: 36px;
  border-radius: 50%;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  color: #FFFFFF;
  background: #2457A7;
}
.kpi-icon-circle svg { width: 18px; height: 18px; }
.kpi-icon-circle.ic-default { background: #2457A7; }
.kpi-icon-circle.ic-warning { background: #E9A23B; }
.kpi-icon-circle.ic-success { background: #16A36A; }
.kpi-icon-circle.ic-error   { background: var(--ds-danger); }

.kpi-text { min-width: 0; }
.kpi-top { display: flex; align-items: center; gap: 6px; }
.kpi-label { font-size: 13px; color: var(--ds-text-secondary); font-weight: 500; white-space: nowrap; }

.kpi-pill {
  font-size: 10.5px;
  font-weight: 600;
  padding: 1px 6px;
  border-radius: 999px;
  background: var(--ds-surface-muted);
  color: var(--ds-text-secondary);
}
.pill-primary { background: var(--ds-primary-soft); color: var(--ds-primary); }
.pill-success { background: var(--ds-success-bg); color: var(--ds-success); }
.pill-warning { background: rgba(233, 162, 59, 0.18); color: var(--ds-warning); }
.pill-error   { background: var(--ds-error-bg); color: var(--ds-danger); }

.kpi-value {
  font-size: 24px;
  font-weight: 700;
  color: var(--ds-text-primary);
  margin-top: 6px;
  line-height: 1.15;
  letter-spacing: -0.5px;
}
.kpi-value.tone-primary { color: var(--ds-text-primary); }
.kpi-value.tone-warning { color: var(--ds-warning); }
.kpi-value.tone-error   { color: var(--ds-danger); }

.kpi-trend-line { font-size: 12px; font-weight: 600; margin-top: 6px; }
.kpi-trend-line.tr-up { color: var(--ds-success); }
.kpi-trend-line.tr-down { color: var(--ds-danger); }
.kpi-trend-line.tr-flat { color: var(--ds-text-muted); }

.kpi-sub { font-size: 11.5px; color: var(--ds-text-muted); margin-top: 5px; line-height: 1.35; }

.spark-svg {
  width: 84px;
  height: 38px;
  flex-shrink: 0;
  margin-bottom: 2px;
}
</style>
