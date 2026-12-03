<template>
  <div>
    <DsPageHeader title="商品销售统计" subtitle="按商品与 SKU 维度统计销量、销售额与动销排行" />
    <div class="page-card">
    <DsFilterBar @search="() => { page = 1; loadData() }" @reset="onReset">
        <el-input v-model="keyword" placeholder="搜索关键词 / 单号 / 名称" clearable style="width: 240px" @keyup.enter="loadData" />
        <template #extra>
          <el-button type="success" plain @click="exportExcel">导出 Excel</el-button>
        </template>
      </DsFilterBar>
    <div ref="chartEl" style="height: 280px; margin-bottom: 16px"></div>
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
      <el-table-column type="selection" width="48" />
      <el-table-column prop="spu_code" label="SPU编码" min-width="130" />
      <el-table-column prop="name" label="商品名称" min-width="130" />
      <el-table-column prop="wholesale_price" label="批发价" min-width="130"  align="right" />
      <el-table-column prop="status" label="状态" min-width="130" />
      </DsDataTable>
    
  </div>
  </div>
</template>

<script setup lang="ts">
import DsPageHeader from '@/components/DsPageHeader.vue'
import DsFilterBar from '@/components/DsFilterBar.vue'
import DsDataTable from '@/components/DsDataTable.vue'
import { onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import * as echarts from 'echarts'
import { adminApi } from '@/api/admin'
import { exportRowsToExcel } from '@/utils/exportExcel'

const keyword = ref('')
const page = ref(1)
const pageSize = ref(20)
const total = ref(0)
const loading = ref(false)
const rows = ref<Array<Record<string, unknown>>>([])
const selected = ref<Array<Record<string, unknown>>>([])
const chartEl = ref<HTMLElement>()

async function loadData() {
  loading.value = true
  try {
    const res = await adminApi.listProducts({ keyword: keyword.value, page: page.value, page_size: pageSize.value })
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
  if (chartEl.value && rows.value.length) {
    const c = echarts.init(chartEl.value)
    c.setOption({
      tooltip: { trigger: 'axis' },
      xAxis: { type: 'category', data: rows.value.slice(0, 10).map((r) => String(r[Object.keys(r)[1]] || r.id || '')) },
      yAxis: { type: 'value' },
      series: [{ type: 'bar', data: rows.value.slice(0, 10).map((r) => Number(r.total_amount || r.payable_amount || r.amount || r.qty || 0)), itemStyle: { color: '#2457A7' } }]
    })
  }
  } finally {
    loading.value = false
  }
}

function exportExcel() {
  const target = selected.value.length ? selected.value : rows.value
  exportRowsToExcel('product_sales_stats', [{ key: 'spu_code', label: 'SPU编码' }, { key: 'name', label: '商品名称' }, { key: 'wholesale_price', label: '批发价' }, { key: 'status', label: '状态' }], target)
}


function onReset() { keyword.value = ''; page.value = 1; loadData() }
onMounted(loadData)
</script>
