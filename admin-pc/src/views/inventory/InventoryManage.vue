<template>
  <div>
    <DsPageHeader title="库存管理" subtitle="严格区分聚水潭 ERP 原始库存快照、商城可售库存与 15 分钟预占/已付锁定库存，支持安全库存预警与调账审计">
      <template #actions>
        <el-button v-perm="'inventory:sync'" type="warning" plain :loading="syncingErp" @click="triggerErpSync">触发 ERP 全量库存对账</el-button>
        <el-button v-perm="'inventory:adjust'" type="primary" @click="openCreate">手动调账</el-button>
        <el-button v-perm="'inventory:export'" type="success" plain @click="exportExcel">导出 Excel</el-button>
      </template>
    </DsPageHeader>

    <div class="kpi-grid-3">
      <DsKpiCard
        label="ERP 原始库存快照总量"
        :value="formatQty(erpRawTotal)"
        sub="来自聚水潭 OpenAPI 最近一次快照"
        tone="primary"
      />
      <DsKpiCard
        label="商城可售库存总量"
        :value="formatQty(availableTotal)"
        sub="扣除预占与锁定后对门店展示"
        tone="success"
      />
      <DsKpiCard
        label="商城预占 / 已付锁定"
        :value="`${formatQty(reservedTotal)} / ${formatQty(lockedTotal)}`"
        sub="15 分钟待付预占 + 已付待出库锁定"
        tone="warning"
      />
    </div>

    <div class="page-card">
      <el-tabs v-model="activeTab" @tab-change="onTabChange">
        <el-tab-pane label="商城实时分仓库存" name="mall">
          <DsFilterBar @search="onSearch" @reset="onReset">
            <el-input v-model="keyword" placeholder="SKU ID / 编码 / 商品名" clearable style="width: 220px" @keyup.enter="onSearch" />
            <el-select v-model="warehouseId" placeholder="全部仓库" clearable style="width: 160px">
              <el-option v-for="w in warehouses" :key="String(w.id)" :label="String(w.name || `仓库#${w.id}`)" :value="w.id" />
            </el-select>
            <el-select v-model="stockLevel" placeholder="库存健康度" clearable style="width: 150px">
              <el-option label="正常 (>安全库存)" value="NORMAL" />
              <el-option label="低库存预警" value="LOW" />
              <el-option label="已缺货 (0)" value="OOS" />
            </el-select>
          </DsFilterBar>

          <div v-if="selected.length > 0" class="batch-bar">
            <span class="batch-count">已勾选 <strong>{{ selected.length }}</strong> 条分仓库存</span>
            <div class="batch-actions">
              <el-button v-perm="'inventory:adjust'" size="small" type="primary" plain @click="batchSetSafety">批量设置安全库存</el-button>
              <el-button v-perm="'inventory:export'" size="small" plain @click="exportExcel">导出所选</el-button>
            </div>
          </div>

          <DsDataTable
            :data="filteredRows"
            :loading="loading"
            :page="page"
            :page-size="pageSize"
            :total="total"
            @update:page="(p) => { page = p; loadData() }"
            @update:page-size="(s) => { pageSize = s; page = 1; loadData() }"
            @selection-change="(s) => (selected = s as Array<Record<string, unknown>>)"
          >
            <el-table-column type="selection" width="46" />
            <el-table-column prop="warehouse_id" label="仓库 ID" width="95" />
            <el-table-column prop="sku_id" label="SKU ID" width="105" />
            <el-table-column label="商城可售库存" width="135" align="right">
              <template #default="{ row }">
                <span class="b2b-num" style="font-weight: 700">{{ formatQty(row.available_qty) }}</span>
              </template>
            </el-table-column>
            <el-table-column label="15分钟预占" width="125" align="right">
              <template #default="{ row }"><span class="b2b-num">{{ formatQty(row.reserved_qty) }}</span></template>
            </el-table-column>
            <el-table-column label="已付锁定" width="115" align="right">
              <template #default="{ row }"><span class="b2b-num">{{ formatQty(row.locked_qty) }}</span></template>
            </el-table-column>
            <el-table-column label="安全库存" width="105" align="right">
              <template #default="{ row }"><span class="b2b-num">{{ formatQty(row.safety_stock ?? 20) }}</span></template>
            </el-table-column>
            <el-table-column label="库存状态" width="120">
              <template #default="{ row }">
                <DsStatusTag
                  :label="Number(row.available_qty || 0) <= 0 ? '缺货' : Number(row.available_qty || 0) <= Number(row.safety_stock ?? 20) ? '低库存预警' : '库存充足'"
                  :tone="Number(row.available_qty || 0) <= 0 ? 'error' : Number(row.available_qty || 0) <= Number(row.safety_stock ?? 20) ? 'warning' : 'success'"
                />
              </template>
            </el-table-column>
            <el-table-column label="更新时间" min-width="165">
              <template #default="{ row }">{{ formatDateTime(String(row.updated_at || '')) }}</template>
            </el-table-column>
            <el-table-column label="操作" width="210" fixed="right">
              <template #default="{ row }">
                <el-button link type="primary" @click="openDetail(row)">详情</el-button>
                <el-button v-perm="'inventory:adjust'" link type="primary" @click="openAdjustFor(row)">调账</el-button>
                <el-button v-perm="'inventory:adjust'" link type="warning" @click="openSafetyFor(row)">安全阈值</el-button>
              </template>
            </el-table-column>
          </DsDataTable>
        </el-tab-pane>

        <el-tab-pane label="聚水潭 ERP 原始库存快照" name="erp">
          <DsDataTable :data="erpSnapshots" :loading="erpLoading" :show-pagination="false">
            <el-table-column prop="warehouse_id" label="商城仓 ID" width="110" />
            <el-table-column prop="sku_id" label="SKU ID" width="110" />
            <el-table-column prop="erp_sku_id" label="聚水潭 SKU" min-width="140" />
            <el-table-column prop="qty" label="ERP 实际库存" width="130" align="right" />
            <el-table-column prop="order_lock" label="ERP 订单锁" width="120" align="right" />
            <el-table-column prop="calc_available_qty" label="公式可售数" width="130" align="right" />
            <el-table-column prop="synced_at" label="快照同步时间" min-width="170" />
          </DsDataTable>
        </el-tab-pane>

        <el-tab-pane label="库存变动流水" name="logs">
          <DsDataTable :data="stockLogs" :loading="logsLoading" :show-pagination="false">
            <el-table-column prop="warehouse_id" label="仓库 ID" width="100" />
            <el-table-column prop="sku_id" label="SKU ID" width="110" />
            <el-table-column prop="change_type" label="变动类型" width="140" />
            <el-table-column prop="delta_qty" label="变动数量" width="110" align="right" />
            <el-table-column prop="remark" label="备注原因" min-width="200" />
            <el-table-column prop="created_at" label="时间" width="170" />
          </DsDataTable>
        </el-tab-pane>
      </el-tabs>
    </div>

    <!-- 库存详情与单 SKU 变动日志抽屉 -->
    <DsDetailDrawer v-model="detailVisible" :title="`分仓库存详情 · 仓#${detailRow.warehouse_id || ''} / SKU#${detailRow.sku_id || ''}`" size="680px">
      <el-descriptions :column="2" border size="small" style="margin-bottom: 16px">
        <el-descriptions-item label="仓库 ID">{{ detailRow.warehouse_id }}</el-descriptions-item>
        <el-descriptions-item label="SKU ID">{{ detailRow.sku_id }}</el-descriptions-item>
        <el-descriptions-item label="商城可售库存"><strong class="b2b-num">{{ formatQty(detailRow.available_qty) }}</strong></el-descriptions-item>
        <el-descriptions-item label="安全库存阈值"><span class="b2b-num">{{ formatQty(detailRow.safety_stock ?? 20) }}</span></el-descriptions-item>
        <el-descriptions-item label="15 分钟预占"><span class="b2b-num">{{ formatQty(detailRow.reserved_qty) }}</span></el-descriptions-item>
        <el-descriptions-item label="已付待出库锁定"><span class="b2b-num">{{ formatQty(detailRow.locked_qty) }}</span></el-descriptions-item>
      </el-descriptions>

      <h4 class="drawer-sub-title">该 SKU 近期库存变动日志</h4>
      <el-table :data="detailSkuLogs" border size="small" empty-text="暂无变动流水">
        <el-table-column prop="change_type" label="变动类型" width="130" />
        <el-table-column prop="delta_qty" label="变动数" width="90" align="right" />
        <el-table-column prop="remark" label="备注说明" min-width="180" />
        <el-table-column prop="created_at" label="时间" width="160" />
      </el-table>

      <template #footer>
        <el-button @click="detailVisible = false">关闭</el-button>
        <el-button v-perm="'inventory:adjust'" type="primary" @click="() => { detailVisible = false; openAdjustFor(detailRow) }">立即调账</el-button>
      </template>
    </DsDetailDrawer>

    <!-- 手动调账弹窗 -->
    <el-dialog v-model="dialogVisible" title="分仓库存手动调账" width="520px">
      <el-form :model="form" label-width="120px">
        <el-form-item label="仓库 ID" required><el-input v-model="form.warehouse_id" placeholder="请输入仓库 ID" /></el-form-item>
        <el-form-item label="SKU ID" required><el-input v-model="form.sku_id" placeholder="请输入 SKU ID" /></el-form-item>
        <el-form-item label="增减数量 (+/-)" required><el-input v-model="form.delta_qty" placeholder="正数入库，负数扣减" /></el-form-item>
        <el-form-item label="调整原因" required><el-input v-model="form.remark" placeholder="请输入盘点或调拨说明" /></el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="submitting" @click="submitForm">确认提交</el-button>
      </template>
    </el-dialog>

    <!-- 安全库存阈值设置弹窗 -->
    <el-dialog v-model="safetyVisible" title="设置安全库存预警阈值" width="440px">
      <el-form :model="safetyForm" label-width="110px">
        <el-form-item label="目标范围">
          <span>{{ safetyBatch ? `已勾选 ${selected.length} 条分仓库存` : `仓#${safetyForm.warehouse_id} / SKU#${safetyForm.sku_id}` }}</span>
        </el-form-item>
        <el-form-item label="安全库存阈值" required>
          <el-input-number v-model="safetyForm.safety_stock" :min="0" :max="999999" style="width: 100%" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="safetyVisible = false">取消</el-button>
        <el-button type="primary" :loading="savingSafety" @click="submitSafety">确认保存</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { adminApi } from '@/api/admin'
import { exportRowsToExcel } from '@/utils/exportExcel'
import { formatDateTime, formatQty } from '@/utils/format'
import DsPageHeader from '@/components/DsPageHeader.vue'
import DsKpiCard from '@/components/DsKpiCard.vue'
import DsFilterBar from '@/components/DsFilterBar.vue'
import DsDataTable from '@/components/DsDataTable.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'
import DsDetailDrawer from '@/components/DsDetailDrawer.vue'

const activeTab = ref('mall')
const keyword = ref('')
const warehouseId = ref<unknown>('')
const stockLevel = ref('')
const page = ref(1)
const pageSize = ref(20)
const total = ref(0)
const loading = ref(false)
const syncingErp = ref(false)
const erpLoading = ref(false)
const logsLoading = ref(false)

const warehouses = ref<Array<Record<string, unknown>>>([])
const rows = ref<Array<Record<string, unknown>>>([])
const erpSnapshots = ref<Array<Record<string, unknown>>>([])
const stockLogs = ref<Array<Record<string, unknown>>>([])
const selected = ref<Array<Record<string, unknown>>>([])

const detailVisible = ref(false)
const detailRow = ref<Record<string, unknown>>({})
const detailSkuLogs = ref<Array<Record<string, unknown>>>([])

const dialogVisible = ref(false)
const submitting = ref(false)
const form = reactive<Record<string, string>>({ warehouse_id: '', sku_id: '', delta_qty: '', remark: '' })

const safetyVisible = ref(false)
const safetyBatch = ref(false)
const savingSafety = ref(false)
const safetyForm = reactive({ warehouse_id: 0, sku_id: 0, safety_stock: 20 })

const erpRawTotal = computed(() => erpSnapshots.value.reduce((s, r) => s + Number(r.qty || 0), 0))
const availableTotal = computed(() => rows.value.reduce((s, r) => s + Number(r.available_qty || 0), 0))
const reservedTotal = computed(() => rows.value.reduce((s, r) => s + Number(r.reserved_qty || 0), 0))
const lockedTotal = computed(() => rows.value.reduce((s, r) => s + Number(r.locked_qty || 0), 0))

const filteredRows = computed(() => {
  if (!stockLevel.value) return rows.value
  return rows.value.filter((r) => {
    const qty = Number(r.available_qty || 0)
    const safe = Number(r.safety_stock ?? 20)
    if (stockLevel.value === 'OOS') return qty <= 0
    if (stockLevel.value === 'LOW') return qty > 0 && qty <= safe
    return qty > safe
  })
})

async function loadData() {
  loading.value = true
  try {
    const res = await adminApi.listStocks({
      keyword: keyword.value || undefined,
      warehouse_id: warehouseId.value || undefined,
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

async function loadErpSnapshots() {
  erpLoading.value = true
  try {
    const res = await adminApi.erpInventorySnapshots({ page: 1, page_size: 50 })
    erpSnapshots.value = res?.list || []
  } finally {
    erpLoading.value = false
  }
}

async function loadStockLogs() {
  logsLoading.value = true
  try {
    const res = await adminApi.listStockLogs({ page: 1, page_size: 50 })
    stockLogs.value = res?.list || []
  } finally {
    logsLoading.value = false
  }
}

function onTabChange(tab: string | number) {
  if (tab === 'erp' && erpSnapshots.value.length === 0) loadErpSnapshots()
  if (tab === 'logs' && stockLogs.value.length === 0) loadStockLogs()
}

function onSearch() { page.value = 1; loadData() }
function onReset() { keyword.value = ''; warehouseId.value = ''; stockLevel.value = ''; onSearch() }

async function openDetail(row: Record<string, unknown>) {
  detailRow.value = { ...row }
  detailVisible.value = true
  const res = await adminApi.listStockLogs({ warehouse_id: row.warehouse_id, sku_id: row.sku_id, page: 1, page_size: 20 }).catch(() => ({ list: [] }))
  detailSkuLogs.value = (res as any)?.list || []
}

function openCreate() {
  Object.keys(form).forEach((k) => (form[k] = ''))
  dialogVisible.value = true
}

function openAdjustFor(row: Record<string, unknown>) {
  form.warehouse_id = String(row.warehouse_id || '')
  form.sku_id = String(row.sku_id || '')
  form.delta_qty = ''
  form.remark = ''
  dialogVisible.value = true
}

function openSafetyFor(row: Record<string, unknown>) {
  safetyBatch.value = false
  safetyForm.warehouse_id = Number(row.warehouse_id || 0)
  safetyForm.sku_id = Number(row.sku_id || 0)
  safetyForm.safety_stock = Number(row.safety_stock ?? 20)
  safetyVisible.value = true
}

function batchSetSafety() {
  if (!selected.value.length) return
  safetyBatch.value = true
  safetyForm.safety_stock = 20
  safetyVisible.value = true
}

async function submitSafety() {
  savingSafety.value = true
  try {
    if (safetyBatch.value) {
      for (const r of selected.value) {
        await adminApi.updateSafetyStock({
          warehouse_id: Number(r.warehouse_id),
          sku_id: Number(r.sku_id),
          safety_stock: safetyForm.safety_stock
        })
      }
      ElMessage.success(`已批量更新 ${selected.value.length} 条安全库存阈值`)
      selected.value = []
    } else {
      await adminApi.updateSafetyStock({ ...safetyForm })
      ElMessage.success('安全库存预警阈值已更新')
    }
    safetyVisible.value = false
    loadData()
  } finally {
    savingSafety.value = false
  }
}

async function submitForm() {
  if (!form.warehouse_id || !form.sku_id || !form.delta_qty) {
    return ElMessage.warning('请填写仓库 ID、SKU ID 和变动数量')
  }
  submitting.value = true
  try {
    await adminApi.adjustStock({
      warehouse_id: Number(form.warehouse_id),
      sku_id: Number(form.sku_id),
      delta_qty: Number(form.delta_qty),
      remark: form.remark
    })
    ElMessage.success('库存调账已生效')
    dialogVisible.value = false
    loadData()
  } finally {
    submitting.value = false
  }
}

async function triggerErpSync() {
  await ElMessageBox.confirm('确认触发聚水潭 ERP 分仓全量库存对账？对账过程将严格保留商城预占与锁定桶，不会覆盖锁库数据。', '库存对账确认', { type: 'warning' })
  syncingErp.value = true
  try {
    await adminApi.erpTriggerInvSync(Number(warehouseId.value || 1))
    ElMessage.success('已触发分仓全量库存对账')
    await Promise.all([loadData(), loadErpSnapshots()])
  } finally {
    syncingErp.value = false
  }
}

function exportExcel() {
  const target = selected.value.length ? selected.value : rows.value
  exportRowsToExcel(
    'warehouse_stocks',
    [
      { key: 'warehouse_id', label: '仓库ID' },
      { key: 'sku_id', label: 'SKU ID' },
      { key: 'available_qty', label: '可用库存' },
      { key: 'reserved_qty', label: '15分钟预占' },
      { key: 'locked_qty', label: '已付锁定' },
      { key: 'safety_stock', label: '安全库存' },
      { key: 'updated_at', label: '更新时间' }
    ],
    target
  )
}

onMounted(async () => {
  warehouses.value = await adminApi.listWarehouses().catch(() => [])
  await Promise.all([loadData(), loadErpSnapshots()])
})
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
