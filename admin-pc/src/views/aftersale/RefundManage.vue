<template>
  <div>
    <DsPageHeader title="退款管理" subtitle="追踪微信原路退款流水、退款状态与财务对账明细" />
    <div class="page-card">
    <DsFilterBar @search="() => { page = 1; loadData() }" @reset="onReset">
        <el-input v-model="keyword" placeholder="搜索关键词 / 单号 / 名称" clearable style="width: 240px" @keyup.enter="loadData" />
        <template #extra>
          <el-button type="success" plain @click="exportExcel">导出 Excel</el-button>
        </template>
      </DsFilterBar>
    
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
      <el-table-column prop="out_refund_no" label="商户退款单号" min-width="130"  align="right" />
      <el-table-column prop="wx_refund_id" label="微信退款单号" min-width="130"  align="right" />
      <el-table-column prop="refund_amount" label="退款金额" min-width="130"  align="right" />
      <el-table-column prop="refund_status" label="退款状态" min-width="130"  align="right" />
      <el-table-column prop="refunded_at" label="退款成功时间" min-width="130"  align="right" />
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
    const res = await adminApi.listRefunds({ page: page.value, page_size: pageSize.value })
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
  } finally {
    loading.value = false
  }
}

function exportExcel() {
  const target = selected.value.length ? selected.value : rows.value
  exportRowsToExcel('wechat_refunds', [{ key: 'out_refund_no', label: '商户退款单号' }, { key: 'wx_refund_id', label: '微信退款单号' }, { key: 'refund_amount', label: '退款金额' }, { key: 'refund_status', label: '退款状态' }, { key: 'refunded_at', label: '退款成功时间' }], target)
}


function onReset() { keyword.value = ''; page.value = 1; loadData() }
onMounted(loadData)
</script>
