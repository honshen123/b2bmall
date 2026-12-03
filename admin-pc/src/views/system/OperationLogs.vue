<template>
  <div>
    <DsPageHeader title="操作日志审计" subtitle="记录所有后台关键业务变更、价格调整、审核与配置修改留痕" />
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
      <el-table-column prop="admin_id" label="操作人ID" min-width="130" />
      <el-table-column prop="module" label="模块" min-width="130" />
      <el-table-column prop="method" label="HTTP" min-width="130" />
      <el-table-column prop="path" label="接口路径" min-width="130" />
      <el-table-column prop="ip" label="来源IP" min-width="130" />
      <el-table-column prop="created_at" label="操作时间" min-width="130" />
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
    const res = await adminApi.listOperationLogs({ keyword: keyword.value, page: page.value, page_size: pageSize.value })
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
  exportRowsToExcel('operation_logs', [{ key: 'admin_id', label: '操作人ID' }, { key: 'module', label: '模块' }, { key: 'method', label: 'HTTP' }, { key: 'path', label: '接口路径' }, { key: 'ip', label: '来源IP' }, { key: 'created_at', label: '操作时间' }], target)
}


function onReset() { keyword.value = ''; page.value = 1; loadData() }
onMounted(loadData)
</script>
