<template>
  <view class="h5-container cart-page">
    <!-- 1. 当前门店与实时同步状态 -->
    <ActiveStoreBanner active="pages/cart/index" />

    <view class="body">
      <view class="sync-strip">
        <view class="meta-left">
          <DsSyncStatus
            :status="cartStore.syncStatus"
            :version="cartStore.version"
            :last-sync-at="cartStore.lastSyncAt"
            @retry="refreshCart"
          />
        </view>
        <view class="meta-actions">
          <button class="strip-btn" @click="toggleLogs">{{ showLogs ? '收起日志' : '协同日志' }}</button>
          <button class="strip-btn" @click="refreshCart">刷新</button>
        </view>
      </view>

      <!-- 2. 配货三阶段流程提示（总部编辑 → 门店确认 → 正式订单支付） -->
      <view class="stage-strip">
        <view class="st-node active">
          <text class="st-num">1</text>
          <text class="st-txt">总部配货编辑</text>
        </view>
        <text class="st-arrow">›</text>
        <view class="st-node">
          <text class="st-num">2</text>
          <text class="st-txt">门店小程序确认</text>
        </view>
        <text class="st-arrow">›</text>
        <view class="st-node">
          <text class="st-num">3</text>
          <text class="st-txt">门店支付转 ERP</text>
        </view>
      </view>

      <view v-if="showLogs" class="hq-card logs-card">
        <text class="logs-title">双端共享购物车协同日志</text>
        <view v-if="cartLogs.length === 0" class="logs-empty">暂无协同操作记录</view>
        <view v-for="(log, idx) in cartLogs.slice(0, 8)" :key="idx" class="log-item">
          <text class="log-main">{{ log.action || log.event || '更新数量' }} · {{ log.operator_name || log.actor || '系统' }}</text>
          <text class="log-time b2b-num">{{ formatDateTime(String(log.created_at || '')) }}</text>
        </view>
      </view>

      <!-- 3. 缺货与规则异常提醒 -->
      <DsAlertBanner
        v-if="oosItems.length > 0"
        tone="error"
        :title="`存在 ${oosItems.length} 个缺货或超库存商品，发布前必须处理`"
        description="请先调减数量至可用库存以内或点击“移除”，确保清单可正常发布。"
      />
      <DsAlertBanner
        v-if="moqViolationItems.length > 0 || caseViolationItems.length > 0"
        tone="warning"
        :title="`规则校验提醒：${moqViolationItems.length} 项低于 MOQ，${caseViolationItems.length} 项不符合整箱倍数`"
        description="不符合起订量或整箱步长的商品可能导致门店无法结算，请在数量调整器中修正。"
      />

      <DsStateBlock
        :loading="cartStore.loading && cartStore.items.length === 0"
        :empty="!cartStore.loading && cartStore.items.length === 0"
        empty-title="当前门店共享配货车为空"
        :empty-desc="`请前往选品配货页为「${activeStore.current?.store_name || '当前门店'}」添加商品`"
      >
        <template #action>
          <button class="hq-btn-primary empty-btn" @click="goCatalog">去选品配货</button>
        </template>

        <!-- 4 & 5. 商品明细 + 触控防误操作数量调整 -->
        <view class="hq-sheet">
          <view class="hq-sheet-head">
            <text class="hq-section-title b2b-num">
              配货明细（{{ cartStore.items.length }} 种 / {{ cartStore.totalQty }} 件）
            </text>
            <view style="display:flex;gap:16rpx;align-items:center"><text v-if="oosItems.length > 0 && auth.hasPerm('h5:picking:cart')" class="head-link" style="color:#DC3E42" @click="clearOosItems">一键清理缺货</text><text v-if="auth.hasPerm('h5:picking:cart')" class="head-link" @click="goCatalog">+ 继续选品</text></view>
          </view>

          <view
            v-for="it in cartStore.items"
            :key="it.id"
            class="cart-row"
            :class="{
              oos: it.is_out_of_stock || it.qty > it.available_qty,
              warn: !(it.is_out_of_stock || it.qty > it.available_qty) && isRuleViolation(it)
            }"
          >
            <view class="row-main">
              <view class="thumb-box">
                <image :src="it.cover_image" mode="aspectFill" class="thumb" />
                <text v-if="it.is_out_of_stock || it.qty > it.available_qty" class="thumb-oos">缺货</text>
              </view>

              <view class="info">
                <view class="title-row">
                  <text class="name">{{ it.product_name }}</text>
                  <DsStatusTag
                    v-if="it.is_out_of_stock || it.qty > it.available_qty"
                    :label="`库存不足(剩${it.available_qty})`"
                    tone="error"
                  />
                  <DsStatusTag
                    v-else-if="it.qty < (it.min_order_qty || 1)"
                    :label="`低于MOQ(${it.min_order_qty})`"
                    tone="warning"
                  />
                  <DsStatusTag
                    v-else-if="it.is_whole_case_only && it.case_pack_qty > 1 && it.qty % it.case_pack_qty !== 0"
                    :label="`非整箱(${it.case_pack_qty})`"
                    tone="warning"
                  />
                </view>

                <text class="spec">{{ it.sku_name }}<text v-if="it.spec_text"> · {{ it.spec_text }}</text></text>

                <view class="rule-line">
                  <text class="rule-chip price-chip b2b-num">协议价 {{ formatCurrency(it.unit_price) }}</text>
                  <text class="rule-chip b2b-num">库存 {{ it.available_qty }}</text>
                  <text class="rule-chip">MOQ {{ it.min_order_qty || 1 }}</text>
                  <text class="rule-chip">{{ it.is_whole_case_only ? `整箱 ${it.case_pack_qty}` : '可散件' }}</text>
                </view>
              </view>
            </view>

            <view class="row-controls">
              <view class="subtotal-wrap">
                <text class="sub-k">小计</text>
                <text class="subtotal b2b-num">{{ formatCurrency(Number(it.unit_price) * it.qty) }}</text>
              </view>
              <view class="stepper-ops">
                <DsQtyStepper
                  :model-value="it.qty"
                  :min-order-qty="it.min_order_qty || 1"
                  :case-pack-qty="it.case_pack_qty || 1"
                  :whole-case-only="Boolean(it.is_whole_case_only)"
                  :max="Math.max(it.available_qty, it.qty)"
                  @change="(next) => updateQty(it, next)"
                  @below-min="() => remove(it.id)"
                />
                <button v-if="auth.hasPerm('h5:picking:cart')" class="del-btn" @click="remove(it.id)">移除</button>
              </view>
            </view>
          </view>
        </view>

        <!-- 6. 金额汇总与配货说明 -->
        <view class="hq-card summary-card">
          <text class="sum-title">配货汇总与说明</text>
          <view class="sum-row">
            <text class="sum-k">商品种类数</text>
            <text class="sum-v b2b-num">{{ cartStore.items.length }} 款 SKU</text>
          </view>
          <view class="sum-row">
            <text class="sum-k">配货总件数</text>
            <text class="sum-v b2b-num">{{ cartStore.totalQty }} 件</text>
          </view>
          <view class="sum-row">
            <text class="sum-k">异常商品数</text>
            <text class="sum-v b2b-num" :class="{ err: abnormalItemCount > 0 }">{{ abnormalItemCount }} 项</text>
          </view>
          <view class="sum-row total">
            <text class="sum-k">预估配货总额</text>
            <text class="sum-v primary b2b-num">{{ formatCurrency(cartStore.totalAmount) }}</text>
          </view>

          <view class="remark-strip">
            <text class="remark-label">给店长的配货说明（选填）</text>
            <input
              v-model="remark"
              placeholder="例如：本周主推补货，请于今日 16:00 截单前确认"
              class="hq-input remark-input"
              cursor-spacing="120"
            />
          </view>
        </view>
      </DsStateBlock>
    </view>

    <!-- 7. 底部固定汇总操作栏 -->
    <DsBottomBar v-if="cartStore.items.length > 0">
      <view class="bar-sum">
        <view class="bar-top-line">
          <text class="bar-count b2b-num">{{ cartStore.items.length }} 种 · {{ cartStore.totalQty }} 件</text>
          <text v-if="oosItems.length > 0" class="bar-warn">缺货 {{ oosItems.length }} 项</text>
        </view>
        <text class="bar-amt b2b-num">{{ formatCurrency(cartStore.totalAmount) }}</text>
      </view>
      <button v-if="auth.hasPerm('h5:picking:publish')" class="hq-btn-primary bar-submit" @click="openConfirm">
        发布给门店确认
      </button>
    </DsBottomBar>

    <!-- 发布前二次防串店确认弹窗 -->
    <DsConfirmSheet
      :visible="confirmVisible"
      title="确认发布总部配货清单"
      description="发布后将进入“门店确认”阶段并推送至店长小程序，店长仅可核对数量或移除，不可私自改价或加品。"
      confirm-text="确认发布并推送店长"
      :loading="submitting"
      @cancel="confirmVisible = false"
      @confirm="submitPicking"
    >
      <view class="confirm-summary">
        <view class="cs-row">
          <text class="cs-k">目标门店</text>
          <text class="cs-v primary">{{ activeStore.current?.store_name }} ({{ activeStore.current?.store_code }})</text>
        </view>
        <view class="cs-row">
          <text class="cs-k">配货规模</text>
          <text class="cs-v b2b-num">{{ cartStore.items.length }} 款 SKU · 共 {{ cartStore.totalQty }} 件</text>
        </view>
        <view class="cs-row">
          <text class="cs-k">预估总额</text>
          <text class="cs-v b2b-num primary total-v">{{ formatCurrency(cartStore.totalAmount) }}</text>
        </view>
        <view v-if="remark.trim()" class="cs-row">
          <text class="cs-k">配货备注</text>
          <text class="cs-v">{{ remark.trim() }}</text>
        </view>
      </view>
    </DsConfirmSheet>
  </view>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { h5Api } from '@/api/h5'
import { useActiveStoreStore } from '@/stores/activeStore'
import { useHqAuthStore } from '@/stores/auth'
import { useHqCartStore } from '@/stores/cart'
import { hqWsClient } from '@/utils/wsClient'
import { formatCurrency, formatDateTime } from '@/utils/format'
import type { SharedCartItem } from '@/types/models'
import ActiveStoreBanner from '@/components/ActiveStoreBanner.vue'
import DsBottomBar from '@/components/DsBottomBar.vue'
import DsConfirmSheet from '@/components/DsConfirmSheet.vue'
import DsQtyStepper from '@/components/DsQtyStepper.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'
import DsSyncStatus from '@/components/DsSyncStatus.vue'
import DsStateBlock from '@/components/DsStateBlock.vue'
import DsAlertBanner from '@/components/DsAlertBanner.vue'

const activeStore = useActiveStoreStore()
const auth = useHqAuthStore()
const cartStore = useHqCartStore()

const remark = ref('')
const submitting = ref(false)
const confirmVisible = ref(false)
const showLogs = ref(false)
const cartLogs = ref<Array<Record<string, unknown>>>([])
let unsub: (() => void) | null = null

const oosItems = computed(() =>
  cartStore.items.filter((i) => i.is_out_of_stock || i.qty > i.available_qty)
)
const moqViolationItems = computed(() =>
  cartStore.items.filter((i) => i.qty < (i.min_order_qty || 1))
)
const caseViolationItems = computed(() =>
  cartStore.items.filter((i) => Boolean(i.is_whole_case_only) && (i.case_pack_qty || 1) > 1 && i.qty % i.case_pack_qty !== 0)
)
const abnormalItemCount = computed(() =>
  cartStore.items.filter((i) => i.is_out_of_stock || i.qty > i.available_qty || isRuleViolation(i)).length
)

function isRuleViolation(it: SharedCartItem) {
  const belowMoq = it.qty < (it.min_order_qty || 1)
  const badCase = Boolean(it.is_whole_case_only) && (it.case_pack_qty || 1) > 1 && it.qty % it.case_pack_qty !== 0
  return belowMoq || badCase
}

function goCatalog() { uni.redirectTo({ url: '/pages/picking/catalog' }) }

function clearOosItems() {
  if (!oosItems.value.length) return
  uni.showModal({
    title: '清理缺货商品',
    content: `确定从当前门店共享配货车移除全部 ${oosItems.value.length} 项缺货/超库存商品吗？`,
    success: async (res) => {
      if (!res.confirm) return
      for (const item of [...oosItems.value]) {
        await h5Api.removeCartItem(activeStore.storeId, item.id, cartStore.version)
      }
      await cartStore.fetchCart()
      uni.showToast({ title: '已清理全部缺货商品', icon: 'success' })
    }
  })
}

async function refreshCart() {
  await cartStore.fetchCart()
  uni.showToast({ title: '已同步最新服务端数据', icon: 'none' })
}

async function toggleLogs() {
  showLogs.value = !showLogs.value
  if (showLogs.value && activeStore.storeId) {
    cartLogs.value = await h5Api.listCartLogs(activeStore.storeId)
  }
}

async function updateQty(it: SharedCartItem, next: number) {
  cartStore.snapshot = await h5Api.updateCartItem(activeStore.storeId, it.id, next, cartStore.version)
}

async function remove(itemId: number) {
  cartStore.snapshot = await h5Api.removeCartItem(activeStore.storeId, itemId, cartStore.version)
}

async function openConfirm() {
  await cartStore.fetchCart().catch(() => {})
  if (oosItems.value.length > 0) {
    const first = oosItems.value[0]
    uni.showToast({ title: `「${first.product_name}」超出可配库存（仅剩 ${first.available_qty}），禁止发布`, icon: 'none' })
    return
  }
  if (moqViolationItems.value.length > 0) {
    const first = moqViolationItems.value[0]
    uni.showToast({ title: `「${first.product_name}」低于起订量 MOQ(${first.min_order_qty})，请调整后再发布`, icon: 'none' })
    return
  }
  if (caseViolationItems.value.length > 0) {
    const first = caseViolationItems.value[0]
    uni.showToast({ title: `「${first.product_name}」须按整箱(${first.case_pack_qty}件/箱)倍数配货`, icon: 'none' })
    return
  }
  confirmVisible.value = true
}

async function submitPicking() {
  if (submitting.value) return
  submitting.value = true
  try {
    await h5Api.submitPickingList(activeStore.storeId, remark.value.trim())
    confirmVisible.value = false
    uni.showToast({ title: '配货清单已发布并推送店长', icon: 'success' })
    remark.value = ''
    await cartStore.fetchCart()
    uni.redirectTo({ url: '/pages/picking/history' })
  } finally {
    submitting.value = false
  }
}

onMounted(() => {
  cartStore.fetchCart()
  unsub = hqWsClient.on('cart_updated', () => cartStore.fetchCart())
})
onUnmounted(() => unsub?.())
</script>

<style scoped lang="scss">
.body { padding: 18rpx 24rpx 40rpx; }
.sync-strip {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12rpx;
  padding: 14rpx 18rpx;
  background: var(--ds-bg-card);
  border: 1rpx solid var(--ds-border);
  border-radius: var(--ds-radius-md);
  margin-bottom: 14rpx;
}
.meta-left { min-width: 0; }
.meta-actions { display: flex; align-items: center; gap: 10rpx; flex-shrink: 0; }
.strip-btn {
  height: 56rpx;
  line-height: 56rpx;
  padding: 0 18rpx;
  font-size: 22rpx;
  font-weight: 600;
  color: var(--ds-primary);
  background: var(--ds-primary-light);
  border: none;
  border-radius: var(--ds-radius-sm);
  margin: 0;
}

.stage-strip {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6rpx;
  padding: 14rpx 18rpx;
  background: var(--ds-bg-card);
  border: 1rpx solid var(--ds-border);
  border-radius: var(--ds-radius-md);
  margin-bottom: 16rpx;
  font-size: 21rpx;
  color: var(--ds-text-muted);
}
.st-node { display: flex; align-items: center; gap: 6rpx; }
.st-num {
  width: 30rpx;
  height: 30rpx;
  border-radius: 50%;
  background: var(--ds-surface-muted);
  color: var(--ds-text-secondary);
  font-size: 19rpx;
  font-weight: 700;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}
.st-node.active .st-num { background: var(--ds-primary); color: #FFFFFF; }
.st-node.active .st-txt { color: var(--ds-primary); font-weight: 700; }
.st-arrow { color: var(--ds-border-strong); font-size: 24rpx; }

.logs-card { padding: 18rpx 22rpx; background: var(--ds-bg-subtle); }
.logs-title { display: block; font-size: 24rpx; font-weight: 700; color: var(--ds-text-primary); margin-bottom: 10rpx; }
.logs-empty { font-size: 22rpx; color: var(--ds-text-muted); }
.log-item { display: flex; justify-content: space-between; font-size: 22rpx; color: var(--ds-text-secondary); padding: 8rpx 0; border-top: 1rpx solid var(--ds-border); }
.log-time { color: var(--ds-text-muted); }
.empty-btn { width: 260rpx; margin: 24rpx auto 0; }
.head-link { font-size: 24rpx; font-weight: 600; color: var(--ds-primary); }

.cart-row {
  padding: 20rpx 22rpx;
  border-bottom: 1rpx solid var(--ds-border);
  border-left: 6rpx solid transparent;
}
.cart-row:last-child { border-bottom: none; }
.cart-row.oos { background: var(--ds-danger-bg); border-left-color: var(--ds-danger); }
.cart-row.warn { background: var(--ds-warning-bg); border-left-color: var(--ds-warning); }

.row-main { display: flex; gap: 16rpx; align-items: flex-start; }
.thumb-box { position: relative; width: 136rpx; height: 136rpx; border-radius: var(--ds-radius-md); overflow: hidden; border: 1rpx solid var(--ds-border); background: var(--ds-bg-subtle); flex-shrink: 0; }
.thumb { width: 100%; height: 100%; display: block; }
.thumb-oos { position: absolute; left: 6rpx; top: 6rpx; font-size: 18rpx; font-weight: 700; color: #FFFFFF; background: rgba(220, 76, 76, 0.94); padding: 2rpx 8rpx; border-radius: var(--ds-radius-sm); }
.info { flex: 1; min-width: 0; }
.title-row { display: flex; align-items: center; flex-wrap: wrap; gap: 8rpx; }
.name { font-size: 28rpx; font-weight: 700; color: var(--ds-text-primary); line-height: 1.35; word-break: break-all; }
.spec { display: block; font-size: 22rpx; color: var(--ds-text-secondary); margin-top: 6rpx; }
.rule-line { display: flex; flex-wrap: wrap; gap: 8rpx; margin-top: 10rpx; }
.rule-chip { font-size: 20rpx; color: var(--ds-text-secondary); background: var(--ds-bg-subtle); border: 1rpx solid var(--ds-border); padding: 2rpx 10rpx; border-radius: var(--ds-radius-sm); }
.price-chip { color: var(--ds-primary); background: var(--ds-primary-light); border-color: rgba(36, 87, 167, 0.2); font-weight: 700; }

.row-controls {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12rpx;
  margin-top: 16rpx;
  padding-top: 14rpx;
  border-top: 1rpx dashed var(--ds-border);
}
.subtotal-wrap { display: flex; align-items: baseline; gap: 8rpx; }
.sub-k { font-size: 22rpx; color: var(--ds-text-muted); }
.subtotal { font-size: 30rpx; font-weight: 700; color: var(--ds-text-primary); }
.stepper-ops { display: flex; align-items: center; gap: 12rpx; }
.del-btn {
  height: var(--ds-ctrl-h-sm);
  line-height: var(--ds-ctrl-h-sm);
  padding: 0 18rpx;
  font-size: 22rpx;
  font-weight: 600;
  color: var(--ds-danger);
  background: var(--ds-danger-bg);
  border: none;
  border-radius: var(--ds-radius-md);
  margin: 0;
}

.summary-card { padding: 24rpx; }
.sum-title { display: block; font-size: 28rpx; font-weight: 700; color: var(--ds-text-primary); margin-bottom: 14rpx; }
.sum-row { display: flex; justify-content: space-between; align-items: center; padding: 8rpx 0; font-size: 24rpx; }
.sum-k { color: var(--ds-text-secondary); }
.sum-v { color: var(--ds-text-primary); font-weight: 600; }
.sum-v.err { color: var(--ds-danger); }
.sum-row.total { border-top: 1rpx solid var(--ds-border); margin-top: 8rpx; padding-top: 14rpx; font-size: 28rpx; }
.sum-v.primary { color: var(--ds-primary); font-size: 34rpx; font-weight: 700; }
.remark-strip { margin-top: 18rpx; padding-top: 16rpx; border-top: 1rpx solid var(--ds-border); }
.remark-label { display: block; font-size: 23rpx; font-weight: 600; color: var(--ds-text-primary); margin-bottom: 10rpx; }
.remark-input { width: 100%; box-sizing: border-box; }

.bar-sum { display: flex; flex-direction: column; gap: 2rpx; }
.bar-top-line { display: flex; align-items: center; gap: 10rpx; }
.bar-count { font-size: 22rpx; color: var(--ds-text-secondary); }
.bar-warn { font-size: 20rpx; color: var(--ds-danger); font-weight: 700; }
.bar-amt { font-size: 36rpx; font-weight: 700; color: var(--ds-primary); line-height: 1.15; }
.bar-submit { width: 290rpx; margin: 0; }

.confirm-summary { background: var(--ds-bg-subtle); border: 1rpx solid var(--ds-border); border-radius: var(--ds-radius-md); padding: 16rpx 20rpx; display: flex; flex-direction: column; gap: 12rpx; }
.cs-row { display: flex; justify-content: space-between; gap: 16rpx; font-size: 24rpx; }
.cs-k { color: var(--ds-text-secondary); flex-shrink: 0; }
.cs-v { color: var(--ds-text-primary); font-weight: 600; text-align: right; }
.cs-v.primary { color: var(--ds-primary); }
.cs-v.total-v { font-size: 30rpx; font-weight: 700; }
</style>
