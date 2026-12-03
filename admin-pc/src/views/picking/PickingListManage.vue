<template>
  <div>
    <DsPageHeader title="配货清单工作台" subtitle="追踪总部 H5 发布的门店配货清单、门店确认状态、缺货重确认与转单支付进度">
      <template #actions>
        <el-button type="success" plain @click="exportExcel">导出 Excel</el-button>
        <el-button type="primary" plain @click="loadData">刷新</el-button>
      </template>
    </DsPageHeader>

    <div class="kpi-grid-4">
      <DsKpiCard icon="box" label="配货清单总数" :value="formatQty(total)" sub="总部协同发起的配货记录" />
      <DsKpiCard icon="alert" label="待门店确认 / 待付款" :value="pendingCount" tone="warning" :soft-bg="pendingCount > 0" :status-text="pendingCount > 0 ? '待确认' : '已清零'" sub="等待店长在小程序确认或支付" />
      <DsKpiCard icon="check" label="已付款 / 已转正式订单" :value="convertedCount" tone="success" sub="已进入仓库与 ERP 履约" />
      <DsKpiCard icon="yen" label="本页配货总额" :value="formatCurrency(pageTotalAmount)" tone="primary" featured status-text="协议价" sub="按门店协议价实时汇总" />
    </div>

    <div class="picking-lifecycle">
      <span class="lc-step active">1. 总部 H5 配货编辑</span>
      <span class="lc-sep">›</span>
      <span class="lc-step">2. 门店小程序确认 / 缺货重确认</span>
      <span class="lc-sep">›</span>
      <span class="lc-step">3. 门店支付转正式 ERP 订单</span>
    </div>

    <div class="page-card">
      <DsFilterBar @search="onSearch" @reset="onReset">
        <el-input v-model="keyword" placeholder="配货单号 / 关联订单号" clearable style="width: 220px" @keyup.enter="onSearch" />
        <el-input v-model="storeId" placeholder="门店 ID" clearable style="width: 130px" @keyup.enter="onSearch" />
        <el-select v-model="statusFilter" placeholder="配货状态" clearable style="width: 150px">
          <el-option label="待付款" value="PENDING_PAY" />
          <el-option label="待出库" value="PAID_PENDING_SHIP" />
          <el-option label="已发货" value="SHIPPED" />
          <el-option label="已完成" value="COMPLETED" />
          <el-option label="已取消" value="CANCELLED" />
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
        <el-table-column prop="order_no" label="配货单 / 关联订单号" min-width="180">
          <template #default="{ row }">
            <el-button link type="primary" class="b2b-num" @click="openDetail(row)">{{ row.order_no }}</el-button>
          </template>
        </el-table-column>
        <el-table-column label="门店信息" min-width="140">
          <template #default="{ row }">{{ row.store_name || `门店 #${row.store_id}` }}</template>
        </el-table-column>
        <el-table-column label="商品件数" width="95" align="right">
          <template #default="{ row }"><span class="b2b-num">{{ row.total_qty ?? row.items_count ?? '-' }}</span></template>
        </el-table-column>
        <el-table-column label="配货金额" min-width="125" align="right">
          <template #default="{ row }">
            <span class="b2b-num" style="font-weight: 600">{{ formatCurrency(row.payable_amount) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="发布 / 确认状态" width="135">
          <template #default="{ row }">
            <DsStatusTag :label="Number(row.has_out_of_stock || 0) > 0 ? '缺货待确认' : row.order_status === 'PENDING_PAY' ? '已发布待确认' : '已转正式订单'" :tone="Number(row.has_out_of_stock || 0) > 0 ? 'error' : row.order_status === 'PENDING_PAY' ? 'warning' : 'success'" />
          </template>
        </el-table-column>
        <el-table-column label="订单履约状态" width="125">
          <template #default="{ row }">
            <DsStatusTag :status="String(row.order_status || '')" group="order" />
          </template>
        </el-table-column>
        <el-table-column prop="dispatch_batch_date" label="配货批次" width="120" />
        <el-table-column label="创建时间" width="170">
          <template #default="{ row }">{{ formatDateTime(String(row.created_at || '')) }}</template>
        </el-table-column>
        <el-table-column label="操作" width="110" fixed="right">
          <template #default="{ row }">
            <el-button link type="primary" @click="openDetail(row)">查看明细</el-button>
          </template>
        </el-table-column>
      </DsDataTable>
    </div>

    <!-- 主信息区 + 商品明细表 + 备注操作抽屉 -->
    <DsDetailDrawer v-model="drawerVisible" :title="`配货单详情 · ${detail.order_no || ''}`" size="760px">
      <div v-loading="detailLoading">
        <div class="drawer-section">
          <h4 class="drawer-section-title">主信息区</h4>
          <el-descriptions :column="2" border size="small">
            <el-descriptions-item label="单号">{{ detail.order_no || '-' }}</el-descriptions-item>
            <el-descriptions-item label="状态">
              <DsStatusTag :status="String(detail.order_status || '')" group="order" />
            </el-descriptions-item>
            <el-descriptions-item label="门店 ID">{{ detail.store_id || '-' }}</el-descriptions-item>
            <el-descriptions-item label="配货金额">{{ formatCurrency(detail.payable_amount) }}</el-descriptions-item>
            <el-descriptions-item label="创建时间">{{ formatDateTime(String(detail.created_at || '')) }}</el-descriptions-item>
            <el-descriptions-item label="配货备注">{{ detail.remark || '无' }}</el-descriptions-item>
          </el-descriptions>
        </div>

        <div class="drawer-section">
          <h4 class="drawer-section-title">商品明细表</h4>
          <el-table :data="detailItems" border size="small" empty-text="暂无商品明细">
            <el-table-column prop="product_name" label="商品名称" min-width="180" />
            <el-table-column prop="sku_name" label="SKU 规格" min-width="130" />
            <el-table-column label="供货价" width="100" align="right">
              <template #default="{ row }">{{ formatCurrency(row.unit_price) }}</template>
            </el-table-column>
            <el-table-column prop="qty" label="配货数量" width="90" align="right" />
          </el-table>
        </div>
      </div>
    </DsDetailDrawer>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { adminApi } from '@/api/admin'
import { exportRowsToExcel } from '@/utils/exportExcel'
import { formatCurrency, formatDateTime, formatQty } from '@/utils/format'
import DsPageHeader from '@/components/DsPageHeader.vue'
import DsKpiCard from '@/components/DsKpiCard.vue'
import DsFilterBar from '@/components/DsFilterBar.vue'
import DsDataTable from '@/components/DsDataTable.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'
import DsDetailDrawer from '@/components/DsDetailDrawer.vue'

const keyword = ref('')
const storeId = ref('')
const statusFilter = ref('')
const page = ref(1)
const pageSize = ref(20)
const total = ref(0)
const loading = ref(false)
const rows = ref<Array<Record<string, unknown>>>([])
const selected = ref<Array<Record<string, unknown>>>([])

const drawerVisible = ref(false)
const detailLoading = ref(false)
const detail = ref<Record<string, unknown>>({})
const detailItems = ref<Array<Record<string, unknown>>>([])

const pendingCount = computed(() => rows.value.filter((r) => ['PENDING_CONFIRM', 'PENDING_PAY'].includes(String(r.order_status || ''))).length)
const convertedCount = computed(() => rows.value.filter((r) => ['PAID_PENDING_SHIP', 'SHIPPED', 'COMPLETED'].includes(String(r.order_status || ''))).length)
const pageTotalAmount = computed(() => rows.value.reduce((s, r) => s + Number(r.payable_amount || 0), 0))

async function loadData() {
  loading.value = true
  try {
    const res = await adminApi.listOrders({
      source_type: 'PICKING_LIST',
      keyword: keyword.value || undefined,
      store_id: storeId.value || undefined,
      order_status: statusFilter.value || undefined,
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
  keyword.value = ''
  storeId.value = ''
  statusFilter.value = ''
  onSearch()
}

async function openDetail(row: Record<string, unknown>) {
  drawerVisible.value = true
  detail.value = { ...row }
  detailItems.value = []
  const id = Number(row.id || 0)
  if (!id) return
  detailLoading.value = true
  try {
    const res = await adminApi.getOrder(id)
    detail.value = { ...row, ...(res || {}) }
    detailItems.value = (detail.value.items as Array<Record<string, unknown>>) || []
  } finally {
    detailLoading.value = false
  }
}

function exportExcel() {
  const target = selected.value.length ? selected.value : rows.value
  exportRowsToExcel(
    'picking_lists',
    [
      { key: 'order_no', label: '关联订单号' },
      { key: 'store_id', label: '门店ID' },
      { key: 'payable_amount', label: '金额(元)' },
      { key: 'order_status', label: '状态' },
      { key: 'created_at', label: '创建时间' }
    ],
    target
  )
}

onMounted(loadData)
</script>

<style scoped lang="scss">
.picking-lifecycle { display: flex; align-items: center; gap: 10px; padding: 10px 16px; margin-bottom: 14px; background: var(--ds-bg-card); border: 1px solid var(--ds-border); border-radius: 10px; font-size: 12.5px; color: var(--ds-text-secondary); }
.lc-step.active { color: var(--ds-primary); font-weight: 600; background: var(--ds-primary-soft); padding: 3px 10px; border-radius: 999px; }
.lc-sep { color: var(--ds-border-strong); }
</style>
