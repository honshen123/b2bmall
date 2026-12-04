<template>
  <div>
    <DsPageHeader title="门店协议价管理" subtitle="为指定合作门店配置专属 SKU 协议价，优先级高于总部统一批发价" />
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
      <el-table-column prop="store_id" label="门店ID" min-width="130" />
      <el-table-column prop="sku_id" label="SKU ID" min-width="130" />
      <el-table-column prop="agreement_price" label="协议价(元)" min-width="130"  align="right" />
      <el-table-column prop="effective_from" label="生效时间" min-width="130" />
      <el-table-column prop="effective_to" label="失效时间" min-width="130" />
      </DsDataTable>
    
    <el-dialog v-model="dialogVisible" title="新增/编辑 - 门店协议价管理" width="540px">
      <el-form :model="form" label-width="120px">
        <el-form-item label="门店ID" prop="store_id"><el-input v-model="form.store_id" /></el-form-item>
        <el-form-item label="SKU ID" prop="sku_id"><el-input v-model="form.sku_id" /></el-form-item>
        <el-form-item label="协议价(元)" prop="agreement_price"><el-input v-model="form.agreement_price" /></el-form-item>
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
    const res = await adminApi.listStorePrices({ keyword: keyword.value, page: page.value, page_size: pageSize.value })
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
  exportRowsToExcel('store_prices', [{ key: 'store_id', label: '门店ID' }, { key: 'sku_id', label: 'SKU ID' }, { key: 'agreement_price', label: '协议价(元)' }, { key: 'effective_from', label: '生效时间' }, { key: 'effective_to', label: '失效时间' }], target)
}

const dialogVisible = ref(false)
const submitting = ref(false)
const form = reactive<Record<string, string>>({ store_id: '', sku_id: '', agreement_price: '' })
function openCreate() {
  Object.keys(form).forEach((k) => (form[k] = ''))
  dialogVisible.value = true
}
async function submitForm() {
  submitting.value = true
  try {
    await adminApi.upsertStorePrice({ store_id: Number(form.store_id), sku_id: Number(form.sku_id), agreement_price: form.agreement_price })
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
