<template>
  <div>
    <DsPageHeader title="门店管理" subtitle="合作门店档案、新增建档、入驻审核、批量启停、协议价与操作审计">
      <template #actions>
        <el-button v-perm="'store:create'" type="primary" @click="openCreate">新增门店</el-button>
        <el-button v-perm="'product:agreement_price'" type="primary" plain @click="router.push('/prices')">门店协议价管理</el-button>
        <el-button v-perm="'store:export'" type="success" plain @click="exportExcel">导出 Excel</el-button>
      </template>
    </DsPageHeader>

    <div class="page-card">
      <DsFilterBar @search="onSearch" @reset="onReset">
        <el-input v-model="filters.keyword" placeholder="门店编码 / 名称 / 店长 / 电话" clearable style="width: 240px" @keyup.enter="onSearch" />
        <el-select v-model="filters.audit_status" placeholder="审核状态" clearable style="width: 136px">
          <el-option label="已通过" value="APPROVED" />
          <el-option label="待审核" value="PENDING" />
          <el-option label="已驳回" value="REJECTED" />
        </el-select>
        <el-select v-model="filters.status" placeholder="启用状态" clearable style="width: 130px">
          <el-option label="启用" :value="1" />
          <el-option label="停用" :value="0" />
        </el-select>
      </DsFilterBar>

      <!-- 批量操作栏 -->
      <div v-if="selected.length > 0" class="batch-bar">
        <span class="batch-count">已勾选 <strong>{{ selected.length }}</strong> 家门店</span>
        <div class="batch-actions">
          <el-button v-perm="'store:toggle'" size="small" type="success" plain @click="batchToggle(1)">批量启用</el-button>
          <el-button v-perm="'store:toggle'" size="small" type="warning" plain @click="batchToggle(0)">批量停用</el-button>
          <el-button v-perm="'store:export'" size="small" plain @click="exportExcel">导出所选</el-button>
        </div>
      </div>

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
        <el-table-column type="selection" width="46" />
        <el-table-column prop="store_code" label="门店编码" width="120" />
        <el-table-column prop="store_name" label="门店名称" min-width="160">
          <template #default="{ row }">
            <el-button link type="primary" @click="openDetail(row)">{{ row.store_name }}</el-button>
          </template>
        </el-table-column>
        <el-table-column prop="contact_name" label="联系人" width="105" />
        <el-table-column prop="contact_mobile" label="联系电话" width="130" />
        <el-table-column label="门店等级" width="100">
          <template #default="{ row }">{{ row.level_name || (row.level_id ? `L${row.level_id}` : '标准门店') }}</template>
        </el-table-column>
        <el-table-column label="所属区域 / 仓库" min-width="140">
          <template #default="{ row }">{{ row.city || row.region || '-' }} / {{ row.warehouse_name || '主仓' }}</template>
        </el-table-column>
        <el-table-column label="门店状态" width="100">
          <template #default="{ row }">
            <DsStatusTag
              :label="Number(row.status) === 1 ? '已启用' : '已停用'"
              :tone="Number(row.status) === 1 ? 'success' : 'neutral'"
            />
          </template>
        </el-table-column>
        <el-table-column label="审核状态" width="105">
          <template #default="{ row }">
            <DsStatusTag
              :label="row.audit_status === 'APPROVED' ? '已通过' : row.audit_status === 'PENDING' ? '待审核' : '已驳回'"
              :tone="row.audit_status === 'APPROVED' ? 'success' : row.audit_status === 'PENDING' ? 'warning' : 'error'"
            />
          </template>
        </el-table-column>
        <el-table-column label="创建时间" width="160">
          <template #default="{ row }">{{ formatDateTime(String(row.created_at || '')) }}</template>
        </el-table-column>
        <el-table-column label="操作" width="265" fixed="right">
          <template #default="{ row }">
            <el-button link type="primary" @click="openDetail(row)">详情</el-button>
            <el-button v-perm="'store:update'" link type="primary" @click="openEdit(row)">编辑</el-button>
            <el-button
              v-if="row.audit_status === 'PENDING'"
              v-perm="'store:audit'"
              link
              type="warning"
              @click="openAudit(row)"
            >
              审核
            </el-button>
            <el-button
              v-perm="'store:toggle'"
              link
              :type="Number(row.status) === 1 ? 'danger' : 'success'"
              @click="toggleStatus(row)"
            >
              {{ Number(row.status) === 1 ? '停用' : '启用' }}
            </el-button>
            <el-button
              v-if="Number(row.status) === 0"
              v-perm="'store:delete'"
              link
              type="danger"
              @click="archiveStore(row)"
            >
              归档
            </el-button>
            <el-button v-perm="'product:agreement_price'" link type="primary" @click="router.push('/prices')">协议价</el-button>
          </template>
        </el-table-column>
      </DsDataTable>
    </div>

    <!-- 门店详情抽屉（含操作日志） -->
    <DsDetailDrawer v-model="drawerVisible" :title="`门店档案 · ${detail.store_name || ''}`" size="700px">
      <el-descriptions :column="2" border size="small" style="margin-bottom: 18px">
        <el-descriptions-item label="门店编码">{{ detail.store_code || '-' }}</el-descriptions-item>
        <el-descriptions-item label="门店名称">{{ detail.store_name || '-' }}</el-descriptions-item>
        <el-descriptions-item label="联系人">{{ detail.contact_name || '-' }}</el-descriptions-item>
        <el-descriptions-item label="联系电话">{{ detail.contact_mobile || '-' }}</el-descriptions-item>
        <el-descriptions-item label="所属区域">{{ detail.city || detail.region || '-' }}</el-descriptions-item>
        <el-descriptions-item label="归属仓库">{{ detail.warehouse_name || '主仓' }}</el-descriptions-item>
        <el-descriptions-item label="审核状态">{{ detail.audit_status || '-' }}</el-descriptions-item>
        <el-descriptions-item label="启用状态">{{ Number(detail.status) === 1 ? '已启用' : '已停用' }}</el-descriptions-item>
        <el-descriptions-item label="详细地址" :span="2">{{ detail.address || '-' }}</el-descriptions-item>
      </el-descriptions>

      <h4 class="drawer-sub-title">最近门店操作日志</h4>
      <el-table :data="storeLogs" border size="small" empty-text="暂无相关操作日志">
        <el-table-column prop="action" label="动作" width="140" />
        <el-table-column prop="operator_name" label="操作人" width="110" />
        <el-table-column prop="path" label="接口" min-width="180" />
        <el-table-column prop="created_at" label="时间" width="160" />
      </el-table>

      <template #footer>
        <el-button @click="drawerVisible = false">关闭</el-button>
        <el-button v-perm="'store:update'" type="primary" @click="() => { drawerVisible = false; openEdit(detail) }">编辑资料</el-button>
      </template>
    </DsDetailDrawer>

    <!-- 新增 / 编辑门店弹窗 -->
    <el-dialog v-model="editVisible" :title="editMode === 'create' ? '新增合作门店' : '编辑门店信息'" width="540px">
      <el-form :model="editForm" label-width="100px">
        <el-form-item v-if="editMode === 'create'" label="门店编码">
          <el-input v-model="editForm.store_code" placeholder="留空自动生成 ST 编码" />
        </el-form-item>
        <el-form-item label="门店名称" required><el-input v-model="editForm.store_name" placeholder="请输入门店全称" /></el-form-item>
        <el-form-item label="联系人" required><el-input v-model="editForm.contact_name" placeholder="店长或采购负责人" /></el-form-item>
        <el-form-item label="联系电话" required><el-input v-model="editForm.contact_mobile" placeholder="11位手机号" /></el-form-item>
        <el-form-item label="所属城市"><el-input v-model="editForm.city" placeholder="如：杭州市 / 上海市" /></el-form-item>
        <el-form-item label="详细地址"><el-input v-model="editForm.address" placeholder="街道门牌号" /></el-form-item>
        <el-form-item label="门店等级">
          <el-select v-model="editForm.level_id" style="width: 100%">
            <el-option label="L1 标准门店" :value="1" />
            <el-option label="L2 金牌门店" :value="2" />
            <el-option label="L3 战略大客户" :value="3" />
          </el-select>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="editVisible = false">取消</el-button>
        <el-button type="primary" :loading="saving" @click="saveEdit">{{ editMode === 'create' ? '确认创建' : '保存修改' }}</el-button>
      </template>
    </el-dialog>

    <!-- 门店入驻审核弹窗 -->
    <el-dialog v-model="auditVisible" title="门店入驻审核" width="460px">
      <el-form :model="auditForm" label-width="90px">
        <el-form-item label="审核结果">
          <el-radio-group v-model="auditForm.approved">
            <el-radio :value="true">审核通过（开通批发价与配货）</el-radio>
            <el-radio :value="false">驳回申请</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="审核说明">
          <el-input v-model="auditForm.remark" type="textarea" :rows="3" placeholder="请输入审核意见或驳回原因" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="auditVisible = false">取消</el-button>
        <el-button type="primary" :loading="auditing" @click="submitAudit">确认提交</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { adminApi } from '@/api/admin'
import { exportRowsToExcel } from '@/utils/exportExcel'
import { formatDateTime } from '@/utils/format'
import DsPageHeader from '@/components/DsPageHeader.vue'
import DsFilterBar from '@/components/DsFilterBar.vue'
import DsDataTable from '@/components/DsDataTable.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'
import DsDetailDrawer from '@/components/DsDetailDrawer.vue'

const router = useRouter()
const filters = reactive({ keyword: '', audit_status: '', status: '' as string | number })
const page = ref(1)
const pageSize = ref(20)
const total = ref(0)
const loading = ref(false)
const rows = ref<Array<Record<string, unknown>>>([])
const selected = ref<Array<Record<string, unknown>>>([])

const drawerVisible = ref(false)
const detail = ref<Record<string, unknown>>({})
const storeLogs = ref<Array<Record<string, unknown>>>([])

const editVisible = ref(false)
const editMode = ref<'create' | 'edit'>('create')
const editId = ref(0)
const saving = ref(false)
const editForm = reactive({
  store_code: '',
  store_name: '',
  contact_name: '',
  contact_mobile: '',
  city: '',
  address: '',
  level_id: 1
})

const auditVisible = ref(false)
const auditId = ref(0)
const auditing = ref(false)
const auditForm = reactive({ approved: true, remark: '' })

async function loadData() {
  loading.value = true
  try {
    const res = await adminApi.listStores({
      keyword: filters.keyword || undefined,
      audit_status: filters.audit_status || undefined,
      status: filters.status === '' ? undefined : filters.status,
      page: page.value,
      page_size: pageSize.value
    })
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

function onSearch() { page.value = 1; loadData() }
function onReset() { filters.keyword = ''; filters.audit_status = ''; filters.status = ''; onSearch() }

async function openDetail(row: Record<string, unknown>) {
  drawerVisible.value = true
  detail.value = { ...row }
  storeLogs.value = []
  const id = Number(row.id || 0)
  if (id) {
    const [full, logs] = await Promise.all([
      adminApi.getStore(id).catch(() => null),
      adminApi.listOperationLogs({ module: 'store', page: 1, page_size: 10 }).catch(() => ({ list: [] }))
    ])
    if (full) detail.value = { ...row, ...full }
    storeLogs.value = (logs as any)?.list || []
  }
}

function openCreate() {
  editMode.value = 'create'
  editId.value = 0
  Object.assign(editForm, { store_code: '', store_name: '', contact_name: '', contact_mobile: '', city: '', address: '', level_id: 1 })
  editVisible.value = true
}

function openEdit(row: Record<string, unknown>) {
  editMode.value = 'edit'
  editId.value = Number(row.id || 0)
  Object.assign(editForm, {
    store_code: String(row.store_code || ''),
    store_name: String(row.store_name || ''),
    contact_name: String(row.contact_name || ''),
    contact_mobile: String(row.contact_mobile || ''),
    city: String(row.city || ''),
    address: String(row.address || ''),
    level_id: Number(row.level_id || 1)
  })
  editVisible.value = true
}

async function saveEdit() {
  if (!editForm.store_name.trim() || !editForm.contact_name.trim() || !editForm.contact_mobile.trim()) {
    return ElMessage.warning('请填写门店名称、联系人及联系电话')
  }
  saving.value = true
  try {
    if (editMode.value === 'create') {
      await adminApi.createStore({ ...editForm })
      ElMessage.success('门店创建成功')
    } else if (editId.value) {
      await adminApi.updateStore(editId.value, { ...editForm })
      ElMessage.success('门店信息已更新')
    }
    editVisible.value = false
    loadData()
  } finally {
    saving.value = false
  }
}

function openAudit(row: Record<string, unknown>) {
  auditId.value = Number(row.id || 0)
  auditForm.approved = true
  auditForm.remark = ''
  auditVisible.value = true
}

async function submitAudit() {
  if (!auditId.value) return
  auditing.value = true
  try {
    await adminApi.auditStore(auditId.value, { approved: auditForm.approved, remark: auditForm.remark })
    ElMessage.success(auditForm.approved ? '门店审核已通过' : '门店申请已驳回')
    auditVisible.value = false
    loadData()
  } finally {
    auditing.value = false
  }
}

async function toggleStatus(row: Record<string, unknown>) {
  const id = Number(row.id || 0)
  const nextStatus = Number(row.status) === 1 ? 0 : 1
  await ElMessageBox.confirm(`确认${nextStatus === 1 ? '启用' : '停用'}门店「${row.store_name}」？`, '状态变更确认', { type: 'warning' })
  await adminApi.updateStore(id, { status: nextStatus })
  ElMessage.success('状态已更新')
  loadData()
}

async function batchToggle(nextStatus: number) {
  const ids = selected.value.map((r) => Number(r.id || 0)).filter((v) => v > 0)
  if (!ids.length) return
  await ElMessageBox.confirm(`确认批量${nextStatus === 1 ? '启用' : '停用'}已勾选的 ${ids.length} 家门店？`, '批量操作确认', { type: 'warning' })
  await adminApi.batchStoreStatus(ids, nextStatus)
  ElMessage.success(`已完成 ${ids.length} 家门店批量${nextStatus === 1 ? '启用' : '停用'}`)
  selected.value = []
  loadData()
}

async function archiveStore(row: Record<string, unknown>) {
  const id = Number(row.id || 0)
  await ElMessageBox.confirm(
    `确认对已停用门店「${row.store_name}」执行安全归档？系统将校验是否存在未完结订单，严禁物理删除历史数据。`,
    '安全归档确认',
    { type: 'warning' }
  )
  await adminApi.archiveStore(id)
  ElMessage.success('门店已安全停用归档')
  loadData()
}

function exportExcel() {
  const target = selected.value.length ? selected.value : rows.value
  exportRowsToExcel(
    'stores',
    [
      { key: 'store_code', label: '门店编码' },
      { key: 'store_name', label: '门店名称' },
      { key: 'contact_name', label: '联系人' },
      { key: 'contact_mobile', label: '联系电话' },
      { key: 'audit_status', label: '审核状态' },
      { key: 'status', label: '启用状态' }
    ],
    target
  )
}

onMounted(loadData)
</script>

<style scoped lang="scss">
.batch-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 10px 14px;
  margin-bottom: 12px;
  border-radius: 8px;
  background: var(--ds-primary-soft, #eef4fc);
  border: 1px solid rgba(36, 87, 167, 0.2);
}
.batch-count { font-size: 13px; color: var(--ds-text-primary); }
.batch-actions { display: flex; gap: 8px; }
.drawer-sub-title { margin: 0 0 10px; font-size: 14px; font-weight: 600; color: var(--ds-text-primary); }
</style>
