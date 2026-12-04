<template>
  <div>
    <DsPageHeader title="商品分类管理" subtitle="维护商城多级商品类目、排序权重、启停状态与安全删除" />
    <div class="page-card">
      <DsFilterBar @search="() => { page = 1; loadData() }" @reset="onReset">
        <el-input v-model="keyword" placeholder="搜索分类名称 / ID" clearable style="width: 240px" @keyup.enter="loadData" />
        <template #extra>
          <el-button v-perm="'product:category'" type="primary" @click="openCreate">新增分类</el-button>
          <el-button type="success" plain @click="exportExcel">导出 Excel</el-button>
        </template>
      </DsFilterBar>

      <DsDataTable
        :data="pagedRows"
        :loading="loading"
        :page="page"
        :page-size="pageSize"
        :total="filteredRows.length"
        @update:page="(p) => (page = p)"
        @update:page-size="(s) => { pageSize = s; page = 1 }"
        @selection-change="(s) => (selected = s as Array<Record<string, unknown>>)"
      >
        <el-table-column type="selection" width="48" />
        <el-table-column prop="id" label="分类ID" width="100" />
        <el-table-column prop="name" label="分类名称" min-width="180" />
        <el-table-column prop="parent_id" label="父级ID" width="110" />
        <el-table-column prop="sort" label="排序" width="100" />
        <el-table-column label="状态" width="110">
          <template #default="{ row }">
            <DsStatusTag :label="Number(row.status) === 1 ? '已启用' : '已停用'" :tone="Number(row.status) === 1 ? 'success' : 'neutral'" />
          </template>
        </el-table-column>
        <el-table-column label="操作" width="210" fixed="right">
          <template #default="{ row }">
            <el-button v-perm="'product:category'" link type="primary" @click="openEdit(row)">编辑</el-button>
            <el-button
              v-perm="'product:category'"
              link
              :type="Number(row.status) === 1 ? 'warning' : 'success'"
              @click="toggleStatus(row)"
            >
              {{ Number(row.status) === 1 ? '停用' : '启用' }}
            </el-button>
            <el-button v-perm="'product:category'" link type="danger" @click="deleteSafe(row)">删除</el-button>
          </template>
        </el-table-column>
      </DsDataTable>

      <el-dialog v-model="dialogVisible" :title="editingId ? '编辑商品分类' : '新增商品分类'" width="540px">
        <el-form :model="form" label-width="120px">
          <el-form-item label="分类名称" prop="name"><el-input v-model="form.name" /></el-form-item>
          <el-form-item label="父级ID" prop="parent_id"><el-input v-model="form.parent_id" placeholder="顶级分类填 0" /></el-form-item>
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
import DsStatusTag from '@/components/DsStatusTag.vue'
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { adminApi } from '@/api/admin'
import { exportRowsToExcel } from '@/utils/exportExcel'

const keyword = ref('')
const page = ref(1)
const pageSize = ref(20)
const loading = ref(false)
const rows = ref<Array<Record<string, unknown>>>([])
const selected = ref<Array<Record<string, unknown>>>([])

function flattenTree(nodes: Array<Record<string, unknown>>): Array<Record<string, unknown>> {
  const out: Array<Record<string, unknown>> = []
  for (const n of nodes) {
    out.push(n)
    if (Array.isArray(n.children) && n.children.length > 0) {
      out.push(...flattenTree(n.children as Array<Record<string, unknown>>))
    }
  }
  return out
}

const filteredRows = computed(() => {
  const kw = keyword.value.trim().toLowerCase()
  if (!kw) return rows.value
  return rows.value.filter(
    (r) => String(r.name || '').toLowerCase().includes(kw) || String(r.id || '').includes(kw)
  )
})

const pagedRows = computed(() => {
  const start = (page.value - 1) * pageSize.value
  return filteredRows.value.slice(start, start + pageSize.value)
})

watch([keyword, () => filteredRows.value.length], () => {
  const maxPage = Math.max(1, Math.ceil(filteredRows.value.length / pageSize.value))
  if (page.value > maxPage) {
    page.value = maxPage
  }
})

async function loadData() {
  loading.value = true
  try {
    const res = await adminApi.listCategories()
    rows.value = Array.isArray(res) ? flattenTree(res) : []
  } finally {
    loading.value = false
  }
}

function exportExcel() {
  const target = selected.value.length ? selected.value : filteredRows.value
  exportRowsToExcel(
    'categories',
    [
      { key: 'id', label: '分类ID' },
      { key: 'name', label: '分类名称' },
      { key: 'parent_id', label: '父级ID' },
      { key: 'sort', label: '排序' },
      { key: 'status', label: '状态' }
    ],
    target
  )
}

const dialogVisible = ref(false)
const editingId = ref(0)
const submitting = ref(false)
const form = reactive<Record<string, string>>({ name: '', parent_id: '0', sort: '0' })

function openCreate() {
  editingId.value = 0
  form.name = ''
  form.parent_id = '0'
  form.sort = '0'
  dialogVisible.value = true
}

function openEdit(row: Record<string, unknown>) {
  editingId.value = Number(row.id)
  form.name = String(row.name || '')
  form.parent_id = String(row.parent_id ?? 0)
  form.sort = String(row.sort ?? 0)
  dialogVisible.value = true
}

async function submitForm() {
  submitting.value = true
  try {
    const payload = {
      name: form.name.trim(),
      parent_id: Number(form.parent_id || 0),
      sort: Number(form.sort || 0)
    }
    if (editingId.value > 0) {
      await adminApi.updateCategory(editingId.value, payload)
    } else {
      await adminApi.createCategory(payload)
    }
    ElMessage.success('保存成功')
    dialogVisible.value = false
    loadData()
  } finally {
    submitting.value = false
  }
}

async function toggleStatus(row: Record<string, unknown>) {
  const nextStatus = Number(row.status) === 1 ? 0 : 1
  await adminApi.toggleCategoryStatus(Number(row.id), nextStatus)
  ElMessage.success(nextStatus === 1 ? '分类已启用' : '分类已停用')
  loadData()
}

async function deleteSafe(row: Record<string, unknown>) {
  await ElMessageBox.confirm(`确认删除分类「${row.name}」？若存在子分类或已关联商品将被后端安全拦截。`, '安全删除确认', { type: 'warning' })
  await adminApi.deleteCategory(Number(row.id))
  ElMessage.success('分类已安全删除')
  loadData()
}

function onReset() {
  keyword.value = ''
  page.value = 1
  loadData()
}
onMounted(loadData)
</script>
