<template>
  <div>
    <DsPageHeader title="角色权限管理" subtitle="配置 RBAC 角色与树形细粒度菜单/操作权限，变更后实时失效关联管理员权限缓存">
      <template #actions>
        <el-button v-perm="'system:roles'" type="primary" @click="openCreate">新增角色</el-button>
        <el-button type="success" plain @click="exportExcel">导出 Excel</el-button>
      </template>
    </DsPageHeader>

    <div class="page-card">
      <DsFilterBar @search="loadData" @reset="onReset">
        <el-input v-model="keyword" placeholder="搜索角色编码 / 名称 / 说明" clearable style="width: 240px" @keyup.enter="loadData" />
      </DsFilterBar>

      <DsDataTable :data="filteredRows" :loading="loading" :show-pagination="false">
        <el-table-column prop="id" label="ID" width="75" />
        <el-table-column prop="code" label="角色编码" min-width="160" />
        <el-table-column prop="name" label="角色名称" min-width="150" />
        <el-table-column label="已配权限数" width="115" align="right">
          <template #default="{ row }">
            <span class="b2b-num">{{ Array.isArray(row.permission_ids) ? row.permission_ids.length : 0 }} 项</span>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <DsStatusTag :label="Number(row.status ?? 1) === 1 ? '已启用' : '已停用'" :tone="Number(row.status ?? 1) === 1 ? 'success' : 'neutral'" />
          </template>
        </el-table-column>
        <el-table-column prop="description" label="角色说明" min-width="220" show-overflow-tooltip />
        <el-table-column label="操作" width="290" fixed="right">
          <template #default="{ row }">
            <el-button v-perm="'system:roles'" link type="primary" @click="openPermDrawer(row)">配置权限</el-button>
            <el-button v-perm="'system:roles'" link type="primary" @click="openEdit(row)">编辑</el-button>
            <el-button v-perm="'system:roles'" link type="primary" @click="handleCopy(row)">复制</el-button>
            <el-button
              v-perm="'system:roles'"
              link
              :type="Number(row.status ?? 1) === 1 ? 'warning' : 'success'"
              :disabled="String(row.code || '').toUpperCase() === 'SUPER_ADMIN'"
              @click="handleToggleStatus(row)"
            >
              {{ Number(row.status ?? 1) === 1 ? '停用' : '启用' }}
            </el-button>
            <el-button
              v-perm="'system:roles'"
              link
              type="danger"
              :disabled="isBuiltinRole(String(row.code || ''))"
              @click="handleDelete(row)"
            >
              删除
            </el-button>
          </template>
        </el-table-column>
      </DsDataTable>
    </div>

    <!-- 新增 / 编辑角色弹窗 -->
    <el-dialog v-model="dialogVisible" :title="editingRoleId ? '编辑角色' : '新增角色'" width="520px">
      <el-form :model="form" label-width="100px">
        <el-form-item label="角色编码">
          <el-input v-model="form.code" :disabled="Boolean(editingRoleId)" placeholder="如 OPS_MANAGER" />
        </el-form-item>
        <el-form-item label="角色名称"><el-input v-model="form.name" placeholder="如 运营经理" /></el-form-item>
        <el-form-item label="角色说明"><el-input v-model="form.description" type="textarea" :rows="3" /></el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="submitting" @click="submitForm">确认提交</el-button>
      </template>
    </el-dialog>

    <!-- 树形权限配置与权限预览抽屉 -->
    <DsDetailDrawer v-model="permDrawerVisible" :title="`树形权限配置 · ${activeRole?.name || ''}`" size="860px">
      <div class="perm-toolbar">
        <div class="pt-left">
          <el-button size="small" @click="selectAllPerms">全选</el-button>
          <el-button size="small" @click="invertPerms">反选</el-button>
          <el-button size="small" @click="toggleExpandAll(true)">展开全部</el-button>
          <el-button size="small" @click="toggleExpandAll(false)">收起全部</el-button>
        </div>
        <div class="pt-right">
          <el-button size="small" plain type="primary" @click="selectByAction('list')">仅选查询</el-button>
          <el-button size="small" plain type="warning" @click="selectByAction('audit')">勾选审核</el-button>
          <el-button size="small" plain type="success" @click="selectByAction('export')">勾选导出</el-button>
        </div>
      </div>

      <div class="perm-split">
        <div class="perm-tree-pane">
          <div class="pane-head">模块与细粒度操作权限树</div>
          <el-tree
            ref="treeRef"
            :data="permTreeData"
            show-checkbox
            node-key="nodeKey"
            :default-expand-all="true"
            :props="{ label: 'label', children: 'children' }"
            @check="syncCheckedPreview"
          >
            <template #default="{ data }">
              <span class="tree-node-row">
                <span>{{ data.label }}</span>
                <span v-if="data.code" class="node-code">{{ data.code }}</span>
              </span>
            </template>
          </el-tree>
        </div>

        <div class="perm-preview-pane">
          <div class="pane-head">当前角色权限预览（已选 {{ checkedPermItems.length }} 项）</div>
          <div v-if="checkedPermItems.length === 0" class="preview-empty">尚未勾选任何操作权限</div>
          <div v-else class="preview-list">
            <div v-for="p in checkedPermItems" :key="p.id" class="preview-chip">
              <span class="pc-name">{{ p.name }}</span>
              <span class="pc-code">{{ p.code }}</span>
            </div>
          </div>
        </div>
      </div>

      <template #footer>
        <el-button @click="permDrawerVisible = false">取消</el-button>
        <el-button type="primary" :loading="savingPerms" @click="saveRolePermissions">保存权限并刷新缓存</el-button>
      </template>
    </DsDetailDrawer>
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox, type ElTree } from 'element-plus'
import { adminApi } from '@/api/admin'
import { exportRowsToExcel } from '@/utils/exportExcel'
import DsPageHeader from '@/components/DsPageHeader.vue'
import DsFilterBar from '@/components/DsFilterBar.vue'
import DsDataTable from '@/components/DsDataTable.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'
import DsDetailDrawer from '@/components/DsDetailDrawer.vue'

interface PermItem {
  id: number
  code: string
  name: string
  module?: string
  type?: string
}

interface TreeNode {
  nodeKey: string
  label: string
  id?: number
  code?: string
  children?: TreeNode[]
}

const MODULE_LABELS: Record<string, string> = {
  dashboard: '经营工作台',
  store: '门店管理与审核',
  product: '商品 / 分类 / SKU / 协议价',
  inventory: '库存与仓库管理',
  picking: '配货清单管理',
  order: '订单与物流履约',
  aftersale: '售后、退款与运费补偿',
  payment: '微信支付配置',
  finance: '财务流水与报表',
  erp: '聚水潭 ERP 集成',
  system: '系统与 RBAC 管理',
  h5_picking: 'H5 总部配货岗位权限'
}

const keyword = ref('')
const loading = ref(false)
const rows = ref<Array<Record<string, unknown>>>([])
const allPerms = ref<PermItem[]>([])

const dialogVisible = ref(false)
const editingRoleId = ref(0)
const submitting = ref(false)
const form = reactive({ code: '', name: '', description: '' })

const permDrawerVisible = ref(false)
const activeRole = ref<Record<string, unknown> | null>(null)
const treeRef = ref<InstanceType<typeof ElTree>>()
const checkedPermIds = ref<number[]>([])
const savingPerms = ref(false)

const filteredRows = computed(() => {
  const kw = keyword.value.trim().toLowerCase()
  if (!kw) return rows.value
  return rows.value.filter((r) =>
    `${r.code || ''} ${r.name || ''} ${r.description || ''}`.toLowerCase().includes(kw)
  )
})

const permTreeData = computed<TreeNode[]>(() => {
  const groups = new Map<string, PermItem[]>()
  for (const p of allPerms.value) {
    const mod = p.module || (p.code.includes(':') ? p.code.split(':')[0] : 'system')
    if (!groups.has(mod)) groups.set(mod, [])
    groups.get(mod)!.push(p)
  }
  const tree: TreeNode[] = []
  groups.forEach((items, mod) => {
    tree.push({
      nodeKey: `mod:${mod}`,
      label: `${MODULE_LABELS[mod] || mod} (${items.length})`,
      children: items.map((it) => ({
        nodeKey: `perm:${it.id}`,
        id: it.id,
        label: it.name,
        code: it.code
      }))
    })
  })
  return tree
})

const checkedPermItems = computed(() => {
  const set = new Set(checkedPermIds.value)
  return allPerms.value.filter((p) => set.has(p.id))
})

function isBuiltinRole(code: string) {
  return ['SUPER_ADMIN', 'HQ_PICKER', 'HQ_PICKING_SUPERVISOR', 'HQ_ADMIN'].includes(code.toUpperCase())
}

async function loadData() {
  loading.value = true
  try {
    const [roleRes, permRes] = await Promise.all([
      adminApi.listRoles(),
      adminApi.listPermissions().catch(() => [])
    ])
    rows.value = Array.isArray(roleRes) ? roleRes : ((roleRes as unknown as { list?: Array<Record<string, unknown>> })?.list || [])
    allPerms.value = (Array.isArray(permRes) ? permRes : []) as unknown as PermItem[]
  } finally {
    loading.value = false
  }
}

function onReset() { keyword.value = ''; loadData() }

function openCreate() {
  editingRoleId.value = 0
  form.code = ''
  form.name = ''
  form.description = ''
  dialogVisible.value = true
}

function openEdit(row: Record<string, unknown>) {
  editingRoleId.value = Number(row.id)
  form.code = String(row.code || '')
  form.name = String(row.name || '')
  form.description = String(row.description || '')
  dialogVisible.value = true
}

async function submitForm() {
  if (!form.code.trim() || !form.name.trim()) {
    return ElMessage.warning('请填写角色编码和名称')
  }
  submitting.value = true
  try {
    if (editingRoleId.value) {
      await adminApi.updateRole(editingRoleId.value, { name: form.name.trim(), description: form.description.trim() })
    } else {
      await adminApi.saveRole({ code: form.code.trim(), name: form.name.trim(), description: form.description.trim() })
    }
    ElMessage.success('角色保存成功')
    dialogVisible.value = false
    loadData()
  } finally {
    submitting.value = false
  }
}

async function handleCopy(row: Record<string, unknown>) {
  await ElMessageBox.confirm(`确认复制角色「${row.name}」及其全部权限配置？`, '复制角色')
  await adminApi.copyRole(Number(row.id))
  ElMessage.success('已生成角色副本')
  loadData()
}

async function handleToggleStatus(row: Record<string, unknown>) {
  const nextStatus = Number(row.status ?? 1) === 1 ? 0 : 1
  await ElMessageBox.confirm(`确认${nextStatus === 1 ? '启用' : '停用'}角色「${row.name}」？停用后该角色绑定管理员权限将即时失效。`, '状态变更确认')
  await adminApi.updateRole(Number(row.id), { status: nextStatus })
  ElMessage.success(nextStatus === 1 ? '角色已启用' : '角色已停用')
  loadData()
}

async function handleDelete(row: Record<string, unknown>) {
  await ElMessageBox.confirm(`确认删除自定义角色「${row.name}」？若已绑定管理员将拒绝删除。`, '删除确认', { type: 'warning' })
  await adminApi.deleteRole(Number(row.id))
  ElMessage.success('角色已删除')
  loadData()
}

async function openPermDrawer(row: Record<string, unknown>) {
  activeRole.value = row
  permDrawerVisible.value = true
  const ids = Array.isArray(row.permission_ids) ? (row.permission_ids as number[]).map(Number) : []
  checkedPermIds.value = ids
  await nextTick()
  treeRef.value?.setCheckedKeys(ids.map((id) => `perm:${id}`))
}

function syncCheckedPreview() {
  const keys = (treeRef.value?.getCheckedKeys(true) || []) as string[]
  checkedPermIds.value = keys
    .filter((k) => k.startsWith('perm:'))
    .map((k) => Number(k.slice(5)))
}

function selectAllPerms() {
  const allIds = allPerms.value.map((p) => p.id)
  treeRef.value?.setCheckedKeys(allIds.map((id) => `perm:${id}`))
  checkedPermIds.value = allIds
}

function invertPerms() {
  const cur = new Set(checkedPermIds.value)
  const nextIds = allPerms.value.filter((p) => !cur.has(p.id)).map((p) => p.id)
  treeRef.value?.setCheckedKeys(nextIds.map((id) => `perm:${id}`))
  checkedPermIds.value = nextIds
}

function toggleExpandAll(expand: boolean) {
  const store = (treeRef.value as unknown as { store?: { nodesMap?: Record<string, { expanded: boolean }> } })?.store
  if (!store?.nodesMap) return
  Object.values(store.nodesMap).forEach((node) => { node.expanded = expand })
}

function selectByAction(actionKw: string) {
  const matched = allPerms.value
    .filter((p) => p.code.includes(`:${actionKw}`) || (actionKw === 'list' && (p.code.endsWith(':view') || p.code === 'dashboard')))
    .map((p) => p.id)
  const merged = Array.from(new Set([...checkedPermIds.value, ...matched]))
  treeRef.value?.setCheckedKeys(merged.map((id) => `perm:${id}`))
  checkedPermIds.value = merged
}

async function saveRolePermissions() {
  if (!activeRole.value) return
  savingPerms.value = true
  try {
    await adminApi.assignRolePermissions(Number(activeRole.value.id), checkedPermIds.value)
    ElMessage.success('角色权限已保存，关联管理员缓存已刷新')
    permDrawerVisible.value = false
    loadData()
  } finally {
    savingPerms.value = false
  }
}

function exportExcel() {
  exportRowsToExcel('roles', [
    { key: 'id', label: '角色ID' },
    { key: 'code', label: '角色编码' },
    { key: 'name', label: '角色名称' },
    { key: 'description', label: '说明' }
  ], filteredRows.value)
}

onMounted(loadData)
</script>

<style scoped lang="scss">
.perm-toolbar {
  display: flex;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 10px;
  padding-bottom: 14px;
  margin-bottom: 14px;
  border-bottom: 1px solid var(--ds-border);
}
.pt-left, .pt-right { display: flex; gap: 8px; flex-wrap: wrap; }
.perm-split {
  display: grid;
  grid-template-columns: 1.25fr 1fr;
  gap: 16px;
  min-height: 460px;
}
.perm-tree-pane, .perm-preview-pane {
  border: 1px solid var(--ds-border);
  border-radius: var(--ds-radius-md);
  padding: 12px 14px;
  background: var(--ds-bg-subtle);
  max-height: 540px;
  overflow-y: auto;
}
.pane-head {
  font-size: 13px;
  font-weight: 700;
  color: var(--ds-text-primary);
  margin-bottom: 10px;
  padding-bottom: 8px;
  border-bottom: 1px solid var(--ds-border);
}
.tree-node-row { display: inline-flex; align-items: center; gap: 8px; font-size: 13px; }
.node-code { font-family: var(--ds-font-mono); font-size: 11px; color: var(--ds-text-muted); }
.preview-empty { color: var(--ds-text-muted); font-size: 13px; padding: 24px 0; text-align: center; }
.preview-list { display: flex; flex-direction: column; gap: 6px; }
.preview-chip {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 6px 10px;
  border-radius: var(--ds-radius-sm);
  background: var(--ds-bg-card);
  border: 1px solid var(--ds-border);
  font-size: 12px;
}
.pc-name { font-weight: 600; color: var(--ds-text-primary); }
.pc-code { font-family: var(--ds-font-mono); font-size: 11px; color: var(--ds-primary); }
</style>
