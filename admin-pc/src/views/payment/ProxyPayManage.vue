<template>
  <div>
    <DsPageHeader title="找人代付管理" subtitle="监控门店发起的微信代付单、受托人支付状态与防篡改金额校验" />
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
      <el-table-column prop="out_trade_no" label="商户支付单号" min-width="130" />
      <el-table-column prop="order_id" label="订单ID" min-width="130" />
      <el-table-column prop="payer_openid" label="代付人OpenID" min-width="130" />
      <el-table-column prop="amount" label="代付金额" min-width="130"  align="right" />
      <el-table-column prop="pay_status" label="支付状态" min-width="130" />
      <el-table-column prop="paid_at" label="支付时间" min-width="130" />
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
    const res = await adminApi.listPayments({ pay_mode: 'PROXY_MINIAPP', page: page.value, page_size: pageSize.value })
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
  exportRowsToExcel('proxy_payments', [{ key: 'out_trade_no', label: '商户支付单号' }, { key: 'order_id', label: '订单ID' }, { key: 'payer_openid', label: '代付人OpenID' }, { key: 'amount', label: '代付金额' }, { key: 'pay_status', label: '支付状态' }, { key: 'paid_at', label: '支付时间' }], target)
}


function onReset() { keyword.value = ''; page.value = 1; loadData() }
onMounted(loadData)
</script>
