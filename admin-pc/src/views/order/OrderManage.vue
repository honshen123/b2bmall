<template>
  <div>
    <DsPageHeader title="订单管理" subtitle="全渠道门店订货单检索、ERP 推单状态追踪、多包裹出库回传、未付订单安全取消与操作审计">
      <template #actions>
        <el-button v-perm="'order:export'" type="success" plain @click="exportExcel">导出 Excel</el-button>
        <el-button type="primary" plain @click="loadData">刷新列表</el-button>
      </template>
    </DsPageHeader>

    <div class="kpi-grid-4">
      <DsKpiCard icon="cart" label="当前列表订单数" :value="formatQty(total)" sub="符合当前筛选条件" />
      <DsKpiCard icon="yen" label="本页实付总额" :value="formatCurrency(pageAmount)" tone="primary" featured status-text="实付" sub="含协议价与整箱单" />
      <DsKpiCard icon="wallet" label="待付款 / 待出库" :value="`${pendingPayCount} / ${pendingShipCount}`" tone="warning" sub="15分钟库存预占与待发货" />
      <DsKpiCard icon="alert" label="ERP 同步异常" :value="erpFailCount" :tone="erpFailCount > 0 ? 'error' : 'success'" :soft-bg="erpFailCount > 0" :status-text="erpFailCount > 0 ? '告警' : '正常'" sub="失败或需人工介入订单" />
    </div>

    <div class="page-card">
      <DsFilterBar @search="onSearch" @reset="onReset">
        <el-input v-model="filters.keyword" placeholder="订单编号 / ERP 单号" clearable style="width: 190px" @keyup.enter="onSearch" />
        <el-input v-model="filters.store_id" placeholder="门店 ID / 编码" clearable style="width: 140px" @keyup.enter="onSearch" />
        <el-select v-model="filters.pay_status" placeholder="支付状态" clearable style="width: 128px">
          <el-option label="待支付" value="UNPAID" />
          <el-option label="已支付" value="PAID" />
          <el-option label="已退款" value="REFUNDED" />
        </el-select>
        <el-select v-model="filters.order_status" placeholder="订单状态" clearable style="width: 136px">
          <el-option label="待付款" value="PENDING_PAY" />
          <el-option label="待出库" value="PAID_PENDING_SHIP" />
          <el-option label="部分发货" value="PARTIAL_SHIPPED" />
          <el-option label="已发货" value="SHIPPED" />
          <el-option label="已完成" value="COMPLETED" />
          <el-option label="已取消" value="CANCELLED" />
        </el-select>
        <template #more>
          <el-select v-model="filters.erp_sync_status" placeholder="ERP 同步状态" clearable style="width: 150px">
            <el-option label="成功" value="SUCCESS" />
            <el-option label="处理中" value="RUNNING" />
            <el-option label="等待重试" value="PENDING" />
            <el-option label="失败" value="FAILED" />
          </el-select>
          <el-select v-model="filters.ship_status" placeholder="发货状态" clearable style="width: 136px">
            <el-option label="未发货" value="UNSHIPPED" />
            <el-option label="部分发货" value="PARTIAL" />
            <el-option label="全部发货" value="SHIPPED" />
            <el-option label="已取消" value="CANCELLED" />
          </el-select>
          <el-date-picker
            v-model="filters.dateRange"
            type="daterange"
            value-format="YYYY-MM-DD"
            range-separator="至"
            start-placeholder="下单开始"
            end-placeholder="下单结束"
            style="width: 240px"
          />
        </template>
      </DsFilterBar>

      <!-- 批量操作栏 -->
      <div v-if="selected.length > 0" class="batch-bar">
        <span class="batch-count">已勾选 <strong>{{ selected.length }}</strong> 笔订单</span>
        <div class="batch-actions">
          <el-button v-perm="'erp:orders'" size="small" type="warning" plain @click="batchPushErp">批量补推失败 ERP 订单</el-button>
          <el-button v-perm="'order:export'" size="small" plain @click="exportExcel">导出所选订单</el-button>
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
        <el-table-column prop="order_no" label="订单编号" min-width="175">
          <template #default="{ row }">
            <el-button link type="primary" class="b2b-num" @click="openDetail(row)">{{ row.order_no }}</el-button>
          </template>
        </el-table-column>
        <el-table-column label="门店" min-width="140">
          <template #default="{ row }">
            <div>{{ row.store_name || `门店 #${row.store_id}` }}</div>
            <div class="cell-sub">ID: {{ row.store_id }}</div>
          </template>
        </el-table-column>
        <el-table-column label="实付金额" min-width="120" align="right">
          <template #default="{ row }">
            <span class="b2b-num price-cell">{{ formatCurrency(row.payable_amount) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="订单状态" min-width="115">
          <template #default="{ row }">
            <DsStatusTag :status="String(row.order_status || '')" group="order" />
          </template>
        </el-table-column>
        <el-table-column label="ERP 同步状态" min-width="120">
          <template #default="{ row }">
            <DsStatusTag :status="String(row.erp_sync_status || 'PENDING')" group="erp" />
          </template>
        </el-table-column>
        <el-table-column prop="dispatch_batch_date" label="截单批次" width="110" />
        <el-table-column prop="erp_order_id" label="ERP 内部单号" min-width="140" />
        <el-table-column label="下单时间" width="160">
          <template #default="{ row }">
            <span class="b2b-num">{{ formatDateTime(String(row.created_at || '')) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="220" fixed="right">
          <template #default="{ row }">
            <el-button link type="primary" @click="openDetail(row)">详情</el-button>
            <el-button
              v-if="canShip(row)"
              v-perm="'order:ship'"
              link
              type="primary"
              @click="openShipDialog(row)"
            >
              发货
            </el-button>
            <el-button
              v-if="canPushErp(row)"
              v-perm="'erp:orders'"
              link
              type="warning"
              @click="pushErpOrder(row)"
            >
              补推ERP
            </el-button>
            <el-button
              v-if="canCancel(row)"
              v-perm="'order:cancel'"
              link
              type="danger"
              @click="cancelUnpaidOrder(row)"
            >
              取消
            </el-button>
          </template>
        </el-table-column>
      </DsDataTable>
    </div>

    <!-- 订单完整详情抽屉（含操作日志与备注） -->
    <DsDetailDrawer v-model="drawerVisible" :title="`订单详情 · ${detailOrder.order_no || ''}`" size="820px">
      <div v-loading="detailLoading">
        <div class="drawer-section">
          <h4 class="drawer-section-title">1. 订单基本信息与门店信息</h4>
          <el-descriptions :column="2" border size="small">
            <el-descriptions-item label="订单编号">{{ detailOrder.order_no || '-' }}</el-descriptions-item>
            <el-descriptions-item label="订单状态">
              <DsStatusTag :status="String(detailOrder.order_status || '')" group="order" />
            </el-descriptions-item>
            <el-descriptions-item label="门店名称 / ID">
              {{ detailOrder.store_name || '-' }} (#{{ detailOrder.store_id || '-' }})
            </el-descriptions-item>
            <el-descriptions-item label="截单批次">{{ detailOrder.dispatch_batch_date || '-' }}</el-descriptions-item>
            <el-descriptions-item label="收货人 / 电话">
              {{ detailOrder.receiver_name || '-' }} {{ detailOrder.receiver_mobile || '' }}
            </el-descriptions-item>
            <el-descriptions-item label="收货地址">{{ detailOrder.receiver_address || '-' }}</el-descriptions-item>
          </el-descriptions>
        </div>

        <div class="drawer-section">
          <h4 class="drawer-section-title">2. 商品明细</h4>
          <el-table :data="detailItems" border size="small" empty-text="暂无商品明细">
            <el-table-column prop="product_name" label="商品名称" min-width="180" />
            <el-table-column prop="sku_name" label="规格 / SKU" min-width="130" />
            <el-table-column label="单价" width="100" align="right">
              <template #default="{ row }">{{ formatCurrency(row.unit_price) }}</template>
            </el-table-column>
            <el-table-column prop="qty" label="数量" width="80" align="right" />
            <el-table-column label="小计" width="110" align="right">
              <template #default="{ row }">{{ formatCurrency(Number(row.unit_price || 0) * Number(row.qty || 0)) }}</template>
            </el-table-column>
          </el-table>
        </div>

        <div class="drawer-section">
          <h4 class="drawer-section-title">3. 金额明细与支付记录</h4>
          <el-descriptions :column="3" border size="small">
            <el-descriptions-item label="商品总额">{{ formatCurrency(detailOrder.goods_amount ?? detailOrder.payable_amount) }}</el-descriptions-item>
            <el-descriptions-item label="运费">{{ formatCurrency(detailOrder.freight_amount ?? 0) }}</el-descriptions-item>
            <el-descriptions-item label="实付金额">
              <strong class="b2b-num">{{ formatCurrency(detailOrder.payable_amount) }}</strong>
            </el-descriptions-item>
            <el-descriptions-item label="支付方式">{{ detailOrder.pay_channel || '微信支付 / 代付' }}</el-descriptions-item>
            <el-descriptions-item label="支付状态">{{ detailOrder.pay_status || '-' }}</el-descriptions-item>
            <el-descriptions-item label="支付时间">{{ formatDateTime(String(detailOrder.paid_at || '')) }}</el-descriptions-item>
          </el-descriptions>
        </div>

        <div class="drawer-section">
          <h4 class="drawer-section-title">4. ERP 同步与仓库多包裹出库记录</h4>
          <el-descriptions :column="2" border size="small" style="margin-bottom: 12px">
            <el-descriptions-item label="ERP 内部单号">{{ detailOrder.erp_order_id || '尚未生成' }}</el-descriptions-item>
            <el-descriptions-item label="ERP 同步状态">
              <DsStatusTag :status="String(detailOrder.erp_sync_status || 'PENDING')" group="erp" />
            </el-descriptions-item>
          </el-descriptions>

          <el-table :data="detailPackages" border size="small" empty-text="暂无出库包裹记录">
            <el-table-column prop="warehouse_name" label="发货仓库" min-width="120" />
            <el-table-column prop="carrier_name" label="物流公司" width="120" />
            <el-table-column prop="tracking_no" label="运单号" min-width="170" />
            <el-table-column prop="package_status" label="包裹状态" width="110" />
            <el-table-column prop="shipped_at" label="发货时间" width="160" />
          </el-table>
        </div>

        <div class="drawer-section">
          <h4 class="drawer-section-title">5. 总部内部备注</h4>
          <div style="display: flex; gap: 10px">
            <el-input v-model="remarkInput" placeholder="输入或更新总部备注" />
            <el-button v-perm="'order:remark'" type="primary" :loading="savingRemark" @click="saveRemark">保存备注</el-button>
          </div>
        </div>

        <div class="drawer-section">
          <h4 class="drawer-section-title">6. 订单操作审计日志</h4>
          <el-table :data="detailLogs" border size="small" empty-text="暂无订单操作日志">
            <el-table-column prop="action" label="动作" width="130" />
            <el-table-column prop="operator_name" label="操作人" width="100" />
            <el-table-column prop="path" label="接口路径" min-width="190" />
            <el-table-column prop="created_at" label="操作时间" width="160" />
          </el-table>
        </div>
      </div>

      <template #footer>
        <el-button @click="drawerVisible = false">关闭</el-button>
        <el-button v-if="canCancel(detailOrder)" v-perm="'order:cancel'" type="danger" plain @click="cancelUnpaidOrder(detailOrder)">取消待付订单</el-button>
        <el-button v-if="canPushErp(detailOrder)" v-perm="'erp:orders'" type="warning" plain @click="pushErpOrder(detailOrder)">手动补推 ERP</el-button>
        <el-button v-if="canShip(detailOrder)" v-perm="'order:ship'" type="primary" @click="openShipDialog(detailOrder)">手动录入发货包裹</el-button>
      </template>
    </DsDetailDrawer>

    <!-- 手动录入发货包裹弹窗 -->
    <el-dialog v-model="shipDialogVisible" title="手动录入仓库发货包裹" width="520px">
      <el-form :model="shipForm" label-width="110px">
        <el-form-item label="物流公司编码" required><el-input v-model="shipForm.carrier_code" placeholder="如 SF / ZTO / YTO" /></el-form-item>
        <el-form-item label="物流公司名称" required><el-input v-model="shipForm.carrier_name" placeholder="如 顺丰速运" /></el-form-item>
        <el-form-item label="快递运单号" required><el-input v-model="shipForm.tracking_no" placeholder="请输入运单号" /></el-form-item>
        <el-form-item label="发货仓库 ID"><el-input v-model="shipForm.warehouse_id" placeholder="默认 1" /></el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="shipDialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="shipping" @click="submitShip">确认发货</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { adminApi } from '@/api/admin'
import { exportRowsToExcel } from '@/utils/exportExcel'
import { formatCurrency, formatDateTime, formatQty } from '@/utils/format'
import DsPageHeader from '@/components/DsPageHeader.vue'
import DsKpiCard from '@/components/DsKpiCard.vue'
import DsFilterBar from '@/components/DsFilterBar.vue'
import DsDataTable from '@/components/DsDataTable.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'
import DsDetailDrawer from '@/components/DsDetailDrawer.vue'

const filters = reactive({
  keyword: '',
  store_id: '',
  pay_status: '',
  order_status: '',
  erp_sync_status: '',
  ship_status: '',
  dateRange: [] as string[]
})

const page = ref(1)
const pageSize = ref(20)
const total = ref(0)
const loading = ref(false)
const rows = ref<Array<Record<string, unknown>>>([])
const selected = ref<Array<Record<string, unknown>>>([])

const drawerVisible = ref(false)
const detailLoading = ref(false)
const detailOrder = ref<Record<string, unknown>>({})
const detailItems = ref<Array<Record<string, unknown>>>([])
const detailPackages = ref<Array<Record<string, unknown>>>([])
const detailLogs = ref<Array<Record<string, unknown>>>([])
const remarkInput = ref('')
const savingRemark = ref(false)

const shipDialogVisible = ref(false)
const shipTargetId = ref(0)
const shipping = ref(false)
const shipForm = reactive({ carrier_code: 'SF', carrier_name: '顺丰速运', tracking_no: '', warehouse_id: '1' })

const pageAmount = computed(() => rows.value.reduce((sum, r) => sum + Number(r.payable_amount || 0), 0))
const pendingPayCount = computed(() => rows.value.filter((r) => r.order_status === 'PENDING_PAY').length)
const pendingShipCount = computed(() => rows.value.filter((r) => ['PAID_PENDING_SHIP', 'PENDING_SHIP'].includes(String(r.order_status || r.status || ''))).length)
const erpFailCount = computed(() =>
  rows.value.filter((r) => ['FAILED', 'MANUAL_INTERVENE', 'AUTH_ERROR'].includes(String(r.erp_sync_status || ''))).length
)

// 业务状态驱动按钮控制
function canShip(row: Record<string, unknown>): boolean {
  return ['PAID_PENDING_SHIP', 'PENDING_SHIP', 'PARTIAL_SHIPPED'].includes(String(row.order_status || row.status || ''))
}
function canCancel(row: Record<string, unknown>): boolean {
  return String(row.order_status || '') === 'PENDING_PAY'
}
function canPushErp(row: Record<string, unknown>): boolean {
  const st = String(row.order_status || '')
  const erp = String(row.erp_sync_status || '')
  return !['PENDING_PAY', 'CANCELLED'].includes(st) && ['FAILED', 'PENDING', 'MANUAL_INTERVENE', 'AUTH_ERROR'].includes(erp)
}

async function loadData() {
  loading.value = true
  try {
    const res = await adminApi.listOrders({
      keyword: filters.keyword || undefined,
      store_id: filters.store_id || undefined,
      pay_status: filters.pay_status || undefined,
      order_status: filters.order_status || undefined,
      erp_sync_status: filters.erp_sync_status || undefined,
      ship_status: filters.ship_status || undefined,
      start_date: filters.dateRange?.[0] || undefined,
      end_date: filters.dateRange?.[1] || undefined,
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
function onReset() {
  filters.keyword = ''; filters.store_id = ''; filters.pay_status = ''; filters.order_status = ''
  filters.erp_sync_status = ''; filters.ship_status = ''; filters.dateRange = []
  onSearch()
}

async function openDetail(row: Record<string, unknown>) {
  const id = Number(row.id || 0)
  drawerVisible.value = true
  detailOrder.value = { ...row }
  remarkInput.value = String(row.admin_remark || row.remark || '')
  detailItems.value = []
  detailPackages.value = []
  detailLogs.value = []
  if (!id) return
  detailLoading.value = true
  try {
    const [orderRes, shipRes, logRes] = await Promise.all([
      adminApi.getOrder(id),
      adminApi.orderShipments(id).catch(() => ({})),
      adminApi.listOperationLogs({ module: 'order', page: 1, page_size: 10 }).catch(() => ({ list: [] }))
    ])
    detailOrder.value = { ...row, ...(orderRes || {}) }
    remarkInput.value = String(detailOrder.value.admin_remark || detailOrder.value.remark || '')
    detailItems.value = (detailOrder.value.items as Array<Record<string, unknown>>) || []
    detailPackages.value = ((shipRes as Record<string, unknown>)?.packages as Array<Record<string, unknown>>) || []
    detailLogs.value = (logRes as any)?.list || []
  } finally {
    detailLoading.value = false
  }
}

async function saveRemark() {
  const id = Number(detailOrder.value.id || 0)
  if (!id) return
  savingRemark.value = true
  try {
    await adminApi.updateOrderRemark(id, remarkInput.value.trim())
    ElMessage.success('备注已更新')
    detailOrder.value.admin_remark = remarkInput.value.trim()
  } finally {
    savingRemark.value = false
  }
}

function openShipDialog(row: Record<string, unknown>) {
  shipTargetId.value = Number(row.id || 0)
  shipForm.tracking_no = ''
  shipDialogVisible.value = true
}

async function submitShip() {
  if (!shipTargetId.value || !shipForm.tracking_no.trim()) {
    return ElMessage.warning('请填写运单号')
  }
  shipping.value = true
  try {
    await adminApi.manualShipOrder(shipTargetId.value, {
      carrier_code: shipForm.carrier_code,
      carrier_name: shipForm.carrier_name,
      tracking_no: shipForm.tracking_no.trim(),
      warehouse_id: Number(shipForm.warehouse_id || 1)
    })
    ElMessage.success('发货包裹已录入')
    shipDialogVisible.value = false
    loadData()
  } finally {
    shipping.value = false
  }
}

async function pushErpOrder(row: Record<string, unknown>) {
  const id = Number(row.id || 0)
  await ElMessageBox.confirm(`确认手动将订单「${row.order_no}」重新推送至聚水潭 ERP？`, '补推 ERP 确认', { type: 'warning' })
  await adminApi.manualPushOrderErp(id)
  ElMessage.success('已触发 ERP 补推任务')
  loadData()
}

async function batchPushErp() {
  const targets = selected.value.filter(canPushErp)
  if (!targets.length) {
    return ElMessage.warning('勾选的订单中没有可补推 ERP 的失败/待推订单')
  }
  await ElMessageBox.confirm(`确认批量补推 ${targets.length} 笔待同步/失败订单至聚水潭 ERP？`, '批量补推确认', { type: 'warning' })
  for (const row of targets) {
    await adminApi.manualPushOrderErp(Number(row.id))
  }
  ElMessage.success(`已完成 ${targets.length} 笔订单 ERP 补推`)
  selected.value = []
  loadData()
}

async function cancelUnpaidOrder(row: Record<string, unknown>) {
  const id = Number(row.id || 0)
  const { value } = await ElMessageBox.prompt(
    `仅待付款订单允许取消并释放 15 分钟预占库存（严禁删除历史记录）。请输入取消原因：`,
    `取消待付订单 · ${row.order_no}`,
    { confirmButtonText: '确认取消订单', cancelButtonText: '返回', inputPlaceholder: '如：门店协商撤单' }
  )
  await adminApi.cancelOrder(id, value || '总部人工取消未支付订单')
  ElMessage.success('待付款订单已安全取消并释放库存')
  drawerVisible.value = false
  loadData()
}

function exportExcel() {
  const target = selected.value.length ? selected.value : rows.value
  exportRowsToExcel(
    'orders',
    [
      { key: 'order_no', label: '订单编号' },
      { key: 'store_id', label: '门店ID' },
      { key: 'payable_amount', label: '实付金额' },
      { key: 'order_status', label: '订单状态' },
      { key: 'erp_sync_status', label: 'ERP状态' },
      { key: 'dispatch_batch_date', label: '配货批次' },
      { key: 'erp_order_id', label: 'ERP单号' },
      { key: 'created_at', label: '下单时间' }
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
.cell-sub { font-size: 12px; color: var(--ds-text-muted); }
.price-cell { font-weight: 600; color: var(--ds-text-primary); }
</style>
