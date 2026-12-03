<template>
  <div>
    <DsPageHeader title="SKU 规格管理" subtitle="维护商品规格编码、条码、箱规与聚水潭 SKU 映射基础数据" />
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
      <el-table-column prop="sku_id" label="本地SKU ID" min-width="130" />
      <el-table-column prop="erp_sku_id" label="聚水潭SKU编码" min-width="130" />
      <el-table-column prop="erp_item_id" label="聚水潭款式编码" min-width="130" />
      <el-table-column prop="sync_status" label="映射状态" min-width="130" />
      <el-table-column prop="updated_at" label="更新时间" min-width="130" />
      </DsDataTable>
    
    <el-dialog v-model="dialogVisible" title="新增/编辑 - SKU与ERP映射管理" width="540px">
      <el-form :model="form" label-width="120px">
        <el-form-item label="本地SKU ID" prop="sku_id"><el-input v-model="form.sku_id" /></el-form-item>
        <el-form-item label="聚水潭SKU编码" prop="erp_sku_id"><el-input v-model="form.erp_sku_id" /></el-form-item>
        <el-form-item label="聚水潭款式编码" prop="erp_item_id"><el-input v-model="form.erp_item_id" /></el-form-item>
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
    const res = await adminApi.erpSkuMappings({ keyword: keyword.value, page: page.value, page_size: pageSize.value })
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
  exportRowsToExcel('sku_mappings', [{ key: 'sku_id', label: '本地SKU ID' }, { key: 'erp_sku_id', label: '聚水潭SKU编码' }, { key: 'erp_item_id', label: '聚水潭款式编码' }, { key: 'sync_status', label: '映射状态' }, { key: 'updated_at', label: '更新时间' }], target)
}

const dialogVisible = ref(false)
const submitting = ref(false)
const form = reactive<Record<string, string>>({ sku_id: '', erp_sku_id: '', erp_item_id: '' })
function openCreate() {
  Object.keys(form).forEach((k) => (form[k] = ''))
  dialogVisible.value = true
}
async function submitForm() {
  submitting.value = true
  try {
    await adminApi.erpSaveSkuMapping({ sku_id: Number(form.sku_id), erp_sku_id: form.erp_sku_id, erp_item_id: form.erp_item_id })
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
