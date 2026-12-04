<template>
  <div>
    <DsPageHeader title="商品管理" subtitle="统一管理商品主档、总部批发价、MOQ 起订与整箱/散件规则及上下架状态">
      <template #actions>
        <el-button v-perm="'product:create'" type="primary" @click="openCreate">新增商品</el-button>
        <el-button type="success" plain @click="exportExcel">导出 Excel</el-button>
      </template>
    </DsPageHeader>

    <div class="kpi-grid-4">
      <DsKpiCard icon="box" label="商品主档总数" :value="formatQty(total)" sub="当前类目与筛选条件" tone="primary" />
      <DsKpiCard icon="check" label="本页已上架" :value="onShelfCount" sub="门店小程序与 H5 可见" tone="success" status-text="在售" />
      <DsKpiCard icon="wallet" label="本页已下架" :value="offShelfCount" sub="已暂停门店订货" tone="default" />
      <DsKpiCard icon="store" label="整箱起批商品" :value="wholeCaseCount" sub="强制按箱规倍数下单" tone="primary" featured />
    </div>

    <div class="page-card">
      <DsFilterBar @search="onSearch" @reset="onReset">
        <el-input v-model="filters.keyword" placeholder="SPU 编码 / 商品名称" clearable style="width: 230px" @keyup.enter="onSearch" />
        <el-select v-model="filters.category_id" placeholder="全部分类" clearable style="width: 160px">
          <el-option v-for="c in categories" :key="String(c.id)" :label="String(c.name || c.id)" :value="c.id" />
        </el-select>
        <el-select v-model="filters.status" placeholder="上下架状态" clearable style="width: 130px">
          <el-option label="已上架" :value="1" />
          <el-option label="已下架" :value="0" />
        </el-select>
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
        <el-table-column type="selection" width="46" />
        <el-table-column label="商品信息" min-width="230">
          <template #default="{ row }">
            <div class="prod-cell">
              <el-image v-if="row.cover_image" :src="String(row.cover_image)" fit="cover" class="prod-thumb" />
              <div v-else class="prod-thumb placeholder">IMG</div>
              <div>
                <el-button link type="primary" @click="openDetail(row)">{{ row.name }}</el-button>
                <div class="cell-sub">SPU: {{ row.spu_code }}</div>
              </div>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="总部批发价" width="125" align="right">
          <template #default="{ row }"><span class="b2b-num price-strong">{{ formatCurrency(row.wholesale_price) }}</span></template>
        </el-table-column>
        <el-table-column label="建议零售价" width="125" align="right">
          <template #default="{ row }"><span class="b2b-num price-muted">{{ formatCurrency(row.retail_price) }}</span></template>
        </el-table-column>
        <el-table-column label="MOQ / 箱规规则" min-width="150">
          <template #default="{ row }">
            <span>起订 {{ row.min_order_qty || 1 }} · {{ Number(row.is_whole_case_only) ? `整箱(${row.case_pack_qty || 1})` : '支持散件' }}</span>
          </template>
        </el-table-column>
        <el-table-column label="上架状态" width="110">
          <template #default="{ row }">
            <DsStatusTag
              :label="Number(row.status) === 1 ? '已上架' : '已下架'"
              :tone="Number(row.status) === 1 ? 'success' : 'neutral'"
            />
          </template>
        </el-table-column>
        <el-table-column label="操作" width="190" fixed="right">
          <template #default="{ row }">
            <el-button link type="primary" @click="openDetail(row)">详情</el-button>
            <el-button v-perm="'product:update'" link type="primary" @click="openEdit(row)">编辑</el-button>
            <el-button v-perm="'product:publish'" link :type="Number(row.status) === 1 ? 'warning' : 'success'" @click="toggleStatus(row)">
              {{ Number(row.status) === 1 ? '下架' : '上架' }}
            </el-button>
            <el-button v-perm="'product:delete'" link type="danger" @click="archiveProduct(row)">归档</el-button>
          </template>
        </el-table-column>
      </DsDataTable>
    </div>

    <!-- 商品详情抽屉 -->
    <DsDetailDrawer v-model="drawerVisible" :title="`商品详情 · ${detail.name || ''}`" size="680px">
      <el-descriptions :column="2" border size="small">
        <el-descriptions-item label="SPU 编码">{{ detail.spu_code || '-' }}</el-descriptions-item>
        <el-descriptions-item label="商品名称">{{ detail.name || '-' }}</el-descriptions-item>
        <el-descriptions-item label="总部批发价">{{ formatCurrency(detail.wholesale_price) }}</el-descriptions-item>
        <el-descriptions-item label="建议零售价">{{ formatCurrency(detail.retail_price) }}</el-descriptions-item>
        <el-descriptions-item label="起订量 (MOQ)">{{ detail.min_order_qty || 1 }}</el-descriptions-item>
        <el-descriptions-item label="整箱规格">{{ detail.case_pack_qty || 1 }}</el-descriptions-item>
      </el-descriptions>
    </DsDetailDrawer>

    <!-- 新增 / 编辑商品弹窗 -->
    <el-dialog v-model="dialogVisible" :title="editingId ? '编辑商品' : '新增商品'" width="560px">
      <el-form :model="form" label-width="110px">
        <el-form-item label="SPU 编码"><el-input v-model="form.spu_code" /></el-form-item>
        <el-form-item label="商品名称"><el-input v-model="form.name" /></el-form-item>
        <el-form-item label="分类 ID"><el-input v-model="form.category_id" /></el-form-item>
        <el-form-item label="总部批发价"><el-input v-model="form.wholesale_price" /></el-form-item>
        <el-form-item label="建议零售价"><el-input v-model="form.retail_price" /></el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="submitting" @click="submitForm">确认提交</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { adminApi } from '@/api/admin'
import { exportRowsToExcel } from '@/utils/exportExcel'
import { formatCurrency, formatQty } from '@/utils/format'
import DsPageHeader from '@/components/DsPageHeader.vue'
import DsKpiCard from '@/components/DsKpiCard.vue'
import DsFilterBar from '@/components/DsFilterBar.vue'
import DsDataTable from '@/components/DsDataTable.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'
import DsDetailDrawer from '@/components/DsDetailDrawer.vue'

const filters = reactive({ keyword: '', category_id: '' as string | number, status: '' as string | number })
const page = ref(1)
const pageSize = ref(20)
const total = ref(0)
const loading = ref(false)
const onShelfCount = computed(() => rows.value.filter((r) => Number(r.status) === 1).length)
const offShelfCount = computed(() => rows.value.filter((r) => Number(r.status) !== 1).length)
const wholeCaseCount = computed(() => rows.value.filter((r) => Number(r.is_whole_case_only) === 1).length)
const categories = ref<Array<Record<string, unknown>>>([])
const rows = ref<Array<Record<string, unknown>>>([])
const selected = ref<Array<Record<string, unknown>>>([])

const drawerVisible = ref(false)
const detail = ref<Record<string, unknown>>({})

const dialogVisible = ref(false)
const editingId = ref(0)
const submitting = ref(false)
const form = reactive<Record<string, string>>({ spu_code: '', name: '', category_id: '', wholesale_price: '', retail_price: '' })

async function loadData() {
  loading.value = true
  try {
    const res = await adminApi.listProducts({
      keyword: filters.keyword || undefined,
      category_id: filters.category_id || undefined,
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

function onSearch() {
  page.value = 1
  loadData()
}

function onReset() {
  filters.keyword = ''
  filters.category_id = ''
  filters.status = ''
  onSearch()
}

async function openDetail(row: Record<string, unknown>) {
  drawerVisible.value = true
  detail.value = { ...row }
  const id = Number(row.id || 0)
  if (id) {
    const full = await adminApi.getProduct(id).catch(() => null)
    if (full) detail.value = { ...row, ...full }
  }
}

function openCreate() {
  editingId.value = 0
  Object.keys(form).forEach((k) => (form[k] = ''))
  dialogVisible.value = true
}

function openEdit(row: Record<string, unknown>) {
  editingId.value = Number(row.id || 0)
  form.spu_code = String(row.spu_code || '')
  form.name = String(row.name || '')
  form.category_id = String(row.category_id || '')
  form.wholesale_price = String(row.wholesale_price || '')
  form.retail_price = String(row.retail_price || '')
  dialogVisible.value = true
}

async function submitForm() {
  submitting.value = true
  try {
    if (editingId.value) await adminApi.updateProduct(editingId.value, { ...form })
    else await adminApi.createProduct({ ...form })
    ElMessage.success('商品已保存')
    dialogVisible.value = false
    loadData()
  } finally {
    submitting.value = false
  }
}

async function toggleStatus(row: Record<string, unknown>) {
  const id = Number(row.id || 0)
  const next = Number(row.status) === 1 ? 0 : 1
  await adminApi.toggleProductStatus(id, next)
  ElMessage.success(next === 1 ? '已上架' : '已下架')
  loadData()
}

function exportExcel() {
  const target = selected.value.length ? selected.value : rows.value
  exportRowsToExcel(
    'products',
    [
      { key: 'spu_code', label: 'SPU编码' },
      { key: 'name', label: '商品名称' },
      { key: 'wholesale_price', label: '总部批发价' },
      { key: 'retail_price', label: '建议零售价' },
      { key: 'status', label: '上架状态' }
    ],
    target
  )
}

onMounted(async () => {
  categories.value = await adminApi.listCategories().catch(() => [])
  loadData()
})
async function archiveProduct(row: Record<string, unknown>) {
  await ElMessageBox.confirm(`确认安全归档商品「${row.name || row.spu_code}」？归档后保留全部历史订单数据。`, '安全归档确认', { type: 'warning' })
  await adminApi.archiveProduct(Number(row.id))
  ElMessage.success('商品已安全归档')
  loadData()
}
</script>

<style scoped lang="scss">
.prod-cell {
  display: flex;
  align-items: center;
  gap: 10px;
}

.prod-thumb {
  width: 44px;
  height: 44px;
  border-radius: 8px;
  background: var(--ds-bg-subtle);
  flex-shrink: 0;
}

.prod-thumb.placeholder {
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 11px;
  color: var(--ds-text-muted);
  border: 1px solid var(--ds-border);
}

.cell-sub {
  font-size: 12px;
  color: var(--ds-text-muted);
}
.price-strong { font-weight: 700; color: var(--ds-primary); }
.price-muted { color: var(--ds-text-secondary); }
</style>
