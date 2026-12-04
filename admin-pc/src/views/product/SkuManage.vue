<template>
  <div>
    <DsPageHeader title="SKU 基础资料与聚水潭映射" subtitle="将商城 SKU 基础规格资料与聚水潭 ERP SKU 映射解耦维护，支持编辑、启停、解绑与重复映射拦截" />
    <div class="page-card">
      <el-tabs v-model="activeTab" @tab-change="onTabChange">
        <!-- Tab 1: SKU 基础资料 -->
        <el-tab-pane label="SKU 基础资料" name="skus">
          <DsFilterBar @search="() => { skuPage = 1; loadSkus() }" @reset="resetSkus">
            <el-input v-model="skuKeyword" placeholder="搜索 SKU 编码 / 规格 / 条码 / 商品名" clearable style="width: 260px" @keyup.enter="loadSkus" />
            <template #extra>
              <el-button v-perm="'product:create'" type="primary" @click="openSkuCreate">新增 SKU</el-button>
              <el-button type="success" plain @click="exportSkus">导出 SKU 资料</el-button>
            </template>
          </DsFilterBar>

          <DsDataTable
            :data="skuRows"
            :loading="skuLoading"
            :page="skuPage"
            :page-size="skuPageSize"
            :total="skuTotal"
            @update:page="(p) => { skuPage = p; loadSkus() }"
            @update:page-size="(s) => { skuPageSize = s; skuPage = 1; loadSkus() }"
          >
            <el-table-column prop="id" label="SKU ID" width="90" />
            <el-table-column prop="sku_code" label="SKU 编码" min-width="140" />
            <el-table-column prop="product_name" label="所属商品" min-width="170" />
            <el-table-column prop="spec_name" label="规格名称" min-width="130" />
            <el-table-column prop="barcode" label="条码" width="140" />
            <el-table-column prop="wholesale_price" label="总部批发价" width="110" align="right" />
            <el-table-column prop="retail_price" label="建议零售价" width="110" align="right" />
            <el-table-column label="起订/箱规" width="120">
              <template #default="{ row }">{{ row.min_order_qty || 1 }} / {{ row.case_pack_qty || 1 }}</template>
            </el-table-column>
            <el-table-column label="状态" width="95">
              <template #default="{ row }">
                <DsStatusTag :label="Number(row.status) === 1 ? '启用' : '停用'" :tone="Number(row.status) === 1 ? 'success' : 'neutral'" />
              </template>
            </el-table-column>
            <el-table-column label="操作" width="160" fixed="right">
              <template #default="{ row }">
                <el-button v-perm="'product:update'" link type="primary" @click="openSkuEdit(row)">编辑</el-button>
                <el-button
                  v-perm="'product:update'"
                  link
                  :type="Number(row.status) === 1 ? 'warning' : 'success'"
                  @click="toggleSkuStatus(row)"
                >
                  {{ Number(row.status) === 1 ? '停用' : '启用' }}
                </el-button>
              </template>
            </el-table-column>
          </DsDataTable>
        </el-tab-pane>

        <!-- Tab 2: 聚水潭 ERP SKU 映射 -->
        <el-tab-pane label="聚水潭 ERP SKU 映射" name="erp-mappings">
          <DsFilterBar @search="() => { mapPage = 1; loadMappings() }" @reset="resetMappings">
            <el-input v-model="mapKeyword" placeholder="搜索本地 SKU / 聚水潭编码 / 商品名" clearable style="width: 260px" @keyup.enter="loadMappings" />
            <template #extra>
              <el-button v-perm="'erp:mappings'" type="primary" @click="openMapCreate">新增映射</el-button>
              <el-button type="success" plain @click="exportMappings">导出映射</el-button>
            </template>
          </DsFilterBar>

          <DsDataTable
            :data="mapRows"
            :loading="mapLoading"
            :page="mapPage"
            :page-size="mapPageSize"
            :total="mapTotal"
            @update:page="(p) => { mapPage = p; loadMappings() }"
            @update:page-size="(s) => { mapPageSize = s; mapPage = 1; loadMappings() }"
          >
            <el-table-column prop="sku_id" label="本地SKU ID" width="110" />
            <el-table-column prop="sku_code" label="本地SKU编码" min-width="140" />
            <el-table-column prop="product_name" label="商品名称" min-width="160" />
            <el-table-column prop="erp_sku_id" label="聚水潭SKU编码" min-width="150" />
            <el-table-column prop="erp_item_id" label="聚水潭款式编码" min-width="140" />
            <el-table-column label="映射状态" width="105">
              <template #default="{ row }">
                <DsStatusTag :label="String(row.sync_status) === '1' || String(row.sync_status) === 'ACTIVE' ? '已启用' : '已停用'" :tone="String(row.sync_status) === '1' || String(row.sync_status) === 'ACTIVE' ? 'success' : 'neutral'" />
              </template>
            </el-table-column>
            <el-table-column prop="updated_at" label="更新时间" width="165" />
            <el-table-column label="操作" width="210" fixed="right">
              <template #default="{ row }">
                <el-button v-perm="'erp:mappings'" link type="primary" @click="openMapEdit(row)">编辑</el-button>
                <el-button
                  v-perm="'erp:mappings'"
                  link
                  :type="String(row.sync_status) === '1' || String(row.sync_status) === 'ACTIVE' ? 'warning' : 'success'"
                  @click="toggleMapStatus(row)"
                >
                  {{ String(row.sync_status) === '1' || String(row.sync_status) === 'ACTIVE' ? '停用' : '启用' }}
                </el-button>
                <el-button v-perm="'erp:mappings'" link type="danger" @click="unbindMapping(row)">解绑</el-button>
              </template>
            </el-table-column>
          </DsDataTable>
        </el-tab-pane>
      </el-tabs>

      <!-- 新增 / 编辑 SKU 基础资料弹窗 -->
      <el-dialog v-model="skuDialogVisible" :title="editingSkuId ? '编辑 SKU 基础资料' : '新增 SKU 基础资料'" width="540px">
        <el-form :model="skuForm" label-width="115px">
          <el-form-item v-if="!editingSkuId" label="所属商品 ID"><el-input v-model="skuForm.product_id" placeholder="请输入未归档商品 ID" /></el-form-item>
          <el-form-item label="SKU 编码"><el-input v-model="skuForm.sku_code" /></el-form-item>
          <el-form-item label="规格名称"><el-input v-model="skuForm.spec_name" /></el-form-item>
          <el-form-item label="商品条码"><el-input v-model="skuForm.barcode" /></el-form-item>
          <el-form-item label="总部批发价"><el-input v-model="skuForm.wholesale_price" /></el-form-item>
          <el-form-item label="建议零售价"><el-input v-model="skuForm.retail_price" /></el-form-item>
          <el-form-item label="起订量 (MOQ)"><el-input v-model="skuForm.min_order_qty" /></el-form-item>
          <el-form-item label="箱规"><el-input v-model="skuForm.case_pack_qty" /></el-form-item>
          <el-form-item label="启停状态">
            <el-switch v-model="skuForm.status" :active-value="1" :inactive-value="0" active-text="启用" inactive-text="停用" />
          </el-form-item>
        </el-form>
        <template #footer>
          <el-button @click="skuDialogVisible = false">取消</el-button>
          <el-button type="primary" :loading="skuSubmitting" @click="submitSkuEdit">保存</el-button>
        </template>
      </el-dialog>

      <!-- 新增 / 编辑 ERP SKU 映射弹窗 -->
      <el-dialog v-model="mapDialogVisible" :title="editingMapId ? '编辑 ERP SKU 映射' : '新增 ERP SKU 映射'" width="540px">
        <el-form :model="mapForm" label-width="125px">
          <el-form-item label="本地SKU ID"><el-input v-model="mapForm.sku_id" :disabled="editingMapId > 0" /></el-form-item>
          <el-form-item label="聚水潭SKU编码"><el-input v-model="mapForm.erp_sku_id" /></el-form-item>
          <el-form-item label="聚水潭款式编码"><el-input v-model="mapForm.erp_item_id" /></el-form-item>
        </el-form>
        <template #footer>
          <el-button @click="mapDialogVisible = false">取消</el-button>
          <el-button type="primary" :loading="mapSubmitting" @click="submitMapForm">确认提交</el-button>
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
import { onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { adminApi } from '@/api/admin'
import { exportRowsToExcel } from '@/utils/exportExcel'

const activeTab = ref('skus')

// Tab 1: SKU 基础资料
const skuKeyword = ref('')
const skuPage = ref(1)
const skuPageSize = ref(20)
const skuTotal = ref(0)
const skuLoading = ref(false)
const skuRows = ref<Array<Record<string, unknown>>>([])
const skuDialogVisible = ref(false)
const editingSkuId = ref(0)
const skuSubmitting = ref(false)
const skuForm = reactive({ product_id: '', sku_code: '', spec_name: '', barcode: '', wholesale_price: '', retail_price: '', min_order_qty: '1', case_pack_qty: '1', status: 1 })

async function loadSkus() {
  skuLoading.value = true
  try {
    const res = await adminApi.listSkus({ keyword: skuKeyword.value || undefined, page: skuPage.value, page_size: skuPageSize.value })
    skuRows.value = res.list || []
    skuTotal.value = Number(res.total || 0)
  } finally {
    skuLoading.value = false
  }
}

function openSkuCreate() {
  editingSkuId.value = 0
  skuForm.product_id = ''
  skuForm.sku_code = ''
  skuForm.spec_name = ''
  skuForm.barcode = ''
  skuForm.wholesale_price = ''
  skuForm.retail_price = ''
  skuForm.min_order_qty = '1'
  skuForm.case_pack_qty = '1'
  skuForm.status = 1
  skuDialogVisible.value = true
}

function openSkuEdit(row: Record<string, unknown>) {
  editingSkuId.value = Number(row.id)
  skuForm.product_id = String(row.product_id || '')
  skuForm.sku_code = String(row.sku_code || '')
  skuForm.spec_name = String(row.spec_name || '')
  skuForm.barcode = String(row.barcode || '')
  skuForm.wholesale_price = String(row.wholesale_price ?? '')
  skuForm.retail_price = String(row.retail_price ?? '')
  skuForm.min_order_qty = String(row.min_order_qty ?? 1)
  skuForm.case_pack_qty = String(row.case_pack_qty ?? 1)
  skuForm.status = Number(row.status ?? 1) === 1 ? 1 : 0
  skuDialogVisible.value = true
}

async function submitSkuEdit() {
  skuSubmitting.value = true
  try {
    const payload = {
      product_id: Number(skuForm.product_id || 0),
      sku_code: skuForm.sku_code.trim(),
      spec_name: skuForm.spec_name.trim(),
      barcode: skuForm.barcode.trim(),
      wholesale_price: Number(skuForm.wholesale_price || 0),
      retail_price: Number(skuForm.retail_price || 0),
      min_order_qty: Number(skuForm.min_order_qty || 1),
      case_pack_qty: Number(skuForm.case_pack_qty || 1),
      status: skuForm.status
    }
    if (editingSkuId.value > 0) {
      await adminApi.updateSku(editingSkuId.value, payload)
      ElMessage.success('SKU 基础资料已更新')
    } else {
      await adminApi.createSku(payload)
      ElMessage.success('SKU 创建成功')
    }
    skuDialogVisible.value = false
    loadSkus()
  } finally {
    skuSubmitting.value = false
  }
}

async function toggleSkuStatus(row: Record<string, unknown>) {
  const nextStatus = Number(row.status) === 1 ? 0 : 1
  await adminApi.toggleSkuStatus(Number(row.id), nextStatus)
  ElMessage.success(nextStatus === 1 ? 'SKU 已启用' : 'SKU 已停用')
  loadSkus()
}

function resetSkus() { skuKeyword.value = ''; skuPage.value = 1; loadSkus() }
function exportSkus() {
  exportRowsToExcel('skus_base', [
    { key: 'id', label: 'SKU ID' }, { key: 'sku_code', label: 'SKU编码' },
    { key: 'product_name', label: '商品名称' }, { key: 'spec_name', label: '规格' },
    { key: 'wholesale_price', label: '总部批发价' }, { key: 'retail_price', label: '建议零售价' }
  ], skuRows.value)
}

// Tab 2: 聚水潭 ERP SKU 映射
const mapKeyword = ref('')
const mapPage = ref(1)
const mapPageSize = ref(20)
const mapTotal = ref(0)
const mapLoading = ref(false)
const mapRows = ref<Array<Record<string, unknown>>>([])
const mapDialogVisible = ref(false)
const editingMapId = ref(0)
const mapSubmitting = ref(false)
const mapForm = reactive({ sku_id: '', erp_sku_id: '', erp_item_id: '' })

async function loadMappings() {
  mapLoading.value = true
  try {
    const res = await adminApi.erpSkuMappings({ keyword: mapKeyword.value || undefined, page: mapPage.value, page_size: mapPageSize.value })
    mapRows.value = res.list || []
    mapTotal.value = Number(res.total || 0)
  } finally {
    mapLoading.value = false
  }
}

function openMapCreate() {
  editingMapId.value = 0
  mapForm.sku_id = ''
  mapForm.erp_sku_id = ''
  mapForm.erp_item_id = ''
  mapDialogVisible.value = true
}

function openMapEdit(row: Record<string, unknown>) {
  editingMapId.value = Number(row.id)
  mapForm.sku_id = String(row.sku_id || '')
  mapForm.erp_sku_id = String(row.erp_sku_id || '')
  mapForm.erp_item_id = String(row.erp_item_id || '')
  mapDialogVisible.value = true
}

async function submitMapForm() {
  mapSubmitting.value = true
  try {
    if (editingMapId.value > 0) {
      await adminApi.erpUpdateSkuMapping(editingMapId.value, {
        erp_sku_id: mapForm.erp_sku_id.trim(),
        erp_item_id: mapForm.erp_item_id.trim()
      })
    } else {
      await adminApi.erpSaveSkuMapping({
        sku_id: Number(mapForm.sku_id),
        erp_sku_id: mapForm.erp_sku_id.trim(),
        erp_item_id: mapForm.erp_item_id.trim()
      })
    }
    ElMessage.success('ERP SKU 映射保存成功')
    mapDialogVisible.value = false
    loadMappings()
  } finally {
    mapSubmitting.value = false
  }
}

async function toggleMapStatus(row: Record<string, unknown>) {
  const isEnabled = String(row.sync_status) === '1' || String(row.sync_status) === 'ACTIVE'
  const nextStatus = isEnabled ? 0 : 1
  await adminApi.erpToggleSkuMappingStatus(Number(row.id), nextStatus)
  ElMessage.success(nextStatus === 1 ? '映射已启用' : '映射已停用')
  loadMappings()
}

async function unbindMapping(row: Record<string, unknown>) {
  await ElMessageBox.confirm(`确认解绑本地 SKU#${row.sku_id} 与聚水潭编码「${row.erp_sku_id}」的映射关系？`, '解绑确认', { type: 'warning' })
  await adminApi.erpDeleteSkuMapping(Number(row.id))
  ElMessage.success('映射已解绑')
  loadMappings()
}

function resetMappings() { mapKeyword.value = ''; mapPage.value = 1; loadMappings() }
function exportMappings() {
  exportRowsToExcel('erp_sku_mappings', [
    { key: 'sku_id', label: '本地SKU ID' }, { key: 'sku_code', label: '本地SKU编码' },
    { key: 'erp_sku_id', label: '聚水潭SKU编码' }, { key: 'erp_item_id', label: '聚水潭款式编码' },
    { key: 'sync_status', label: '映射状态' }, { key: 'updated_at', label: '更新时间' }
  ], mapRows.value)
}

function onTabChange(name: string | number) {
  if (name === 'skus') loadSkus()
  else loadMappings()
}

onMounted(() => {
  loadSkus()
  loadMappings()
})
</script>
