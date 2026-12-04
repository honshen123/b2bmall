<template>
  <view class="picking-page b2b-safe-page">
    <!-- 顶部状态筛选与门店自选购物车协同入口 -->
    <view class="pick-topbar">
      <view class="pick-tabs">
        <text class="pick-tab" :class="{ active: statusFilter === 'ALL' }" @click="statusFilter = 'ALL'">全部 ({{ lists.length }})</text>
        <text class="pick-tab" :class="{ active: statusFilter === 'PENDING' }" @click="statusFilter = 'PENDING'">待确认 ({{ pendingCount }})</text>
        <text class="pick-tab" :class="{ active: statusFilter === 'CONFIRMED' }" @click="statusFilter = 'CONFIRMED'">已确认</text>
      </view>
      <text class="cart-link" @click="goCart">自选购物车 ›</text>
    </view>
    <PageState
      :loading="loading && lists.length === 0"
      :error="errorMsg"
      :empty="!loading && filteredLists.length === 0"
      empty-type="picking"
      empty-title="暂无总部配货清单"
      empty-desc="总部配货中心为您生成配货单后将自动同步至此"
      @retry="loadLists"
    >
      <view v-for="pl in filteredLists" :key="pl.id" class="pl-card">
        <!-- 顶部带淡底色的单据头区（打破通体白底单调感） -->
        <view class="pl-header">
          <view>
            <view class="pl-title-row">
              <text class="pl-no b2b-num">{{ pl.list_no }}</text>
              <text class="ver-pill">v{{ pl.version }}</text>
            </view>
            <text class="pl-meta">更新于 {{ pl.updated_at }}</text>
          </view>
          <DsStatusTag
            :status="pl.need_reconfirm ? 'WAIT_RECONFIRM' : pl.status"
            group="picking"
            :label="pl.need_reconfirm ? '总部替换·待重确认' : ''"
          />
        </view>

        <view class="pl-body">
          <view v-if="pl.need_reconfirm" class="alert-bar warn">
            总部已替换缺货商品，请核对下方标记项并点击「确认替换方案」后方可结算。
          </view>

          <view class="rule-strip">
            单价与 SKU 由总部锁定（只读）；门店仅可调整清单内数量或删除，不可自增清单外商品。
          </view>

          <!-- 商品明细行 -->
          <view v-for="item in pl.items" :key="item.id" class="item-row" :class="{ oos: item.is_out_of_stock }">
            <DsProductThumb
              :src="item.cover_image"
              size="136rpx"
              :badge="item.is_out_of_stock ? '缺货' : item.is_replaced ? '已替换' : ''"
              :badge-tone="item.is_out_of_stock ? 'error' : 'warning'"
            />
            <view class="item-main">
              <view class="item-name-row"><text class="hq-badge">总部配货</text><text class="item-name">{{ item.product_name }}</text></view>
              <text class="item-sku">{{ item.sku_name }} · 单价 ¥{{ item.unit_price }} (锁定)</text>
              <view class="rule-tags">
                <text class="r-tag">MOQ {{ item.min_order_qty }}</text>
                <text v-if="item.is_whole_case_only" class="r-tag">整箱 {{ item.case_pack_qty }}</text>
                <text v-if="item.is_replaced" class="r-tag tag-warn">替换自 {{ item.replaced_from_sku_name || '原缺货品' }}</text>
                <text v-if="item.is_out_of_stock" class="r-tag tag-err">剩 {{ item.available_qty }} · 禁止结算</text>
              </view>
              <view class="qty-bar">
                <text class="subtotal b2b-num">¥{{ (item.qty * Number(item.unit_price)).toFixed(2) }}</text>
                <view class="ops">
                  <DsQtyStepper
                    :model-value="item.qty"
                    :min-order-qty="item.min_order_qty || 1"
                    :case-pack-qty="item.case_pack_qty || 1"
                    :whole-case-only="Boolean(item.is_whole_case_only)"
                    :max="item.available_qty"
                    :disabled="item.is_out_of_stock"
                    @change="(next) => submitQty(pl, item, next)"
                    @below-min="() => removeItem(pl, item)"
                  />
                  <text class="del-btn" @click="removeItem(pl, item)">移除</text>
                </view>
              </view>
            </view>
          </view>
        </view>

        <!-- 底部结算汇总区 -->
        <view class="pl-footer">
          <view class="sum-col">
            <text class="sum-meta">共 {{ pl.items.length }} 种 / {{ totalQty(pl) }} 件</text>
            <view class="sum-amt-row b2b-num">
              <text class="sum-yen">¥</text>
              <text class="sum-amt">{{ pl.total_amount }}</text>
            </view>
          </view>
          <button
            v-if="pl.need_reconfirm"
            class="b2b-btn-outline act-btn"
            @click="confirmReplacement(pl)"
          >
            确认替换方案
          </button>
          <button
            v-else
            class="b2b-btn-primary act-btn"
            :disabled="hasOutOfStock(pl) || pl.status === 'CONVERTED'"
            @click="goCheckout(pl)"
          >
            {{ hasOutOfStock(pl) ? '含缺货项禁止结算' : '确认并去结算' }}
          </button>
        </view>
      </view>
    </PageState>
  </view>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { onPullDownRefresh, onShow } from '@dcloudio/uni-app'
import { cartApi } from '@/api/cart'
import type { PickingList, PickingListItem } from '@/types/models'
import PageState from '@/components/PageState.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'
import DsProductThumb from '@/components/DsProductThumb.vue'
import DsQtyStepper from '@/components/DsQtyStepper.vue'

const lists = ref<PickingList[]>([])
const loading = ref(false)
const errorMsg = ref('')
const statusFilter = ref<'ALL' | 'PENDING' | 'CONFIRMED'>('ALL')

const pendingCount = computed(() =>
  lists.value.filter((pl) => pl.need_reconfirm || pl.status === 'SUBMITTED' || pl.status === 'WAIT_RECONFIRM' || pl.status === 'DRAFT').length
)

const filteredLists = computed(() => {
  if (statusFilter.value === 'PENDING') {
    return lists.value.filter((pl) => pl.need_reconfirm || pl.status === 'SUBMITTED' || pl.status === 'WAIT_RECONFIRM' || pl.status === 'DRAFT')
  }
  if (statusFilter.value === 'CONFIRMED') {
    return lists.value.filter((pl) => !pl.need_reconfirm && (pl.status === 'CONFIRMED' || pl.status === 'CONVERTED'))
  }
  return lists.value
})

function goCart() {
  uni.switchTab({ url: '/pages/cart/index' })
}

function hasOutOfStock(pl: PickingList) { return pl.items.some((i) => i.is_out_of_stock) }
function totalQty(pl: PickingList) { return pl.items.reduce((s, i) => s + i.qty, 0) }

async function loadLists() {
  loading.value = true
  errorMsg.value = ''
  try {
    lists.value = await cartApi.listPickingLists()
  } catch (e: unknown) {
    errorMsg.value = (e as Error).message
  } finally {
    loading.value = false
    uni.stopPullDownRefresh()
  }
}

async function submitQty(pl: PickingList, item: PickingListItem, next: number) {
  await cartApi.adjustPickingItem(pl.id, item.id, next, pl.version)
  await loadLists()
}

function removeItem(pl: PickingList, item: PickingListItem) {
  uni.showModal({
    title: '删除配货商品',
    content: `确定从本配货单移除「${item.product_name}」？`,
    success: async (res) => {
      if (!res.confirm) return
      await cartApi.removePickingItem(pl.id, item.id, pl.version)
      await loadLists()
    }
  })
}

async function confirmReplacement(pl: PickingList) {
  await cartApi.confirmPickingReplacement(pl.id, pl.version)
  uni.showToast({ title: '已确认总部替换', icon: 'success' })
  await loadLists()
}

function goCheckout(pl: PickingList) {
  if (hasOutOfStock(pl)) return uni.showToast({ title: '缺货商品禁止结算', icon: 'none' })
  uni.navigateTo({ url: `/pages/order/checkout?source=PICKING_LIST&pickingId=${pl.id}&version=${pl.version}` })
}

onMounted(loadLists)
onShow(loadLists)
onPullDownRefresh(loadLists)
</script>

<style scoped lang="scss">
.picking-page { padding: 20rpx 24rpx 48rpx; }
.pl-card {
  background: var(--ds-bg-card);
  border: 1rpx solid var(--ds-border);
  border-radius: 20rpx;
  overflow: hidden;
  margin-bottom: 20rpx;
  box-shadow: var(--ds-shadow-xs);
}
.pl-header {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  padding: 20rpx 24rpx;
  background: var(--ds-bg-subtle);
  border-bottom: 1rpx solid var(--ds-border);
}
.pl-title-row { display: flex; align-items: center; gap: 10rpx; }
.pl-no { font-size: 29rpx; font-weight: 700; color: var(--ds-text-primary); }
.ver-pill {
  font-size: 19rpx;
  font-weight: 700;
  color: var(--ds-primary);
  background: var(--ds-primary-soft);
  padding: 2rpx 10rpx;
  border-radius: 6rpx;
}
.pl-meta { display: block; font-size: 21rpx; color: var(--ds-text-muted); margin-top: 4rpx; }
.pl-body { padding: 18rpx 24rpx 4rpx; }
.alert-bar.warn {
  background: var(--ds-warning-bg);
  border: 1rpx solid #FDE68A;
  color: var(--ds-warning);
  font-size: 22rpx;
  padding: 14rpx 16rpx;
  border-radius: 12rpx;
  margin-bottom: 14rpx;
  line-height: 1.5;
}
.rule-strip {
  background: var(--ds-bg-subtle);
  border-left: 6rpx solid var(--ds-primary);
  color: var(--ds-text-secondary);
  font-size: 21rpx;
  padding: 12rpx 16rpx;
  border-radius: 8rpx;
  margin-bottom: 12rpx;
  line-height: 1.45;
}
.item-row {
  display: flex;
  gap: 18rpx;
  padding: 20rpx 0;
  border-bottom: 1rpx solid var(--ds-border);
}
.item-row:last-child { border-bottom: none; }
.item-main { flex: 1; min-width: 0; }
.item-name { display: block; font-size: 27rpx; font-weight: 600; color: var(--ds-text-primary); line-height: 1.35; }
.item-sku { display: block; font-size: 22rpx; color: var(--ds-text-secondary); margin-top: 6rpx; }
.rule-tags { display: flex; flex-wrap: wrap; gap: 8rpx; margin: 10rpx 0; }
.r-tag {
  font-size: 20rpx;
  padding: 2rpx 10rpx;
  border-radius: 6rpx;
  background: var(--ds-bg-subtle);
  color: var(--ds-text-secondary);
  border: 1rpx solid var(--ds-border);
}
.tag-warn { background: var(--ds-warning-bg); color: var(--ds-warning); border-color: #FDE68A; }
.tag-err { background: var(--ds-error-bg); color: var(--ds-error); border-color: #FECACA; font-weight: 600; }
.qty-bar { display: flex; justify-content: space-between; align-items: center; margin-top: 12rpx; gap: 12rpx; }
.subtotal { font-size: 28rpx; font-weight: 700; color: var(--ds-text-primary); }
.ops { display: flex; align-items: center; gap: 16rpx; }
.del-btn { font-size: 22rpx; color: var(--ds-error); font-weight: 600; }
.pl-footer {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 18rpx 24rpx;
  background: var(--ds-bg-subtle);
  border-top: 1rpx solid var(--ds-border);
}
.sum-meta { display: block; font-size: 21rpx; color: var(--ds-text-secondary); }
.sum-amt-row { display: flex; align-items: baseline; margin-top: 4rpx; }
.sum-yen { font-size: 22rpx; font-weight: 700; color: var(--ds-primary); margin-right: 2rpx; }
.sum-amt { font-size: 36rpx; font-weight: 700; color: var(--ds-primary); }
.act-btn { padding: 0 32rpx; height: 76rpx; line-height: 76rpx; margin: 0; font-size: 26rpx; }
.pick-topbar { display: flex; justify-content: space-between; align-items: center; padding: 16rpx 24rpx; background: var(--ds-bg-card); border-bottom: 1rpx solid var(--ds-border); margin-bottom: 18rpx; }
.pick-tabs { display: flex; gap: 14rpx; }
.pick-tab { font-size: 24rpx; color: var(--ds-text-secondary); padding: 8rpx 18rpx; border-radius: 999rpx; background: var(--ds-surface-muted); font-weight: 500; }
.pick-tab.active { background: var(--ds-primary); color: #FFFFFF; font-weight: 600; }
.cart-link { font-size: 24rpx; color: var(--ds-primary); font-weight: 600; }
.item-name-row { display: flex; align-items: center; gap: 8rpx; flex-wrap: wrap; }
.hq-badge { font-size: 20rpx; font-weight: 600; color: var(--ds-primary); background: var(--ds-primary-soft); padding: 2rpx 10rpx; border-radius: 6rpx; flex-shrink: 0; }

/* 移动端底部安全区域统一兜底 */
page { padding-bottom: constant(safe-area-inset-bottom); padding-bottom: env(safe-area-inset-bottom); }
</style>
