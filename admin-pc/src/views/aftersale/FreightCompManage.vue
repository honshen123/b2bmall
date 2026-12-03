<template>
  <div>
    <DsPageHeader title="运费补偿管理" subtitle="管理门店运费补偿登记与财务线下打款打标记录" />
    <div class="page-card">
    <DsFilterBar @search="() => { page = 1; loadData() }" @reset="onReset">
        <el-input v-model="keyword" placeholder="搜索关键词 / 单号 / 名称" clearable style="width: 240px" @keyup.enter="loadData" />
        <template #extra>
          <el-button type="primary" @click="openCreate">新增</el-button>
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
      <el-table-column prop="comp_no" label="补偿单号" min-width="130"  align="right" />
      <el-table-column prop="order_no" label="关联订单" min-width="130" />
      <el-table-column prop="amount" label="补偿金额" min-width="130"  align="right" />
      <el-table-column prop="payout_status" label="打款状态" min-width="130" />
      <el-table-column prop="payout_channel" label="打款渠道" min-width="130" />
      <el-table-column prop="payout_tx_no" label="银行/流水号" min-width="130" />
      </DsDataTable>
    
    <el-dialog v-model="dialogVisible" title="新增/编辑 - 线下运费补偿管理" width="540px">
      <el-form :model="form" label-width="120px">
        <el-form-item label="补偿单ID" prop="id"><el-input v-model="form.id" /></el-form-item>
        <el-form-item label="线下打款渠道(银行转账/支付宝等)" prop="payout_channel"><el-input v-model="form.payout_channel" /></el-form-item>
        <el-form-item label="打款流水号" prop="payout_tx_no"><el-input v-model="form.payout_tx_no" /></el-form-item>
        <el-form-item label="打款凭证URL" prop="voucher_url"><el-input v-model="form.voucher_url" /></el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="submitting" @click="submitForm">确认提交</el-button>
      </template>
    </el-dialog>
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
    const res = await adminApi.listFreightComps({ page: page.value, page_size: pageSize.value })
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
  exportRowsToExcel('freight_compensations', [{ key: 'comp_no', label: '补偿单号' }, { key: 'order_no', label: '关联订单' }, { key: 'amount', label: '补偿金额' }, { key: 'payout_status', label: '打款状态' }, { key: 'payout_channel', label: '打款渠道' }, { key: 'payout_tx_no', label: '银行/流水号' }], target)
}

const dialogVisible = ref(false)
const submitting = ref(false)
const form = reactive<Record<string, string>>({ id: '', payout_channel: '', payout_tx_no: '', voucher_url: '' })
function openCreate() {
  Object.keys(form).forEach((k) => (form[k] = ''))
  dialogVisible.value = true
}
async function submitForm() {
  submitting.value = true
  try {
    await adminApi.payoutFreightComp(Number(form.id), { payout_channel: form.payout_channel, payout_tx_no: form.payout_tx_no, voucher_url: form.voucher_url })
    ElMessage.success('保存成功')
    dialogVisible.value = false
    loadData()
  } finally {
    submitting.value = false
  }
}

function onReset() { keyword.value = ''; page.value = 1; loadData() }
onMounted(loadData)
</script>
