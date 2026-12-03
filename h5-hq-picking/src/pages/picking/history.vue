<template>
  <view class="h5-container history-page">
    <ActiveStoreBanner active="pages/picking/history" />

    <!-- 吸顶搜索与 7 大生命周期状态筛选 -->
    <view class="filter-bar">
      <view class="search-row">
        <input v-model="keyword" placeholder="搜索配货单号或商品名称" class="hq-input s-input" />
      </view>
      <scroll-view scroll-x class="pill-scroll">
        <text
          v-for="tab in statusTabs"
          :key="tab.key"
          class="status-pill"
          :class="{ active: activeTab === tab.key }"
          @click="activeTab = tab.key"
        >
          {{ tab.label }}
        </text>
      </scroll-view>
    </view>

    <view class="body">
      <DsStateBlock
        :loading="loading"
        :empty="!loading && filteredRecords.length === 0"
        empty-title="暂无匹配的配货记录"
        empty-desc="可切换生命周期状态筛选或前往选品配货页发布新清单"
      >
        <view class="tablet-grid-2">
          <view v-for="pl in filteredRecords" :key="pl.id" class="hq-sheet pl-card" @click="openDetail(pl)">
            <view class="hq-sheet-head">
              <view class="no-wrap">
                <text class="no b2b-num">{{ pl.list_no }}</text>
                <text class="ver">v{{ pl.version }}</text>
              </view>
              <DsStatusTag
                :label="resolveStatusMeta(pl).label"
                :tone="resolveStatusMeta(pl).tone"
              />
            </view>

            <view class="pl-body">
              <view class="summary-strip">
                <view class="s-cell">
                  <text class="s-k">门店</text>
                  <text class="s-v">{{ activeStore.current?.store_name || `#${pl.store_id}` }}</text>
                </view>
                <view class="s-cell">
                  <text class="s-k">商品数量</text>
                  <text class="s-v b2b-num">{{ pl.items.length }} 款 / {{ sumQty(pl) }} 件</text>
                </view>
                <view class="s-cell">
                  <text class="s-k">配货金额</text>
                  <text class="s-v primary b2b-num">{{ formatCurrency(pl.total_amount) }}</text>
                </view>
                <view class="s-cell">
                  <text class="s-k">创建时间</text>
                  <text class="s-v b2b-num">{{ formatDateTime(pl.created_at) }}</text>
                </view>
              </view>

              <DsAlertBanner
                v-if="pl.need_reconfirm || hasOosItem(pl)"
                tone="warning"
                :title="hasOosItem(pl) ? '存在缺货商品，支持一键缺货替换' : '待门店重新确认'"
                :description="hasOosItem(pl) ? '请及时为缺货商品替换有货 SKU，替换后将通知门店重确认。' : '总部已调整或替换商品，门店需在小程序重新确认后方可付款。'"
              />

              <text v-if="pl.remark" class="remark">备注：{{ pl.remark }}</text>

              <view class="card-foot" @click.stop>
                <text class="items-preview b2b-num">
                  {{ pl.items.slice(0, 2).map((i) => i.product_name).join('、') }}{{ pl.items.length > 2 ? ` 等 ${pl.items.length} 款` : '' }}
                </text>
                <view style="display:flex;gap:12rpx"><button v-if="canWithdraw(pl) && auth.hasPerm('h5:picking:publish')" class="detail-btn" style="color:#DC3E42;border-color:#F5C2C7" @click="withdrawList(pl)">撤回</button><button class="detail-btn" @click="openDetail(pl)">查看明细</button></view>
              </view>
            </view>
          </view>
        </view>
      </DsStateBlock>
    </view>

    <!-- 配货单详情抽屉 -->
    <view v-if="detailRecord" class="drawer-mask" @click="detailRecord = null">
      <view class="drawer-panel" @click.stop>
        <view class="drawer-head">
          <view>
            <text class="drawer-title b2b-num">{{ detailRecord.list_no }} (v{{ detailRecord.version }})</text>
            <text class="drawer-sub">{{ activeStore.current?.store_name || `门店 #${detailRecord.store_id}` }} · {{ formatDateTime(detailRecord.created_at) }}</text>
          </view>
          <button class="drawer-close-btn" @click="detailRecord = null">关闭</button>
        </view>

        <scroll-view scroll-y class="drawer-body">
          <view class="detail-top-meta">
            <DsStatusTag :label="resolveStatusMeta(detailRecord).label" :tone="resolveStatusMeta(detailRecord).tone" />
            <text class="detail-amt b2b-num">{{ formatCurrency(detailRecord.total_amount) }}</text>
          </view>
          <text v-if="detailRecord.remark" class="remark">配货备注：{{ detailRecord.remark }}</text>

          <view class="item-table">
            <view v-for="it in detailRecord.items" :key="it.id" class="item-line">
              <view class="item-left">
                <text class="item-name">{{ it.product_name }}</text>
                <text class="item-meta b2b-num">
                  {{ it.sku_name }} · {{ formatCurrency(it.unit_price) }} × {{ it.qty }}
                  <text v-if="it.is_replaced" class="replaced-badge">已替换</text>
                </text>
              </view>
              <view class="item-right">
                <DsStatusTag v-if="it.is_out_of_stock && auth.hasPerm('h5:picking:replace')" :label="`缺货(剩${it.available_qty})`" tone="error" />
                <button
                  v-if="it.is_out_of_stock && auth.hasPerm('h5:picking:replace')"
                  class="replace-btn"
                  @click="openReplaceModal(detailRecord.id, it.id, it.product_name, it.qty)"
                >
                  缺货替换
                </button>
              </view>
            </view>
          </view>
                  <view class="logs-box">
            <text class="logs-head">配货单操作记录</text>
            <view v-if="detailLogs.length === 0" class="logs-empty">暂无操作记录</view>
            <view v-for="(lg, idx) in detailLogs" :key="idx" class="log-row">
              <text class="log-act">{{ lg.action || lg.change_type || '状态变更' }} (v{{ lg.version || detailRecord.version }})</text>
              <text class="log-t b2b-num">{{ formatDateTime(String(lg.created_at || '')) }}</text>
            </view>
          </view>
          <view v-if="canWithdraw(detailRecord) && auth.hasPerm('h5:picking:publish')" style="margin-top:20rpx">
            <button class="hq-btn-outline" style="width:100%;color:#DC3E42;border-color:#DC3E42" @click="withdrawList(detailRecord)">撤回此配货单</button>
          </view>
        </scroll-view>
      </view>
    </view>

    <!-- 缺货替换确认弹窗 -->
    <DsConfirmSheet
      :visible="replaceModal.visible"
      title="缺货商品替换"
      :description="`正在替换「${replaceModal.productName}」。提交后配货单版本将自动升级，并要求门店重新确认。`"
      confirm-text="确认替换并通知店长"
      :loading="replacing"
      @cancel="replaceModal.visible = false"
      @confirm="confirmReplace"
    >
      <view class="replace-form">
        <view class="rf-field">
          <text class="rf-label">替换新 SKU ID</text>
          <input v-model="replaceModal.newSkuId" type="number" placeholder="请输入有货的新 SKU ID（如 205）" class="hq-input" />
        </view>
        <view class="rf-field">
          <text class="rf-label">替换配货数量</text>
          <input v-model="replaceModal.newQty" type="number" placeholder="请输入替换后的配货数量" class="hq-input" />
        </view>
      </view>
    </DsConfirmSheet>
  </view>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { h5Api } from '@/api/h5'
import { useActiveStoreStore } from '@/stores/activeStore'
import { useHqAuthStore } from '@/stores/auth'
import { formatCurrency, formatDateTime } from '@/utils/format'
import type { PickingListRecord } from '@/types/models'
import ActiveStoreBanner from '@/components/ActiveStoreBanner.vue'
import DsConfirmSheet from '@/components/DsConfirmSheet.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'
import DsStateBlock from '@/components/DsStateBlock.vue'
import DsAlertBanner from '@/components/DsAlertBanner.vue'

const activeStore = useActiveStoreStore()
const auth = useHqAuthStore()
const records = ref<PickingListRecord[]>([])
const loading = ref(false)
const keyword = ref('')
const activeTab = ref('ALL')
const replacing = ref(false)
const detailRecord = ref<PickingListRecord | null>(null)
const detailLogs = ref<Array<Record<string, unknown>>>([])

const replaceModal = reactive({
  visible: false,
  listId: 0,
  itemId: 0,
  productName: '',
  newSkuId: '',
  newQty: '1'
})

const statusTabs = [
  { key: 'ALL', label: '全部清单' },
  { key: 'DRAFT', label: '待发布' },
  { key: 'WAIT_CONFIRM', label: '待门店确认' },
  { key: 'WAIT_RECONFIRM', label: '待重新确认' },
  { key: 'WAIT_PAY', label: '待付款' },
  { key: 'CONVERTED', label: '已转正式订单' },
  { key: 'COMPLETED', label: '已完成' },
  { key: 'CANCELLED', label: '已取消' }
]

function sumQty(pl: PickingListRecord): number {
  return pl.items.reduce((s, i) => s + Number(i.qty || 0), 0)
}

function hasOosItem(pl: PickingListRecord): boolean {
  return pl.items.some((i) => Boolean(i.is_out_of_stock))
}

function resolveStatusMeta(pl: PickingListRecord): { label: string; tone: 'success' | 'warning' | 'error' | 'info' | 'neutral' } {
  if (pl.need_reconfirm || pl.status === 'WAIT_RECONFIRM') return { label: '待重新确认', tone: 'warning' }
  const s = (pl.status || '').toUpperCase()
  if (s === 'DRAFT') return { label: '待发布', tone: 'neutral' }
  if (s === 'SUBMITTED' || s === 'PUBLISHED') return { label: '待门店确认', tone: 'info' }
  if (s === 'CONFIRMED' || s === 'WAIT_PAY') return { label: '待付款', tone: 'warning' }
  if (s === 'CONVERTED' || s === 'PAID') return { label: '已转正式订单', tone: 'success' }
  if (s === 'COMPLETED') return { label: '已完成', tone: 'success' }
  if (s === 'CANCELLED' || s === 'CLOSED') return { label: '已取消', tone: 'neutral' }
  if (s === 'ABNORMAL') return { label: '配货异常', tone: 'error' }
  return { label: s || '处理中', tone: 'info' }
}

const filteredRecords = computed(() => {
  const kw = keyword.value.trim().toLowerCase()
  return records.value.filter((r) => {
    if (kw) {
      const hitNo = r.list_no.toLowerCase().includes(kw)
      const hitProd = r.items.some((i) => i.product_name.toLowerCase().includes(kw))
      if (!hitNo && !hitProd) return false
    }
    const s = (r.status || '').toUpperCase()
    if (activeTab.value === 'ALL') return true
    if (activeTab.value === 'DRAFT') return s === 'DRAFT'
    if (activeTab.value === 'WAIT_CONFIRM') return ['SUBMITTED', 'PUBLISHED'].includes(s) && !r.need_reconfirm
    if (activeTab.value === 'WAIT_RECONFIRM') return Boolean(r.need_reconfirm) || s === 'WAIT_RECONFIRM'
    if (activeTab.value === 'WAIT_PAY') return ['CONFIRMED', 'WAIT_PAY'].includes(s)
    if (activeTab.value === 'CONVERTED') return ['CONVERTED', 'PAID'].includes(s)
    if (activeTab.value === 'COMPLETED') return s === 'COMPLETED'
    if (activeTab.value === 'CANCELLED') return ['CANCELLED', 'CLOSED'].includes(s)
    return true
  })
})

function canWithdraw(pl: PickingListRecord): boolean {
  const s = (pl.status || '').toUpperCase()
  return ['DRAFT', 'SUBMITTED', 'PUBLISHED', 'WAIT_RECONFIRM', 'HQ_SUBMITTED', 'WAIT_STORE_CONFIRM'].includes(s)
}

async function openDetail(pl: PickingListRecord) {
  detailRecord.value = pl
  detailLogs.value = []
  if (activeStore.storeId && pl.id) {
    detailLogs.value = await h5Api.listPickingLogs(activeStore.storeId, pl.id).catch(() => [])
  }
}

function withdrawList(pl: PickingListRecord) {
  uni.showModal({
    title: '撤回配货单确认',
    content: `确定撤回配货单「${pl.list_no}」？撤回后门店将无法确认该清单。`,
    success: async (res) => {
      if (!res.confirm) return
      await h5Api.withdrawPickingList(activeStore.storeId, pl.id, pl.version || 1, '总部撤回重新配货')
      uni.showToast({ title: '配货单已撤回', icon: 'success' })
      detailRecord.value = null
      await loadHistory()
    }
  })
}

async function loadHistory() {
  if (!activeStore.storeId) return
  loading.value = true
  try {
    records.value = await h5Api.listPickingLists(activeStore.storeId)
    if (detailRecord.value) {
      detailRecord.value = records.value.find((r) => r.id === detailRecord.value?.id) || null
    }
  } finally {
    loading.value = false
  }
}

function openReplaceModal(listId: number, itemId: number, productName: string, qty: number) {
  replaceModal.listId = listId
  replaceModal.itemId = itemId
  replaceModal.productName = productName
  replaceModal.newSkuId = ''
  replaceModal.newQty = String(Math.max(1, qty))
  replaceModal.visible = true
}

async function confirmReplace() {
  const newSkuId = Number(replaceModal.newSkuId.trim())
  const newQty = Number(replaceModal.newQty.trim())
  if (!newSkuId || newSkuId <= 0 || !newQty || newQty <= 0) {
    return uni.showToast({ title: '请输入有效的新 SKU ID 和数量', icon: 'none' })
  }
  replacing.value = true
  try {
    await h5Api.replacePickingItem(activeStore.storeId, replaceModal.listId, replaceModal.itemId, newSkuId, newQty)
    replaceModal.visible = false
    uni.showToast({ title: '已替换并通知门店重确认', icon: 'success' })
    await loadHistory()
  } finally {
    replacing.value = false
  }
}

onMounted(loadHistory)
</script>

<style scoped lang="scss">
.filter-bar {
  position: sticky;
  top: 0;
  z-index: 15;
  background: var(--ds-bg-card);
  padding: 14rpx 24rpx 16rpx;
  border-bottom: 1rpx solid var(--ds-border);
  box-shadow: var(--ds-shadow-xs);
}
.search-row { margin-bottom: 12rpx; }
.s-input { width: 100%; box-sizing: border-box; }
.pill-scroll { white-space: nowrap; }
.status-pill {
  display: inline-block;
  padding: 8rpx 22rpx;
  border-radius: var(--ds-radius-pill);
  background: var(--ds-surface-muted);
  color: var(--ds-text-secondary);
  font-size: 22rpx;
  font-weight: 600;
  margin-right: 10rpx;
}
.status-pill.active { background: var(--ds-primary); color: #FFFFFF; }
.body { padding: 20rpx 24rpx 48rpx; }
.no-wrap { display: flex; align-items: center; gap: 10rpx; }
.no { font-size: 27rpx; font-weight: 700; color: var(--ds-text-primary); }
.ver { font-size: 20rpx; color: var(--ds-primary); background: var(--ds-primary-light); padding: 2rpx 10rpx; border-radius: var(--ds-radius-sm); font-weight: 600; }
.pl-body { padding: 18rpx 22rpx; }
.summary-strip {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12rpx;
  padding: 14rpx 16rpx;
  background: var(--ds-bg-subtle);
  border-radius: var(--ds-radius-md);
  margin-bottom: 14rpx;
}
.s-k { display: block; font-size: 20rpx; color: var(--ds-text-muted); }
.s-v { display: block; font-size: 24rpx; font-weight: 600; color: var(--ds-text-primary); margin-top: 2rpx; word-break: break-all; }
.s-v.primary { color: var(--ds-primary); font-weight: 700; }
.remark { display: block; font-size: 22rpx; color: var(--ds-text-secondary); background: var(--ds-bg-subtle); padding: 10rpx 14rpx; border-radius: var(--ds-radius-sm); margin-bottom: 12rpx; }
.card-foot {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12rpx;
  padding-top: 14rpx;
  border-top: 1rpx solid var(--ds-border);
}
.items-preview { flex: 1; min-width: 0; font-size: 22rpx; color: var(--ds-text-secondary); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.detail-btn {
  height: var(--ds-ctrl-h-sm);
  line-height: var(--ds-ctrl-h-sm);
  padding: 0 22rpx;
  font-size: 23rpx;
  font-weight: 600;
  color: var(--ds-primary);
  background: var(--ds-primary-light);
  border: none;
  border-radius: var(--ds-radius-md);
  margin: 0;
  flex-shrink: 0;
}

.drawer-mask { position: fixed; inset: 0; z-index: 45; background: rgba(23, 32, 51, 0.5); display: flex; align-items: flex-end; justify-content: center; }
.drawer-panel { width: 100%; max-width: 720px; background: var(--ds-bg-card); border-radius: 24rpx 24rpx 0 0; overflow: hidden; max-height: 82vh; display: flex; flex-direction: column; }
.drawer-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12rpx; padding: 24rpx; background: var(--ds-bg-subtle); border-bottom: 1rpx solid var(--ds-border); }
.drawer-title { display: block; font-size: 29rpx; font-weight: 700; color: var(--ds-text-primary); }
.drawer-sub { display: block; font-size: 22rpx; color: var(--ds-text-secondary); margin-top: 4rpx; }
.drawer-close-btn { height: 56rpx; line-height: 56rpx; padding: 0 18rpx; font-size: 23rpx; color: var(--ds-text-secondary); background: var(--ds-bg-card); border: 1rpx solid var(--ds-border); border-radius: var(--ds-radius-sm); margin: 0; }
.drawer-body { max-height: 60vh; padding: 18rpx 24rpx calc(28rpx + env(safe-area-inset-bottom)); box-sizing: border-box; }
.detail-top-meta { display: flex; justify-content: space-between; align-items: center; margin-bottom: 14rpx; }
.detail-amt { font-size: 34rpx; font-weight: 700; color: var(--ds-primary); }
.item-table { border-top: 1rpx solid var(--ds-border); }
.item-line { display: flex; justify-content: space-between; align-items: center; gap: 12rpx; padding: 16rpx 0; border-bottom: 1rpx solid var(--ds-border); }
.item-line:last-child { border-bottom: none; }
.item-left { flex: 1; min-width: 0; }
.item-name { display: block; font-size: 26rpx; font-weight: 600; color: var(--ds-text-primary); }
.item-meta { display: block; font-size: 21rpx; color: var(--ds-text-secondary); margin-top: 4rpx; }
.replaced-badge { margin-left: 8rpx; font-size: 19rpx; color: var(--ds-info); background: var(--ds-info-bg); padding: 2rpx 8rpx; border-radius: var(--ds-radius-sm); }
.item-right { display: flex; align-items: center; gap: 10rpx; flex-shrink: 0; }
.replace-btn { background: var(--ds-danger-bg); color: var(--ds-danger); font-size: 22rpx; font-weight: 700; padding: 0 18rpx; height: var(--ds-ctrl-h-sm); line-height: var(--ds-ctrl-h-sm); border-radius: var(--ds-radius-md); margin: 0; border: none; }
.replace-form { display: flex; flex-direction: column; gap: 16rpx; }
.rf-label { display: block; font-size: 23rpx; font-weight: 600; color: var(--ds-text-primary); margin-bottom: 8rpx; }
.logs-box { margin-top: 24rpx; padding-top: 18rpx; border-top: 1rpx solid var(--ds-border); }
.logs-head { display: block; font-size: 25rpx; font-weight: 700; color: var(--ds-text-primary); margin-bottom: 12rpx; }
.logs-empty { font-size: 22rpx; color: var(--ds-text-muted); }
.log-row { display: flex; justify-content: space-between; padding: 10rpx 0; border-bottom: 1rpx dashed var(--ds-border); font-size: 22rpx; }
.log-act { color: var(--ds-text-primary); font-weight: 500; }
.log-t { color: var(--ds-text-muted); }
</style>
