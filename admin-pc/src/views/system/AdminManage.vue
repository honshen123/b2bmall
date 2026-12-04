<template>
  <div>
    <DsPageHeader title="管理员管理" subtitle="维护总部运营与 H5 配货账号、多角色绑定、授权门店范围与密码重置（超管账号受安全保护）">
      <template #actions>
        <el-button v-perm="'system:admins'" type="primary" @click="openCreate">新增管理员</el-button>
        <el-button type="success" plain @click="exportExcel">导出 Excel</el-button>
      </template>
    </DsPageHeader>

    <div class="page-card">
      <DsFilterBar @search="() => { page = 1; loadData() }" @reset="onReset">
        <el-input v-model="keyword" placeholder="账号 / 姓名 / 手机号" clearable style="width: 240px" @keyup.enter="loadData" />
      </DsFilterBar>

      <DsDataTable
        :data="rows"
        :loading="loading"
        :page="page"
        :page-size="pageSize"
        :total="total"
        @update:page="(p) => { page = p; loadData() }"
        @update:page-size="(s) => { pageSize = s; page = 1; loadData() }"
      >
        <el-table-column prop="username" label="登录账号" min-width="130" />
        <el-table-column prop="real_name" label="真实姓名" min-width="115" />
        <el-table-column prop="mobile" label="手机号" width="130" />
        <el-table-column prop="department" label="部门" min-width="120" />
        <el-table-column label="绑定角色" min-width="180">
          <template #default="{ row }">
            <span v-if="Number(row.is_super) === 1" class="role-chip super">超级管理员</span>
            <span v-for="r in (row.roles as Array<{ id?: number; name: string }> || [])" :key="r.name" class="role-chip">{{ r.name }}</span>
          </template>
        </el-table-column>
        <el-table-column label="门店数据范围" width="130">
          <template #default="{ row }">
            {{ Number(row.is_super) === 1 || Number(row.data_scope) === 1 ? '全部门店' : `指定 ${(row.store_ids as number[] || []).length} 店` }}
          </template>
        </el-table-column>
        <el-table-column label="状态" width="95">
          <template #default="{ row }">
            <DsStatusTag :label="Number(row.status) === 1 ? '启用' : '停用'" :tone="Number(row.status) === 1 ? 'success' : 'neutral'" />
          </template>
        </el-table-column>
        <el-table-column label="操作" width="210" fixed="right">
          <template #default="{ row }">
            <el-button v-perm="'system:admins'" link type="primary" @click="openEdit(row)">编辑/分配角色</el-button>
            <el-button v-perm="'system:admins'" link type="warning" @click="openResetPwd(row)">重置密码</el-button>
            <el-button
              v-perm="'system:admins'"
              link
              :type="Number(row.status) === 1 ? 'danger' : 'success'"
              :disabled="Number(row.is_super) === 1"
              @click="toggleStatus(row)"
            >
              {{ Number(row.status) === 1 ? '停用' : '启用' }}
            </el-button>
          </template>
        </el-table-column>
      </DsDataTable>
    </div>

    <!-- 新增 / 编辑管理员弹窗 -->
    <el-dialog v-model="dialogVisible" :title="editingId ? '编辑管理员与角色权限范围' : '新增管理员账号'" width="560px">
      <el-form :model="form" label-width="110px">
        <el-form-item label="登录账号"><el-input v-model="form.username" :disabled="Boolean(editingId)" /></el-form-item>
        <el-form-item v-if="!editingId" label="初始密码"><el-input v-model="form.password" show-password /></el-form-item>
        <el-form-item label="真实姓名"><el-input v-model="form.real_name" /></el-form-item>
        <el-form-item label="手机号"><el-input v-model="form.mobile" /></el-form-item>
        <el-form-item label="部门"><el-input v-model="form.department" /></el-form-item>
        <el-form-item label="绑定角色">
          <el-select v-model="form.role_ids" multiple placeholder="支持绑定多个角色" style="width: 100%">
            <el-option v-for="r in roleOptions" :key="Number(r.id)" :label="`${r.name} (${r.code})`" :value="Number(r.id)" />
          </el-select>
        </el-form-item>
        <el-form-item label="门店数据范围">
          <el-radio-group v-model="form.data_scope">
            <el-radio :value="1">全部门店</el-radio>
            <el-radio :value="2">仅指定授权门店</el-radio>
          </el-radio-group>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="submitting" @click="submitForm">保存</el-button>
      </template>
    </el-dialog>

    <!-- 重置密码弹窗 -->
    <el-dialog v-model="pwdVisible" title="重置管理员密码" width="420px">
      <el-form label-width="90px">
        <el-form-item label="新密码"><el-input v-model="newPassword" show-password placeholder="至少 8 位强密码" /></el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="pwdVisible = false">取消</el-button>
        <el-button type="primary" :loading="submitting" @click="submitResetPwd">确认重置</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { adminApi } from '@/api/admin'
import { exportRowsToExcel } from '@/utils/exportExcel'
import DsPageHeader from '@/components/DsPageHeader.vue'
import DsFilterBar from '@/components/DsFilterBar.vue'
import DsDataTable from '@/components/DsDataTable.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'

const keyword = ref('')
const page = ref(1)
const pageSize = ref(20)
const total = ref(0)
const loading = ref(false)
const rows = ref<Array<Record<string, unknown>>>([])
const roleOptions = ref<Array<Record<string, unknown>>>([])

const dialogVisible = ref(false)
const editingId = ref(0)
const submitting = ref(false)
const form = reactive({
  username: '',
  password: '',
  real_name: '',
  mobile: '',
  department: '',
  data_scope: 1,
  status: 1,
  role_ids: [] as number[]
})

const pwdVisible = ref(false)
const pwdAdminId = ref(0)
const newPassword = ref('')

async function loadData() {
  loading.value = true
  try {
    const [res, roles] = await Promise.all([
      adminApi.listAdmins({ keyword: keyword.value, page: page.value, page_size: pageSize.value }),
      adminApi.listRoles().catch(() => [])
    ])
    rows.value = Array.isArray(res) ? res : ((res as unknown as { list?: Array<Record<string, unknown>> })?.list || [])
    total.value = Number((res as unknown as { total?: number })?.total || rows.value.length)
    roleOptions.value = Array.isArray(roles) ? roles : []
  } finally {
    loading.value = false
  }
}

function onReset() { keyword.value = ''; page.value = 1; loadData() }

function openCreate() {
  editingId.value = 0
  Object.assign(form, { username: '', password: '', real_name: '', mobile: '', department: '', data_scope: 1, status: 1, role_ids: [] })
  dialogVisible.value = true
}

function openEdit(row: Record<string, unknown>) {
  editingId.value = Number(row.id)
  const boundRoles = (row.roles as Array<{ role_id?: number; id?: number }>) || []
  Object.assign(form, {
    username: String(row.username || ''),
    password: '',
    real_name: String(row.real_name || ''),
    mobile: String(row.mobile || ''),
    department: String(row.department || ''),
    data_scope: Number(row.data_scope || 1),
    status: Number(row.status ?? 1),
    role_ids: boundRoles.map((r) => Number(r.role_id || r.id)).filter((n) => n > 0)
  })
  dialogVisible.value = true
}

async function submitForm() {
  submitting.value = true
  try {
    if (editingId.value) {
      await adminApi.updateAdmin(editingId.value, {
        real_name: form.real_name,
        mobile: form.mobile,
        department: form.department,
        data_scope: form.data_scope,
        status: form.status,
        role_ids: form.role_ids
      })
    } else {
      await adminApi.createAdmin({ ...form })
    }
    ElMessage.success('保存成功')
    dialogVisible.value = false
    loadData()
  } finally {
    submitting.value = false
  }
}

function openResetPwd(row: Record<string, unknown>) {
  pwdAdminId.value = Number(row.id)
  newPassword.value = ''
  pwdVisible.value = true
}

async function submitResetPwd() {
  if (newPassword.value.length < 8) return ElMessage.warning('新密码长度至少为 8 位')
  submitting.value = true
  try {
    await adminApi.resetAdminPassword(pwdAdminId.value, newPassword.value)
    ElMessage.success('密码重置成功')
    pwdVisible.value = false
  } finally {
    submitting.value = false
  }
}

async function toggleStatus(row: Record<string, unknown>) {
  const next = Number(row.status) === 1 ? 0 : 1
  await ElMessageBox.confirm(`确认${next === 1 ? '启用' : '停用'}管理员「${row.real_name || row.username}」？`, '状态变更确认')
  await adminApi.updateAdmin(Number(row.id), {
    real_name: row.real_name,
    mobile: row.mobile,
    department: row.department,
    data_scope: Number(row.data_scope || 1),
    status: next
  })
  ElMessage.success(next === 1 ? '已启用' : '已停用')
  loadData()
}

function exportExcel() {
  exportRowsToExcel('admins', [
    { key: 'username', label: '账号' },
    { key: 'real_name', label: '姓名' },
    { key: 'mobile', label: '手机号' },
    { key: 'department', label: '部门' },
    { key: 'status', label: '状态' }
  ], rows.value)
}

onMounted(loadData)
</script>

<style scoped lang="scss">
.role-chip {
  display: inline-block;
  font-size: 11px;
  font-weight: 600;
  color: var(--ds-primary);
  background: var(--ds-primary-light);
  padding: 2px 8px;
  border-radius: var(--ds-radius-sm);
  margin-right: 6px;
}
.role-chip.super {
  color: var(--ds-warning);
  background: var(--ds-warning-bg);
}
</style>
