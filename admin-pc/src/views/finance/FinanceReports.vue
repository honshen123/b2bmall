<template>
  <div>
    <DsPageHeader title="财务统计与对账报表" subtitle="聚合各统计周期的成交单数、成交总额、退款总额与净收金额">
      <template #actions>
        <el-button type="success" plain @click="exportExcel">导出 Excel</el-button>
        <el-button type="primary" plain @click="loadData">刷新报表</el-button>
      </template>
    </DsPageHeader>

    <div class="kpi-grid-4">
      <DsKpiCard label="累计成交单数" :value="formatQty(sumOrders)" sub="当前查询周期内已付订单" />
      <DsKpiCard label="成交总额 (GMV)" :value="formatCurrency(sumTotal)" tone="primary" sub="含微信支付与代付订单" />
      <DsKpiCard label="退款总额" :value="formatCurrency(sumRefund)" :tone="sumRefund > 0 ? 'warning' : 'default'" sub="售后原路退款合计" />
      <DsKpiCard label="净收金额" :value="formatCurrency(sumNet)" tone="success" sub="成交总额减去退款总额" />
    </div>

    <div class="page-card">
      <DsFilterBar @search="loadData" @reset="() => { keyword = ''; loadData() }">
        <el-input v-model="keyword" placeholder="按统计周期 / 门店关键词筛选" clearable style="width: 240px" @keyup.enter="loadData" />
      </DsFilterBar>

      <div ref="chartEl" style="height: 290px; width: 100%; margin-bottom: 18px" />

      <DsDataTable
        :data="rows"
        :loading="loading"
        :page="page"
        :page-size="pageSize"
        :total="total"
        @update:page="(p) => { page = p; loadData() }"
        @update:page-size="(s) => { pageSize = s; page = 1; loadData() }"
        @selection-change="(s) => (selected = s as Array<Record<string, unknown>>)"
      >
        <el-table-column type="selection" width="46" />
        <el-table-column prop="report_date" label="统计周期" min-width="140" />
        <el-table-column prop="paid_orders" label="成交单数" width="120" align="right" />
        <el-table-column label="成交总额" min-width="140" align="right">
          <template #default="{ row }"><span class="b2b-num">{{ formatCurrency(row.total_amount) }}</span></template>
        </el-table-column>
        <el-table-column label="退款总额" min-width="140" align="right">
          <template #default="{ row }"><span class="b2b-num">{{ formatCurrency(row.refund_amount) }}</span></template>
        </el-table-column>
        <el-table-column label="净收金额" min-width="140" align="right">
          <template #default="{ row }">
            <strong class="b2b-num" style="color: var(--ds-primary)">{{ formatCurrency(row.net_amount) }}</strong>
          </template>
        </el-table-column>
      </DsDataTable>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import * as echarts from 'echarts'
import { adminApi } from '@/api/admin'
import { exportRowsToExcel } from '@/utils/exportExcel'
import { formatCurrency, formatQty } from '@/utils/format'
import DsPageHeader from '@/components/DsPageHeader.vue'
import DsKpiCard from '@/components/DsKpiCard.vue'
import DsFilterBar from '@/components/DsFilterBar.vue'
import DsDataTable from '@/components/DsDataTable.vue'

const keyword = ref('')
const page = ref(1)
const pageSize = ref(20)
const total = ref(0)
const loading = ref(false)
const rows = ref<Array<Record<string, unknown>>>([])
const selected = ref<Array<Record<string, unknown>>>([])
const chartEl = ref<HTMLElement>()
let chartInstance: echarts.ECharts | null = null

const sumOrders = computed(() => rows.value.reduce((s, r) => s + Number(r.paid_orders || 0), 0))
const sumTotal = computed(() => rows.value.reduce((s, r) => s + Number(r.total_amount || 0), 0))
const sumRefund = computed(() => rows.value.reduce((s, r) => s + Number(r.refund_amount || 0), 0))
const sumNet = computed(() => rows.value.reduce((s, r) => s + Number(r.net_amount || 0), 0))

async function loadData() {
  loading.value = true
  try {
    const res = await adminApi.financeReports({ keyword: keyword.value || undefined })
    if (Array.isArray(res)) {
      rows.value = res
      total.value = res.length
    } else if (res && Array.isArray((res as any).list)) {
      rows.value = (res as any).list
      total.value = Number((res as any).total || rows.value.length)
    } else {
      rows.value = []
      total.value = 0
    }
    if (chartEl.value) {
      chartInstance = echarts.getInstanceByDom(chartEl.value) || echarts.init(chartEl.value)
      const slice = rows.value.slice(0, 12)
      chartInstance.setOption({
        tooltip: { trigger: 'axis' },
        legend: { data: ['成交总额', '净收金额', '退款总额'] },
        grid: { left: 56, right: 24, top: 36, bottom: 28 },
        xAxis: { type: 'category', data: slice.map((r) => String(r.report_date || r.id || '')) },
        yAxis: { type: 'value', name: '元' },
        series: [
          { name: '成交总额', type: 'bar', barMaxWidth: 24, data: slice.map((r) => Number(r.total_amount || 0)), itemStyle: { color: '#2457A7', borderRadius: [4, 4, 0, 0] } },
          { name: '净收金额', type: 'line', smooth: true, data: slice.map((r) => Number(r.net_amount || 0)), itemStyle: { color: '#16A36A' } },
          { name: '退款总额', type: 'line', smooth: true, data: slice.map((r) => Number(r.refund_amount || 0)), itemStyle: { color: '#DC4C4C' } }
        ]
      })
    }
  } finally {
    loading.value = false
  }
}

function exportExcel() {
  const target = selected.value.length ? selected.value : rows.value
  exportRowsToExcel(
    'finance_reports',
    [
      { key: 'report_date', label: '统计周期' },
      { key: 'paid_orders', label: '成交单数' },
      { key: 'total_amount', label: '成交总额' },
      { key: 'refund_amount', label: '退款总额' },
      { key: 'net_amount', label: '净收金额' }
    ],
    target
  )
}

onMounted(loadData)
onUnmounted(() => chartInstance?.dispose())
</script>
