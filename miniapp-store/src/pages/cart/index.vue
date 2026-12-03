<template>
  <view class="cart-page b2b-fade-in">
    <view class="top-strip">
      <view class="top-left">
        <text class="cart-title">采购清单</text>
        <text class="ver-pill b2b-num">v{{ cartStore.version }} 实时同步</text>
      </view>
      <view class="top-actions">
        <text class="link-btn" @click="goPicking">总部配货单</text>
        <text v-if="items.length" class="link-btn danger" @click="batchRemoveChecked">删除所选</text>
      </view>
    </view>

    <view v-if="items.length > 0" class="source-summary-bar"><text class="ss-chip hq">总部配货 {{ hqItemCount }} 款</text><text class="ss-chip self">门店自选 {{ selfItemCount }} 款</text><text class="ss-iso">本店数据隔离保护中</text></view>

    <view class="list-wrap">
      <PageState
        :loading="cartStore.loading && items.length === 0"
        :error="errorMsg"
        :empty="!cartStore.loading && items.length === 0"
        empty-type="cart"
      empty-title="采购清单为空"
        empty-desc="去商城挑选门店常购商品，或查看总部推送的配货清单"
        @retry="loadCart"
      >
        <view class="cart-sheet">
          <view v-for="item in items" :key="item.id" class="cart-row" :class="{ oos: item.is_out_of_stock }">
            <view class="check-col" @click="toggleCheck(item.id)">
              <view class="checkbox" :class="{ checked: checkedIds.includes(item.id), disabled: item.is_out_of_stock }">
                <DsIcon v-if="checkedIds.includes(item.id)" name="check-plain" size="xs" color="#FFFFFF" />
              </view>
            </view>

            <DsProductThumb
              :src="item.cover_image"
              size="172rpx"
              :badge="item.is_out_of_stock ? '缺货' : item.is_whole_case_only ? `整箱${item.case_pack_qty}` : ''"
              :badge-tone="item.is_out_of_stock ? 'error' : 'primary'"
            />

            <view class="item-body">
              <view class="name-row"><text class="source-pill" :class="(item as any).source_type === 'HQ_PICKING' ? 'source-hq' : 'source-self'">{{ (item as any).source_type === 'HQ_PICKING' ? '总部配货' : '门店自选' }}</text><text class="name">{{ item.product_name }}</text></view>
              <text class="spec">{{ item.sku_name }}<text v-if="item.spec_text"> · {{ item.spec_text }}</text></text>

              <view v-if="item.is_out_of_stock || item.price_changed" class="badges">
                <text v-if="item.is_out_of_stock" class="badge-oos">库存不足(剩{{ item.available_qty }})</text>
                <text v-if="item.price_changed" class="badge-warn">协议价已更新</text>
              </view>

              <view class="line-subtotal-row b2b-num"><text class="sub-lbl">小计</text><text class="sub-val">¥{{ (Number(item.unit_price || 0) * item.qty).toFixed(2) }}</text><text class="row-del-link" @click.stop="confirmRemoveItem(item)">删除</text></view>
              <view class="price-qty-row">
                <PriceDisplay
                  :final-price="item.unit_price"
                  :retail-price="item.retail_price"
                  :price-source="item.price_source"
                />
                <DsQtyStepper
                  :model-value="item.qty"
                  :min-order-qty="item.min_order_qty || 1"
                  :case-pack-qty="item.case_pack_qty || 1"
                  :whole-case-only="Boolean(item.is_whole_case_only)"
                  :max="item.available_qty"
                  :disabled="item.is_out_of_stock"
                  @change="(next) => updateItemQty(item, next)"
                  @below-min="() => confirmRemoveItem(item)"
                />
              </view>
            </view>
          </view>
        </view>
      </PageState>
    </view>

    <!-- 现代采购商城底部固定结算栏 -->
    <view v-if="items.length > 0" class="b2b-dock checkout-dock">
      <view class="all-check" @click="toggleAll">
        <view class="checkbox" :class="{ checked: isAllChecked }">
          <DsIcon v-if="isAllChecked" name="check-plain" size="xs" color="#FFFFFF" />
        </view>
        <text class="all-label">全选</text>
      </view>

      <view class="totals b2b-num">
        <text class="tot-qty">已选 {{ selectedQty }} 件</text>
        <view class="tot-amt-row">
          <text class="tot-prefix">合计</text>
          <text class="tot-yen">¥</text>
          <text class="tot-amt">{{ selectedAmount }}</text>
        </view>
      </view>

      <button class="b2b-btn-primary settle-btn" :disabled="selectedValidIds.length === 0" @click="goCheckout">
        去结算 ({{ selectedValidIds.length }})
      </button>
    </view>
  </view>
</template>

<script setup lang="ts">
import DsIcon from '@/components/DsIcon.vue'
import { computed, onUnmounted, ref } from 'vue'
import { onPullDownRefresh, onShow } from '@dcloudio/uni-app'
import { cartApi } from '@/api/cart'
import { useCartStore } from '@/stores/cart'
import { storeWsClient } from '@/utils/wsClient'
import type { CartItem } from '@/types/models'
import PageState from '@/components/PageState.vue'
import PriceDisplay from '@/components/PriceDisplay.vue'
import DsProductThumb from '@/components/DsProductThumb.vue'
import DsQtyStepper from '@/components/DsQtyStepper.vue'

const cartStore = useCartStore()
const errorMsg = ref('')
const checkedIds = ref<number[]>([])
let unsubCart: (() => void) | null = null
let unsubConn: (() => void) | null = null

const items = computed(() => cartStore.items)
const hqItemCount = computed(() => items.value.filter((i) => (i as any).source_type === 'HQ_PICKING').length)
const selfItemCount = computed(() => items.value.length - hqItemCount.value)
const validItems = computed(() => items.value.filter((i) => !i.is_out_of_stock))
const selectedValidIds = computed(() => checkedIds.value.filter((id) => validItems.value.some((i) => i.id === id)))
const isAllChecked = computed(() => validItems.value.length > 0 && selectedValidIds.value.length === validItems.value.length)

const selectedQty = computed(() =>
  items.value.filter((i) => selectedValidIds.value.includes(i.id)).reduce((s, i) => s + i.qty, 0)
)
const selectedAmount = computed(() =>
  items.value
    .filter((i) => selectedValidIds.value.includes(i.id))
    .reduce((s, i) => s + i.qty * Number(i.unit_price), 0)
    .toFixed(2)
)

async function loadCart() {
  errorMsg.value = ''
  try {
    const snap = await cartStore.fetchCart()
    checkedIds.value = snap.items.filter((i) => !i.is_out_of_stock).map((i) => i.id)
  } catch (e: unknown) {
    errorMsg.value = (e as Error).message
  } finally {
    uni.stopPullDownRefresh()
  }
}

function toggleCheck(id: number) {
  const item = items.value.find((i) => i.id === id)
  if (!item || item.is_out_of_stock) {
    uni.showToast({ title: '缺货商品禁止结算，请移除或等待补货', icon: 'none' })
    return
  }
  const idx = checkedIds.value.indexOf(id)
  if (idx >= 0) checkedIds.value.splice(idx, 1)
  else checkedIds.value.push(id)
}

function toggleAll() {
  checkedIds.value = isAllChecked.value ? [] : validItems.value.map((i) => i.id)
}

async function updateItemQty(item: CartItem, next: number) {
  cartStore.snapshot = await cartApi.updateItem(item.id, next, cartStore.version)
  cartStore.syncBadge()
}

function confirmRemoveItem(item: CartItem) {
  uni.showModal({
    title: '确认移除',
    content: `低于起订量(${item.min_order_qty})，是否从采购清单移除该商品？`,
    success: async (res) => {
      if (res.confirm) {
        cartStore.snapshot = await cartApi.removeItem(item.id, cartStore.version)
        cartStore.syncBadge()
        checkedIds.value = checkedIds.value.filter((id) => id !== item.id)
      }
    }
  })
}

function batchRemoveChecked() {
  if (!checkedIds.value.length) return
  uni.showModal({
    title: '批量移除确认',
    content: `确定移除选中的 ${checkedIds.value.length} 项商品吗？`,
    success: async (res) => {
      if (!res.confirm) return
      for (const id of [...checkedIds.value]) {
        cartStore.snapshot = await cartApi.removeItem(id, cartStore.version)
      }
      checkedIds.value = []
    }
  })
}

function goPicking() {
  uni.navigateTo({ url: '/pages/picking/list' })
}

function goCheckout() {
  if (!selectedValidIds.value.length) return
  uni.navigateTo({
    url: `/pages/order/checkout?source=CART&ids=${selectedValidIds.value.join(',')}`
  })
}

onShow(() => {
  loadCart()
  storeWsClient.connect()
  if (!unsubCart) {
    unsubCart = storeWsClient.on('cart_updated', () => loadCart())
  }
  if (!unsubConn) {
    unsubConn = storeWsClient.on('ws:connected', async () => {
      const check = await cartApi.syncCheck(cartStore.version)
      if (check.changed && check.cart) cartStore.snapshot = check.cart
    })
  }
})

onPullDownRefresh(() => loadCart())
onUnmounted(() => {
  unsubCart?.()
  unsubConn?.()
})
</script>

<style scoped lang="scss">
.cart-page { padding-bottom: calc(168rpx + constant(safe-area-inset-bottom));
  padding-bottom: calc(168rpx + env(safe-area-inset-bottom)); }
.top-strip {
  position: sticky;
  top: 0;
  z-index: 20;
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 20rpx 24rpx;
  background: var(--ds-bg-card);
  border-bottom: 1rpx solid var(--ds-border);
}
.top-left { display: flex; align-items: center; gap: 12rpx; }
.cart-title { font-size: 32rpx; font-weight: 700; color: var(--ds-text-primary); }
.ver-pill {
  font-size: 20rpx;
  color: var(--ds-success);
  background: var(--ds-success-bg);
  padding: 3rpx 12rpx;
  border-radius: 999rpx;
  font-weight: 600;
}
.top-actions { display: flex; gap: 22rpx; }
.link-btn { font-size: 24rpx; color: var(--ds-primary); font-weight: 600; }
.link-btn.danger { color: var(--ds-error); }

.list-wrap { padding: 20rpx; }
.cart-sheet {
  background: var(--ds-bg-card);
  border-radius: 20rpx;
  overflow: hidden;
  box-shadow: var(--ds-shadow-xs);
}
.cart-row {
  display: flex;
  gap: 16rpx;
  align-items: flex-start;
  padding: 22rpx 20rpx;
  border-bottom: 1rpx solid var(--ds-border);
}
.cart-row:last-child { border-bottom: none; }
.cart-row.oos { background: var(--ds-danger-bg); }
.check-col { padding-top: 66rpx; }
.checkbox {
  width: 40rpx;
  height: 40rpx;
  border-radius: 50%;
  border: 2.5rpx solid var(--ds-border-strong);
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 22rpx;
  font-weight: 700;
  color: #FFFFFF;
}
.checkbox.checked { background: var(--ds-primary); border-color: var(--ds-primary); }
.checkbox.disabled { background: var(--ds-surface-muted); border-color: var(--ds-border); }

.item-body { flex: 1; min-width: 0; }
.name-row { display: flex; align-items: flex-start; gap: 8rpx; }
.source-pill { font-size: 18rpx; font-weight: 700; padding: 3rpx 10rpx; border-radius: 6rpx; flex-shrink: 0; margin-top: 4rpx; }
.source-hq { background: var(--ds-primary-soft); color: var(--ds-primary); }
.source-self { background: var(--ds-surface-muted); color: var(--ds-text-secondary); }
.name {
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
  font-size: 27rpx;
  font-weight: 600;
  color: var(--ds-text-primary);
  line-height: 1.38;
}
.spec { display: block; font-size: 22rpx; color: var(--ds-text-secondary); margin: 6rpx 0 10rpx; }
.badges { display: flex; gap: 8rpx; margin-bottom: 10rpx; flex-wrap: wrap; }
.badge-oos { background: var(--ds-error-bg); color: var(--ds-error); font-size: 20rpx; padding: 2rpx 10rpx; border-radius: 6rpx; font-weight: 600; }
.badge-warn { background: var(--ds-warning-bg); color: var(--ds-warning); font-size: 20rpx; padding: 2rpx 10rpx; border-radius: 6rpx; }
.price-qty-row { display: flex; justify-content: space-between; align-items: flex-end; gap: 12rpx; }

.checkout-dock {
  bottom: var(--window-bottom, 0px); display: flex; align-items: center; justify-content: space-between; gap: 16rpx; }
.all-check { display: flex; align-items: center; gap: 10rpx; }
.all-label { font-size: 26rpx; font-weight: 600; color: var(--ds-text-primary); }
.totals { flex: 1; text-align: right; }
.tot-qty { display: block; font-size: 21rpx; color: var(--ds-text-secondary); }
.tot-amt-row { display: flex; align-items: baseline; justify-content: flex-end; gap: 4rpx; }
.tot-prefix { font-size: 22rpx; color: var(--ds-text-secondary); }
.tot-yen { font-size: 24rpx; font-weight: 700; color: var(--ds-primary); }
.tot-amt { font-size: 38rpx; font-weight: 800; color: var(--ds-primary); line-height: 1.1; }
.settle-btn { width: 248rpx; margin: 0; height: 82rpx; line-height: 82rpx; font-size: 27rpx; }
.line-subtotal-row { display: flex; align-items: baseline; justify-content: flex-end; gap: 6rpx; margin-top: 8rpx; }
.sub-lbl { font-size: 20rpx; color: var(--ds-text-muted); }
.sub-val { font-size: 25rpx; font-weight: 700; color: var(--ds-primary); }
.source-summary-bar { display: flex; align-items: center; gap: 12rpx; padding: 14rpx 28rpx; background: #F5F8FD; border-bottom: 1rpx solid var(--ds-border); }
.ss-chip { font-size: 21rpx; font-weight: 600; padding: 4rpx 14rpx; border-radius: 999rpx; }
.ss-chip.hq { background: #E6F0FC; color: #2457A7; }
.ss-chip.self { background: #ECFDF3; color: #067647; }
.ss-iso { margin-left: auto; font-size: 20rpx; color: var(--ds-text-muted); }
.row-del-link { margin-left: 16rpx; font-size: 22rpx; color: #DC3E42; font-weight: 500; }
</style>
