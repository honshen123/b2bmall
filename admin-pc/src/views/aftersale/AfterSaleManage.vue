<template>
  <div>
    <DsPageHeader title="售后管理" subtitle="审核门店退货退款申请、确认仓库退货收货并触发退款流程" />
    <div class="page-card">
    <DsFilterBar @search="() => { page = 1; loadData() }" @reset="onReset">
        <el-input v-model="keyword" placeholder="搜索关键词 / 单号 / 名称" clearable style="width: 240px" @keyup.enter="loadData" />
        <template #extra>
          <el-button type="success" plain @click="exportExcel">导出 Excel</el-button>
          <el-button type="primary" :disabled="selected.length === 0" @click="batchAudit">批量审核通过</el-button>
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
      <el-table-column prop="after_sale_no" label="售后单号" min-width="130" />
      <el-table-column prop="order_no" label="原订单号" min-width="130" />
      <el-table-column prop="after_sale_type" label="类型" min-width="130" />
      <el-table-column prop="apply_refund_amount" label="申请金额" min-width="130"  align="right" />
      <el-table-column prop="after_sale_status" label="状态" min-width="130" />
      <el-table-column prop="created_at" label="申请时间" min-width="130" />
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
    const res = await adminApi.listAfterSales({ keyword: keyword.value, page: page.value, page_size: pageSize.value })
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
  exportRowsToExcel('after_sales', [{ key: 'after_sale_no', label: '售后单号' }, { key: 'order_no', label: '原订单号' }, { key: 'after_sale_type', label: '类型' }, { key: 'apply_refund_amount', label: '申请金额' }, { key: 'after_sale_status', label: '状态' }, { key: 'created_at', label: '申请时间' }], target)
}


async function batchAudit() {
  await ElMessageBox.confirm(`确认审核通过选中的 ${selected.value.length} 笔售后单并自动同步 ERP？`, '售后审核')
  for (const r of selected.value) {
    await adminApi.auditAfterSale(Number(r.id), { approved: true, approved_refund_amount: r.apply_refund_amount, remark: '总部审核通过' })
  }
  ElMessage.success('批量售后审核完成')
  loadData()
}
function onReset() { keyword.value = ''; page.value = 1; loadData() }
onMounted(loadData)
</script>
