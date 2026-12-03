<template>
  <div class="dashboard-wrap">
    <!-- 顶部经营驾驶舱标题与数据更新时间栏 -->
    <div class="dash-hero-bar">
      <div>
        <h1 class="hero-title">经营驾驶舱</h1>
        <p class="hero-sub">实时掌握业务动态，助力高效运营</p>
      </div>
      <div class="hero-actions">
        <el-select v-model="range" size="default" style="width: 128px" @change="loadData">
          <el-option label="最近 7 天" value="7d" />
          <el-option label="最近 30 天" value="30d" />
        </el-select>
        <span v-if="lastUpdatedAt" class="update-time b2b-num">数据更新时间：{{ lastUpdatedAt }}</span>
        <el-button circle size="small" :loading="loading" title="刷新数据" @click="loadData"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg></el-button>
      </div>
    </div>

    <!-- 第一部分：核心 KPI 数据卡片（四列两行 + 圆形语义图标 + 真实微型趋势图） -->
    <div class="kpi-grid-4">
      <DsKpiCard
        label="今日订单数"
        icon="cart"
        :value="formatQty(overview.today_orders as number)"
        :sparkline="orderSparkline"
        sub="今日已生成订货单"
        tone="primary"
        clickable
        v-perm="'order:list'" @click="router.push('/orders')"
      />
      <DsKpiCard
        label="今日销售金额"
        icon="yen"
        :value="formatCurrency(overview.today_gmv as number)"
        :sparkline="salesSparkline"
        sub="今日有效实付成交"
        tone="primary"
        featured
        clickable
        @click="router.push('/finance/reports')"
      />
      <DsKpiCard
        label="待付款订单"
        icon="wallet"
        :value="formatQty(overview.pending_pay_orders as number)"
        :sparkline="orderSparkline"
        spark-color="#DC4C4C"
        sub="库存预占待门店支付"
        tone="primary"
        clickable
        v-perm="'order:list'" @click="router.push('/orders')"
      />
      <DsKpiCard
        label="待出库订单"
        icon="box"
        :value="formatQty(overview.pending_ship_orders as number)"
        :sparkline="orderSparkline"
        sub="已付款待仓库拣货"
        tone="primary"
        clickable
        v-perm="'order:list'" @click="router.push('/orders')"
      />

      <DsKpiCard
        label="已发货订单"
        icon="truck"
        :value="formatQty(overview.shipped_orders as number)"
        :sparkline="orderSparkline"
        sub="多包裹物流实时回传"
        tone="primary"
        clickable
        @click="router.push('/logistics')"
      />
      <DsKpiCard
        label="活跃门店"
        icon="store"
        :value="formatQty(overview.active_stores as number)"
        :sparkline="salesSparkline"
        :sub="Number(overview.pending_stores || 0) > 0 ? `含 ${Number(overview.pending_stores)} 家待审核` : '合作门店正常履约'"
        tone="primary"
        clickable
        @click="router.push('/stores')"
      />
      <DsKpiCard
        label="库存预警 SKU"
        icon="alert"
        :value="formatQty(overview.low_stock_skus as number)"
        :sparkline="orderSparkline"
        spark-color="#E9A23B"
        sub="低于安全库存阈值"
        :tone="Number(overview.low_stock_skus || 0) > 0 ? 'warning' : 'success'"
        :soft-bg="Number(overview.low_stock_skus || 0) > 0"
        clickable
        @click="router.push('/inventory')"
      />
      <DsKpiCard
        label="ERP 同步异常"
        icon="check"
        :value="formatQty(erpFailures)"
        :sparkline="orderSparkline"
        :spark-color="erpFailures > 0 ? '#DC4C4C' : '#16A36A'"
        sub="近 24 小时 OpenAPI 失败数"
        :tone="erpFailures > 0 ? 'error' : 'success'"
        :soft-bg="erpFailures > 0"
        clickable
        v-perm="'erp:logs'" @click="router.push('/erp/openapi')"
      />
    </div>

    <!-- 第二部分：双列 ECharts 趋势分析 -->
    <div class="dash-grid-2">
      <div class="page-card chart-card">
        <div class="chart-head">
          <h3><span class="title-ico blue" aria-hidden="true"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg></span>近 7 天订单趋势</h3>
          <el-radio-group v-model="orderDays" size="small" @change="renderTrends">
            <el-radio-button :value="7">近7天</el-radio-button>
            <el-radio-button :value="30">近30天</el-radio-button>
          </el-radio-group>
        </div>
        <div v-show="dailyTrend.length > 0" ref="orderTrendEl" class="chart-box" />
        <div v-if="!loading && dailyTrend.length === 0" class="empty-hint">暂无订单趋势数据</div>
      </div>

      <div class="page-card chart-card">
        <div class="chart-head">
          <h3><span class="title-ico blue">¥</span>近 30 天销售金额趋势</h3>
          <el-radio-group v-model="range" size="small" @change="loadData">
            <el-radio-button value="7d">近7天</el-radio-button>
            <el-radio-button value="30d">近30天</el-radio-button>
          </el-radio-group>
        </div>
        <div ref="salesTrendEl" class="chart-box" />
      </div>
    </div>

    <!-- 第三 & 四部分：门店采购排行（含占比） + 聚水潭 ERP 同步健康度环形仪表盘 -->
    <div class="dash-grid-2">
      <div class="page-card rank-card">
        <div class="chart-head">
          <h3><span class="title-ico amber" aria-hidden="true"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg></span>门店采购排行</h3>
          <el-button link type="primary" size="small" @click="router.push('/stats/stores')">查看更多 &gt;</el-button>
        </div>
        <div v-if="topStores.length === 0" class="empty-hint">暂无门店采购排行数据</div>
        <div v-else class="rank-list">
          <div
            v-for="(item, idx) in topStores"
            :key="item.name + idx"
            class="rank-row"
            @click="router.push('/stats/stores')"
          >
            <span class="rank-no b2b-num">{{ idx + 1 }}</span>
            <span class="rank-name" :title="item.name">{{ item.name }}</span>
            <span class="rank-amt b2b-num">{{ formatCurrency(item.amount) }}</span>
            <div class="rank-bar-track">
              <div class="rank-bar-fill" :style="{ width: `${item.pct}%` }" />
            </div>
            <span class="rank-share b2b-num">{{ item.share }}%</span>
          </div>
        </div>
      </div>

      <div class="page-card erp-card" v-perm="'erp:logs'" @click="router.push('/erp/openapi')">
        <div class="chart-head">
          <h3><span class="title-ico green" aria-hidden="true"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></span>聚水潭 ERP 同步健康度</h3>
          <el-button link type="primary" size="small" @click.stop="router.push('/erp/openapi')">查看更多 &gt;</el-button>
        </div>

        <div class="erp-panel-3col">
          <!-- 左侧环形健康度仪表盘（ECharts 真实实例） -->
          <div ref="erpHealthEl" class="donut-box" />

          <!-- 中列核心同步状态 -->
          <div class="erp-col-mid">
            <div class="erp-status-line">
              <span class="s-dot" :class="erpFailures > 0 ? 'warn' : 'ok'" />
              <span class="s-k">连接状态</span>
              <span class="s-v" :class="erpFailures > 0 ? 'warn' : 'ok'">{{ erpConnectedText }}</span>
            </div>
            <div v-if="erpOrderSync" class="erp-status-line">
              <span class="s-dot ok" />
              <span class="s-k">订单同步</span>
              <span class="s-v ok">{{ erpOrderSync }}</span>
            </div>
            <div v-if="erpInventorySync" class="erp-status-line">
              <span class="s-dot ok" />
              <span class="s-k">库存同步</span>
              <span class="s-v ok">{{ erpInventorySync }}</span>
            </div>
            <div v-if="erpLogisticsSync" class="erp-status-line">
              <span class="s-dot ok" />
              <span class="s-k">物流回传</span>
              <span class="s-v ok">{{ erpLogisticsSync }}</span>
            </div>
          </div>

          <!-- 右列异常与最近同步时间 -->
          <div class="erp-col-right">
            <div class="erp-stat-pair">
              <span class="sk">同步异常</span>
              <span class="sv b2b-num" :class="erpFailures > 0 ? 'err' : ''">{{ formatQty(erpFailures) }}</span>
            </div>
            <div v-if="erpLastSyncAt" class="erp-stat-pair">
              <span class="sk">最近同步</span>
              <span class="sv b2b-num">{{ erpLastSyncAt }}</span>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- 扩展经营分析（保留商品销售排行、订单状态分布与配货完成率） -->
    <div class="dash-grid-3">
      <div class="page-card chart-card">
        <div class="chart-head">
          <h3>商品销售排行</h3>
          <el-button link type="primary" size="small" @click="router.push('/stats/products')">完整报表 &gt;</el-button>
        </div>
        <div v-show="(overview.product_rankings as unknown[])?.length" ref="productRankEl" class="chart-box sm" />
        <div v-if="!loading && !(overview.product_rankings as unknown[])?.length" class="empty-hint">暂无商品销售排行数据</div>
      </div>

      <div class="page-card chart-card">
        <div class="chart-head">
          <h3>订单状态分布</h3>
        </div>
        <div ref="orderDistEl" class="chart-box sm" />
      </div>

      <div class="page-card chart-card">
        <div class="chart-head">
          <h3>配货完成率</h3>
          <el-button link type="primary" size="small" @click="router.push('/picking-lists')">配货工作台 &gt;</el-button>
        </div>
        <div ref="pickingRateEl" class="chart-box sm" />
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import * as echarts from 'echarts'
import { adminApi } from '@/api/admin'
import { formatCurrency, formatQty } from '@/utils/format'
import DsKpiCard from '@/components/DsKpiCard.vue'

const router = useRouter()
const range = ref<'7d' | '30d'>('30d')
const orderDays = ref<7 | 30>(7)
const loading = ref(false)
const lastUpdatedAt = ref('')
const overview = ref<Record<string, unknown>>({})
const erpOverview = ref<Record<string, unknown>>({})
const financeData = ref<Array<Record<string, unknown>>>([])

const orderTrendEl = ref<HTMLElement>()
const salesTrendEl = ref<HTMLElement>()
const productRankEl = ref<HTMLElement>()
const orderDistEl = ref<HTMLElement>()
const pickingRateEl = ref<HTMLElement>()
const erpHealthEl = ref<HTMLElement>()

const chartInstances: echarts.ECharts[] = []

const dailyTrend = computed(
  () => (overview.value.daily_trend as Array<{ date: string; amount: number; count: number }>) || []
)

const orderSparkline = computed(() => {
  const arr = dailyTrend.value.slice(-10).map((d) => Number(d.count || 0))
  return arr.length >= 2 ? arr : undefined
})

const salesSparkline = computed(() => {
  const arr = dailyTrend.value.slice(-10).map((d) => Number(d.amount || 0))
  return arr.length >= 2 ? arr : undefined
})

const erpFailures = computed(() =>
  Number(erpOverview.value.last_24h_failures ?? erpOverview.value.failed_count ?? 0)
)

const erpHealthNum = computed(() => {
  const rate = erpOverview.value.success_rate ?? erpOverview.value.health_rate
  if (rate !== undefined && rate !== null && rate !== '') return Math.min(100, Math.max(0, Number(rate)))
  const total = Number(erpOverview.value.last_24h_total || 0)
  if (total > 0) return Math.min(100, Math.max(0, ((total - erpFailures.value) / total) * 100))
  return erpFailures.value === 0 ? 100 : 0
})

const erpConnectedText = computed(() =>
  erpOverview.value.driver_status === 'ERROR' || erpFailures.value > 0 ? '存在异常' : '已连接'
)

const erpOrderSync = computed(() => String(erpOverview.value.order_sync_status || ''))
const erpInventorySync = computed(() => String(erpOverview.value.inventory_sync_status || ''))
const erpLogisticsSync = computed(() => String(erpOverview.value.logistics_sync_status || ''))
const erpLastSyncAt = computed(() => String(erpOverview.value.last_sync_at || ''))

const topStores = computed(() => {
  const list = (overview.value.store_rankings as Array<{ name: string; amount: number }>) || []
  const sliced = list.slice(0, 5)
  const totalAmt = list.reduce((s, x) => s + Number(x.amount || 0), 0) || 1
  const maxAmt = Math.max(...sliced.map((s) => Number(s.amount || 0)), 1)
  return sliced.map((s) => {
    const amt = Number(s.amount || 0)
    return {
      name: s.name,
      amount: amt,
      pct: Math.max(8, Math.round((amt / maxAmt) * 100)),
      share: ((amt / totalAmt) * 100).toFixed(1)
    }
  })
})

const commonTooltip = {
  backgroundColor: '#FFFFFF',
  borderColor: '#E7EBF2',
  borderWidth: 1,
  padding: [8, 12],
  textStyle: { color: '#172033', fontSize: 12 }
}

const cleanYAxis = {
  type: 'value' as const,
  axisLine: { show: false },
  axisTick: { show: false },
  axisLabel: { color: '#667085', fontSize: 11 },
  splitLine: { lineStyle: { color: '#EDF1F7', type: 'dashed' as const } }
}

const cleanXAxis = (data: string[]) => ({
  type: 'category' as const,
  boundaryGap: false,
  data,
  axisLine: { lineStyle: { color: '#E7EBF2' } },
  axisTick: { show: false },
  axisLabel: { color: '#667085', fontSize: 11, margin: 10 }
})

function formatShortDate(raw: string) {
  if (!raw) return ''
  return raw.length >= 10 ? raw.slice(5, 10).replace('-', '/') : raw
}

function formatAxisCurrency(v: number) {
  if (v >= 10000) return `¥${(v / 10000).toFixed(1)}w`
  return `¥${v}`
}

function mountChart(el: HTMLElement | undefined, option: echarts.EChartsOption) {
  if (!el) return
  const existing = echarts.getInstanceByDom(el)
  const chart = existing || echarts.init(el)
  if (!existing) chartInstances.push(chart)
  chart.setOption(option, true)
}

function handleResize() {
  chartInstances.forEach((c) => c.resize())
}

function renderTrends() {
  const subtleArea = new echarts.graphic.LinearGradient(0, 0, 0, 1, [
    { offset: 0, color: 'rgba(36, 87, 167, 0.18)' },
    { offset: 1, color: 'rgba(36, 87, 167, 0.01)' }
  ])

  const ordSlice = dailyTrend.value.slice(-orderDays.value)
  mountChart(orderTrendEl.value, {
    tooltip: { trigger: 'axis', ...commonTooltip, valueFormatter: (v) => `${v} 单` },
    grid: { left: 40, right: 16, top: 14, bottom: 26 },
    xAxis: cleanXAxis(ordSlice.map((d) => formatShortDate(d.date))),
    yAxis: cleanYAxis,
    series: [
      {
        name: '订单数',
        type: 'line',
        smooth: 0.35,
        symbol: 'circle',
        symbolSize: 7,
        lineStyle: { width: 2.2, color: '#2457A7' },
        itemStyle: { color: '#FFFFFF', borderColor: '#2457A7', borderWidth: 2 },
        areaStyle: { color: subtleArea },
        data: ordSlice.map((d) => Number(d.count || 0))
      }
    ]
  })

  const salesSrc = financeData.value.length
    ? financeData.value.map((r) => ({ date: formatShortDate(String(r.report_date || '')), amount: Number(r.total_amount || 0) }))
    : dailyTrend.value.map((d) => ({ date: formatShortDate(d.date), amount: Number(d.amount || 0) }))

  mountChart(salesTrendEl.value, {
    tooltip: { trigger: 'axis', ...commonTooltip, valueFormatter: (v) => `¥${Number(v || 0).toLocaleString('zh-CN', { minimumFractionDigits: 2 })}` },
    grid: { left: 54, right: 16, top: 14, bottom: 26 },
    xAxis: cleanXAxis(salesSrc.map((d) => d.date)),
    yAxis: {
      ...cleanYAxis,
      axisLabel: { color: '#667085', fontSize: 11, formatter: formatAxisCurrency }
    },
    series: [
      {
        name: '销售金额',
        type: 'line',
        smooth: 0.35,
        symbol: 'circle',
        symbolSize: 7,
        lineStyle: { width: 2.2, color: '#2457A7' },
        itemStyle: { color: '#FFFFFF', borderColor: '#2457A7', borderWidth: 2 },
        areaStyle: { color: subtleArea },
        data: salesSrc.map((d) => d.amount)
      }
    ]
  })
}

async function loadData() {
  loading.value = true
  try {
    const [ov, erp, fin] = await Promise.all([
      adminApi.statsOverview(),
      adminApi.erpOverview().catch(() => ({})),
      adminApi.financeReports({ range: range.value }).catch(() => ({ list: [] }))
    ])
    overview.value = ov || {}
    erpOverview.value = (erp as Record<string, unknown>) || {}
    financeData.value = Array.isArray(fin) ? fin : (((fin as Record<string, unknown>)?.list as Array<Record<string, unknown>>) || [])

    const now = new Date()
    const pad = (n: number) => String(n).padStart(2, '0')
    lastUpdatedAt.value = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())} ${pad(now.getHours())}:${pad(now.getMinutes())}:${pad(now.getSeconds())}`

    renderTrends()

    const productRanks = (overview.value.product_rankings as Array<{ name: string; amount: number }>) || []
    mountChart(productRankEl.value, {
      tooltip: { trigger: 'axis', ...commonTooltip },
      grid: { left: 96, right: 18, top: 10, bottom: 22 },
      xAxis: cleanYAxis,
      yAxis: {
        type: 'category',
        data: productRanks.slice(0, 6).map((p) => p.name),
        axisLine: { show: false },
        axisTick: { show: false },
        axisLabel: { color: '#475467', fontSize: 11 }
      },
      series: [
        {
          name: '销售额',
          type: 'bar',
          barMaxWidth: 14,
          data: productRanks.slice(0, 6).map((p) => Number(p.amount || 0)),
          itemStyle: { color: '#2457A7', borderRadius: [0, 4, 4, 0] }
        }
      ]
    })

    mountChart(orderDistEl.value, {
      tooltip: { trigger: 'item', ...commonTooltip },
      legend: { bottom: 0, icon: 'circle', itemWidth: 8, itemHeight: 8, textStyle: { color: '#475467', fontSize: 11 } },
      color: ['#E9A23B', '#4F83C8', '#2457A7', '#16A36A'],
      series: [
        {
          name: '订单状态',
          type: 'pie',
          radius: ['52%', '74%'],
          center: ['50%', '43%'],
          itemStyle: { borderColor: '#FFFFFF', borderWidth: 2 },
          label: { show: false },
          data: [
            { name: '待付款', value: Number(overview.value.pending_pay_orders || 0) },
            { name: '待出库', value: Number(overview.value.pending_ship_orders || 0) },
            { name: '已发货', value: Number(overview.value.shipped_orders || 0) },
            { name: '已完成', value: Number(overview.value.completed_orders || 0) }
          ]
        }
      ]
    })

    mountChart(erpHealthEl.value, {
      tooltip: { formatter: '同步健康度：{c}%', ...commonTooltip },
      series: [
        {
          type: 'gauge',
          startAngle: 90,
          endAngle: -270,
          min: 0,
          max: 100,
          radius: '92%',
          progress: {
            show: true,
            width: 9,
            roundCap: true,
            itemStyle: { color: erpFailures.value > 0 ? '#E9A23B' : '#16A36A' }
          },
          axisLine: { roundCap: true, lineStyle: { width: 9, color: [[1, '#EDF1F7']] } },
          pointer: { show: false },
          axisTick: { show: false },
          splitLine: { show: false },
          axisLabel: { show: false },
          detail: {
            valueAnimation: true,
            fontSize: 17,
            fontWeight: 700,
            color: '#172033',
            offsetCenter: [0, '-10%'],
            formatter: (v: number) => `${v.toFixed(1)}%`
          },
          title: { offsetCenter: [0, '30%'], fontSize: 11, color: '#667085' },
          data: [{ value: Number(erpHealthNum.value.toFixed(1)), name: '健康度' }]
        }
      ]
    })

    const rate = Number(overview.value.picking_completion_rate ?? 0)
    mountChart(pickingRateEl.value, {
      tooltip: { formatter: '{b}: {c}%', ...commonTooltip },
      series: [
        {
          type: 'gauge',
          startAngle: 200,
          endAngle: -20,
          min: 0,
          max: 100,
          progress: { show: true, width: 12, roundCap: true, itemStyle: { color: '#2457A7' } },
          axisLine: { roundCap: true, lineStyle: { width: 12, color: [[1, '#EDF1F7']] } },
          pointer: { show: false },
          axisTick: { show: false },
          splitLine: { show: false },
          axisLabel: { show: false },
          detail: {
            valueAnimation: true,
            fontSize: 26,
            fontWeight: 700,
            color: '#172033',
            offsetCenter: [0, '8%'],
            formatter: '{value}%'
          },
          title: { offsetCenter: [0, '44%'], fontSize: 12, color: '#667085' },
          data: [{ value: rate, name: '配货确认转化率' }]
        }
      ]
    })
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  loadData()
  window.addEventListener('resize', handleResize)
})

onUnmounted(() => {
  window.removeEventListener('resize', handleResize)
  chartInstances.forEach((c) => c.dispose())
})
</script>

<style scoped lang="scss">
.dashboard-wrap { min-width: 0; }

.dash-hero-bar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px;
  margin-bottom: 16px;
}
.hero-title { margin: 0; font-size: 22px; font-weight: 700; color: var(--ds-text-primary); line-height: 1.25; }
.hero-sub { margin: 4px 0 0; font-size: 12.5px; color: var(--ds-text-secondary); }
.hero-actions { display: flex; align-items: center; gap: 12px; }
.update-time { font-size: 12px; color: var(--ds-text-secondary); }

.dash-grid-2 {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px;
  margin-bottom: 16px;
}
.dash-grid-3 {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 16px;
}

.chart-card,
.rank-card,
.erp-card {
  margin-bottom: 0;
}

.chart-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 14px;
}
.chart-head h3 {
  margin: 0;
  font-size: 15px;
  font-weight: 600;
  color: var(--ds-text-primary);
  display: flex;
  align-items: center;
  gap: 7px;
}
.title-ico { font-size: 14px; font-weight: 700; }
.title-ico.blue { color: var(--ds-primary); }
.title-ico.amber { color: var(--ds-warning); }
.title-ico.green { color: var(--ds-success); }

.chart-box { height: 244px; width: 100%; }
.chart-box.sm { height: 224px; }
.empty-hint { padding: 40px 0; text-align: center; font-size: 13px; color: var(--ds-text-muted); }

/* 门店采购排行（含占比） */
.rank-list { display: flex; flex-direction: column; gap: 10px; }
.rank-row {
  display: grid;
  grid-template-columns: 20px minmax(86px, 1fr) 104px minmax(90px, 1.1fr) 48px;
  align-items: center;
  gap: 10px;
  padding: 6px 8px;
  border-radius: 8px;
  cursor: pointer;
  transition: background-color 0.14s ease;
}
.rank-row:hover { background: var(--ds-bg-subtle); }
.rank-no { font-size: 14px; font-weight: 700; color: var(--ds-warning); text-align: center; }
.rank-name { font-size: 13px; font-weight: 500; color: var(--ds-text-primary); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.rank-amt { font-size: 13px; font-weight: 600; color: var(--ds-text-primary); text-align: right; }
.rank-bar-track { height: 7px; border-radius: 999px; background: var(--ds-surface-muted); overflow: hidden; }
.rank-bar-fill { height: 100%; border-radius: 999px; background: var(--ds-primary); }
.rank-share { font-size: 12px; color: var(--ds-text-secondary); text-align: right; }

/* 聚水潭 ERP 同步健康度三栏环形仪表盘 */
.erp-card { cursor: pointer; }
.erp-panel-3col {
  display: grid;
  grid-template-columns: 112px minmax(140px, 1fr) minmax(120px, 0.9fr);
  align-items: center;
  gap: 18px;
  padding: 6px 4px;
}
.donut-box {
  position: relative;
  width: 104px;
  height: 104px;
  margin: 0 auto;
}
.donut-center {
  position: absolute;
  inset: 0;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
}
.donut-val { font-size: 18px; font-weight: 700; color: var(--ds-text-primary); line-height: 1.15; }
.donut-lbl { font-size: 11px; color: var(--ds-text-secondary); margin-top: 2px; }

.erp-col-mid { display: flex; flex-direction: column; gap: 10px; }
.erp-status-line { display: flex; align-items: center; gap: 8px; font-size: 13px; }
.s-dot { width: 7px; height: 7px; border-radius: 50%; flex-shrink: 0; }
.s-dot.ok { background: var(--ds-success); }
.s-dot.warn { background: var(--ds-warning); }
.s-k { color: var(--ds-text-secondary); min-width: 56px; }
.s-v { font-weight: 600; color: var(--ds-text-primary); }
.s-v.ok { color: var(--ds-success); }
.s-v.warn { color: var(--ds-warning); }

.erp-col-right {
  border-left: 1px solid var(--ds-border);
  padding-left: 18px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.erp-stat-pair { display: flex; justify-content: space-between; align-items: center; font-size: 13px; }
.sk { color: var(--ds-text-secondary); }
.sv { font-weight: 700; color: var(--ds-text-primary); }
.sv.err { color: var(--ds-danger); }

@media (max-width: 1200px) {
  .dash-grid-2,
  .dash-grid-3 {
    grid-template-columns: 1fr;
  }
  .erp-panel-3col {
    grid-template-columns: 1fr;
    text-align: center;
  }
  .erp-col-right {
    border-left: none;
    border-top: 1px solid var(--ds-border);
    padding-left: 0;
    padding-top: 12px;
  }
}
</style>
