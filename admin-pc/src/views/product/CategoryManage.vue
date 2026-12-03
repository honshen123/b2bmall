<template>
  <div>
    <DsPageHeader title="商品分类管理" subtitle="维护商城多级商品类目、排序权重与启停状态" />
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
      <el-table-column prop="id" label="分类ID" min-width="130" />
      <el-table-column prop="name" label="分类名称" min-width="130" />
      <el-table-column prop="parent_id" label="父级ID" min-width="130" />
      <el-table-column prop="sort" label="排序" min-width="130" />
      </DsDataTable>
    
    <el-dialog v-model="dialogVisible" title="新增/编辑 - 商品分类" width="540px">
      <el-form :model="form" label-width="120px">
        <el-form-item label="分类名称" prop="name"><el-input v-model="form.name" /></el-form-item>
        <el-form-item label="父级ID" prop="parent_id"><el-input v-model="form.parent_id" /></el-form-item>
        <el-form-item label="排序值" prop="sort"><el-input v-model="form.sort" /></el-form-item>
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
    const res = await adminApi.listCategories()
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
  exportRowsToExcel('categories', [{ key: 'id', label: '分类ID' }, { key: 'name', label: '分类名称' }, { key: 'parent_id', label: '父级ID' }, { key: 'sort', label: '排序' }], target)
}

const dialogVisible = ref(false)
const submitting = ref(false)
const form = reactive<Record<string, string>>({ name: '', parent_id: '', sort: '' })
function openCreate() {
  Object.keys(form).forEach((k) => (form[k] = ''))
  dialogVisible.value = true
}
async function submitForm() {
  submitting.value = true
  try {
    await adminApi.createCategory({ ...form })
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
