<template>
  <div>
    <DsPageHeader title="物流与多包裹管理" subtitle="查询分仓多包裹运单、签收状态与扫码签收归属记录" />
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
      <el-table-column prop="erp_lc_id" label="聚水潭物流编码" min-width="130" />
      <el-table-column prop="erp_logistics_company" label="ERP物流名称" min-width="130" />
      <el-table-column prop="logistics_code" label="标准编码" min-width="130" />
      <el-table-column prop="logistics_company" label="标准物流名称" min-width="130" />
      <el-table-column prop="status" label="启用" min-width="130" />
      </DsDataTable>
    
    <el-dialog v-model="dialogVisible" title="新增/编辑 - 物流公司映射与出库管理" width="540px">
      <el-form :model="form" label-width="120px">
        <el-form-item label="聚水潭物流编码" prop="erp_lc_id"><el-input v-model="form.erp_lc_id" /></el-form-item>
        <el-form-item label="标准编码(如SF)" prop="logistics_code"><el-input v-model="form.logistics_code" /></el-form-item>
        <el-form-item label="物流公司名称" prop="logistics_company"><el-input v-model="form.logistics_company" /></el-form-item>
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
    const res = await adminApi.erpLogisticsMappings()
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
  exportRowsToExcel('logistics_mappings', [{ key: 'erp_lc_id', label: '聚水潭物流编码' }, { key: 'erp_logistics_company', label: 'ERP物流名称' }, { key: 'logistics_code', label: '标准编码' }, { key: 'logistics_company', label: '标准物流名称' }, { key: 'status', label: '启用' }], target)
}

const dialogVisible = ref(false)
const submitting = ref(false)
const form = reactive<Record<string, string>>({ erp_lc_id: '', logistics_code: '', logistics_company: '' })
function openCreate() {
  Object.keys(form).forEach((k) => (form[k] = ''))
  dialogVisible.value = true
}
async function submitForm() {
  submitting.value = true
  try {
    await adminApi.erpSaveLogisticsMapping({ ...form })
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
