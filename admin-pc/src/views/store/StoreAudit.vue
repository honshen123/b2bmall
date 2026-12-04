<template>
  <div>
    <DsPageHeader title="门店入驻审核" subtitle="审核新提交入驻申请的门店资质，通过后自动开通批发价与总部协同配货权限">
      <template #actions>
        <el-button type="success" plain @click="exportExcel">导出 Excel</el-button>
        <el-button v-perm="'store:audit'" type="primary" :disabled="selected.length === 0" @click="batchApprove">
          批量审核通过 ({{ selected.length }})
        </el-button>
      </template>
    </DsPageHeader>

    <div class="page-card">
      <DsFilterBar @search="onSearch" @reset="onReset">
        <el-input v-model="keyword" placeholder="门店编码 / 名称 / 联系人 / 电话" clearable style="width: 240px" @keyup.enter="onSearch" />
      </DsFilterBar>

      <DsDataTable
        :data="rows"
        :loading="loading"
        :page="page"
        :page-size="pageSize"
        :total="total"
        empty-text="暂无待审核门店申请"
        @update:page="(p) => { page = p; loadData() }"
        @update:page-size="(s) => { pageSize = s; page = 1; loadData() }"
        @selection-change="(s) => (selected = s as Array<Record<string, unknown>>)"
      >
        <el-table-column type="selection" width="46" />
        <el-table-column prop="store_code" label="门店编码" width="125" />
        <el-table-column prop="store_name" label="申请门店名称" min-width="170">
          <template #default="{ row }">
            <el-button link type="primary" @click="openDetail(row)">{{ row.store_name }}</el-button>
          </template>
        </el-table-column>
        <el-table-column prop="contact_name" label="联系人" width="110" />
        <el-table-column prop="contact_mobile" label="联系电话" width="130">
          <template #default="{ row }"><span class="b2b-num">{{ row.contact_mobile || '-' }}</span></template>
        </el-table-column>
        <el-table-column prop="address" label="经营地址" min-width="200" show-overflow-tooltip />
        <el-table-column label="审核状态" width="110">
          <template #default="{ row }">
            <DsStatusTag
              :label="row.audit_status === 'APPROVED' ? '已通过' : row.audit_status === 'REJECTED' ? '已驳回' : '待审核'"
              :tone="row.audit_status === 'APPROVED' ? 'success' : row.audit_status === 'REJECTED' ? 'error' : 'warning'"
            />
          </template>
        </el-table-column>
        <el-table-column label="申请时间" width="168">
          <template #default="{ row }"><span class="b2b-num">{{ formatDateTime(String(row.created_at || '')) }}</span></template>
        </el-table-column>
        <el-table-column label="操作" width="180" fixed="right">
          <template #default="{ row }">
            <el-button link type="primary" @click="openDetail(row)">详情</el-button>
            <el-button v-perm="'store:audit'" link type="success" @click="openAuditDialog(row, true)">通过</el-button>
            <el-button v-perm="'store:audit'" link type="danger" @click="openAuditDialog(row, false)">驳回</el-button>
          </template>
        </el-table-column>
      </DsDataTable>
    </div>

    <DsDetailDrawer v-model="drawerVisible" :title="`入驻申请详情 · ${detail.store_name || ''}`" size="600px">
      <el-descriptions :column="2" border size="small">
        <el-descriptions-item label="门店编码">{{ detail.store_code || '-' }}</el-descriptions-item>
        <el-descriptions-item label="申请门店名称">{{ detail.store_name || '-' }}</el-descriptions-item>
        <el-descriptions-item label="联系人">{{ detail.contact_name || '-' }}</el-descriptions-item>
        <el-descriptions-item label="联系电话">{{ detail.contact_mobile || '-' }}</el-descriptions-item>
        <el-descriptions-item label="所属区域">{{ detail.city || detail.region || '-' }}</el-descriptions-item>
        <el-descriptions-item label="申请时间">{{ formatDateTime(String(detail.created_at || '')) }}</el-descriptions-item>
        <el-descriptions-item label="经营地址" :span="2">{{ detail.address || '-' }}</el-descriptions-item>
      </el-descriptions>
      <template #footer>
        <el-button type="danger" plain @click="openAuditDialog(detail, false)">驳回申请</el-button>
        <el-button type="primary" @click="openAuditDialog(detail, true)">审核通过</el-button>
      </template>
    </DsDetailDrawer>

    <el-dialog v-model="auditVisible" :title="auditApproved ? '确认审核通过' : '驳回入驻申请'" width="460px">
      <el-form label-width="90px">
        <el-form-item label="申请门店"><span>{{ auditTarget?.store_name || '-' }}</span></el-form-item>
        <el-form-item label="审核备注">
          <el-input v-model="auditRemark" type="textarea" :rows="3" :placeholder="auditApproved ? '可选填写审核通过说明' : '请输入驳回原因'" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="auditVisible = false">取消</el-button>
        <el-button :type="auditApproved ? 'primary' : 'danger'" :loading="auditing" @click="submitAudit">
          {{ auditApproved ? '确认通过' : '确认驳回' }}
        </el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { adminApi } from '@/api/admin'
import { exportRowsToExcel } from '@/utils/exportExcel'
import { formatDateTime } from '@/utils/format'
import DsPageHeader from '@/components/DsPageHeader.vue'
import DsFilterBar from '@/components/DsFilterBar.vue'
import DsDataTable from '@/components/DsDataTable.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'
import DsDetailDrawer from '@/components/DsDetailDrawer.vue'

const keyword = ref('')
const page = ref(1)
const pageSize = ref(20)
const total = ref(0)
const loading = ref(false)
const rows = ref<Array<Record<string, unknown>>>([])
const selected = ref<Array<Record<string, unknown>>>([])

const drawerVisible = ref(false)
const detail = ref<Record<string, unknown>>({})

const auditVisible = ref(false)
const auditApproved = ref(true)
const auditRemark = ref('')
const auditTarget = ref<Record<string, unknown> | null>(null)
const auditing = ref(false)

async function loadData() {
  loading.value = true
  try {
    const res = await adminApi.listStores({ audit_status: 'PENDING', keyword: keyword.value, page: page.value, page_size: pageSize.value })
    if (Array.isArray(res)) {
      rows.value = res
      total.value = res.length
    } else if (res && Array.isArray((res as unknown as { list: unknown[] }).list)) {
      rows.value = (res as unknown as { list: Array<Record<string, unknown>> }).list
      total.value = Number((res as unknown as { total?: number }).total || rows.value.length)
    } else {
      rows.value = []
      total.value = 0
    }
  } finally {
    loading.value = false
  }
}

function onSearch() { page.value = 1; loadData() }
function onReset() { keyword.value = ''; page.value = 1; loadData() }
function openDetail(row: Record<string, unknown>) { detail.value = row; drawerVisible.value = true }

function openAuditDialog(row: Record<string, unknown>, approved: boolean) {
  auditTarget.value = row
  auditApproved.value = approved
  auditRemark.value = approved ? '总部审核通过' : ''
  auditVisible.value = true
}

async function submitAudit() {
  if (!auditTarget.value) return
  if (!auditApproved.value && !auditRemark.value.trim()) {
    return ElMessage.warning('请填写驳回原因')
  }
  auditing.value = true
  try {
    await adminApi.auditStore(Number(auditTarget.value.id), {
      approved: auditApproved.value,
      remark: auditRemark.value.trim() || (auditApproved.value ? '总部审核通过' : '审核驳回')
    })
    ElMessage.success(auditApproved.value ? '门店已审核通过' : '已驳回门店申请')
    auditVisible.value = false
    drawerVisible.value = false
    loadData()
  } finally {
    auditing.value = false
  }
}

function exportExcel() {
  const target = selected.value.length ? selected.value : rows.value
  exportRowsToExcel('store_audits', [
    { key: 'store_code', label: '门店编码' },
    { key: 'store_name', label: '申请门店名称' },
    { key: 'contact_name', label: '联系人' },
    { key: 'contact_mobile', label: '联系电话' },
    { key: 'address', label: '经营地址' },
    { key: 'created_at', label: '申请时间' }
  ], target)
}

async function batchApprove() {
  await ElMessageBox.confirm(`确认批量审核通过选中的 ${selected.value.length} 家门店？`, '审核确认')
  for (const r of selected.value) {
    await adminApi.auditStore(Number(r.id), { approved: true, remark: '总部批量审核通过' })
  }
  ElMessage.success('批量审核完成')
  loadData()
}

onMounted(loadData)
</script>
