<template>
  <view class="checkout-page">
    <PageState :loading="loading" :error="errorMsg" @retry="loadPreview">
      <!-- 收货地址卡片（顶部细蓝条标识） -->
      <view class="b2b-card addr-card" @click="chooseAddress">
        <template v-if="selectedAddress">
          <view class="addr-top">
            <view class="recv-wrap">
              <text class="addr-badge">门店收货</text>
              <text class="recv">{{ selectedAddress.receiver_name }} {{ selectedAddress.receiver_mobile }}</text>
            </view>
            <text class="change-link">切换 &gt;</text>
          </view>
          <text class="addr-detail">
            {{ selectedAddress.province }}{{ selectedAddress.city }}{{ selectedAddress.district }}{{ selectedAddress.address }}
          </text>
        </template>
        <text v-else class="addr-empty">+ 请先添加门店收货地址 &gt;</text>
      </view>

      <!-- 配货批次与 16:00 截单提示 -->
      <view v-if="preview" class="cutoff-strip">
        <text class="cutoff-title">预计配货批次：{{ preview.dispatch_batch_date }}</text>
        <text class="cutoff-desc">
          每日截单 {{ preview.cutoff_time || '16:00:00' }}，{{ preview.is_after_cutoff ? '当前已过截单时间，付款后顺延至下一配送日' : '截单前完成支付计入当日配货批次' }}
        </text>
      </view>

      <!-- 商品与价格快照 -->
      <view v-if="preview" class="b2b-card">
        <view class="sec-head">
          <text class="sec-title">采购商品明细</text>
          <text class="sec-count b2b-num">共 {{ preview.items.length }} 项</text>
        </view>
        <view v-for="(it, idx) in preview.items" :key="idx" class="snap-row">
          <view class="snap-left">
            <text class="snap-name">{{ it.product_name }}</text>
            <text class="snap-spec">{{ it.sku_name }} · ¥{{ it.unit_price }} × {{ it.qty }}</text>
          </view>
          <text class="snap-sub b2b-num">¥{{ it.subtotal_amount }}</text>
        </view>
      </view>

      <!-- 费用与备注 -->
      <view v-if="preview" class="b2b-card b2b-num">
        <view class="amt-row"><text>商品总额</text><text>¥{{ preview.goods_amount }}</text></view>
        <view class="amt-row"><text>物流运费</text><text>¥{{ preview.freight_amount }}</text></view>
        <view class="amt-row"><text>优惠减免</text><text>-¥{{ preview.discount_amount }}</text></view>
        <view class="amt-row total">
          <text>应付实付金额</text>
          <text class="pay-val">¥{{ preview.payable_amount }}</text>
        </view>
      </view>

      <!-- 支付方式选择（微信支付 / 找人代付） -->
      <view class="b2b-card pay-method-card">
        <text class="sec-title">选择支付方式</text>
        <view class="pm-list">
          <view class="pm-item" :class="{ active: payMethod === 'WXPAY' }" @click="payMethod = 'WXPAY'">
            <view>
              <text class="pm-name">微信直接支付</text>
              <text class="pm-desc">店长本人使用微信支付即时完成结算</text>
            </view>
            <view class="pm-radio" :class="{ checked: payMethod === 'WXPAY' }" />
          </view>
          <view class="pm-item" :class="{ active: payMethod === 'PROXY' }" @click="payMethod = 'PROXY'">
            <view>
              <text class="pm-name">找人代付（财务/老板代付）</text>
              <text class="pm-desc">生成专属代付口令，转发给老板或财务完成支付</text>
            </view>
            <view class="pm-radio" :class="{ checked: payMethod === 'PROXY' }" />
          </view>
        </view>
      </view>

      <view class="b2b-card">
        <text class="sec-title">采购备注</text>
        <input v-model="buyerRemark" placeholder="选填：收货时间、卸货口要求等" class="remark-input" />
      </view>

      <!-- 底部固定提交栏 -->
      <view class="b2b-dock submit-dock">
        <view class="dock-left b2b-num">
          <text class="bar-label">应付实付 · 锁库 15 分钟</text>
          <view class="bar-amt-row">
            <text class="bar-yen">¥</text>
            <text class="bar-amt">{{ preview?.payable_amount || '0.00' }}</text>
          </view>
        </view>
        <button class="b2b-btn-primary submit-btn" :loading="submitting" @click="submitOrder">
          {{ payMethod === 'PROXY' ? '提交并发起代付' : '提交并微信支付' }}
        </button>
      </view>
    </PageState>
  </view>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { onLoad, onShow } from '@dcloudio/uni-app'
import { orderApi } from '@/api/order'
import { storeApi } from '@/api/store'
import type { StoreAddress } from '@/types/models'
import PageState from '@/components/PageState.vue'

const sourceType = ref<'CART' | 'PICKING_LIST'>('CART')
const cartItemIds = ref<number[]>([])
const pickingListId = ref(0)
const pickingVersion = ref(0)

const addresses = ref<StoreAddress[]>([])
const selectedAddress = ref<StoreAddress | null>(null)
const preview = ref<Awaited<ReturnType<typeof orderApi.preview>> | null>(null)
const buyerRemark = ref('')
const payMethod = ref<'WXPAY' | 'PROXY'>('WXPAY')
const loading = ref(false)
const submitting = ref(false)
const errorMsg = ref('')

async function loadAddresses() {
  addresses.value = await storeApi.listAddresses()
  if (!selectedAddress.value && addresses.value.length > 0) {
    selectedAddress.value = addresses.value.find((a) => a.is_default === 1) || addresses.value[0]
  }
}

async function loadPreview() {
  loading.value = true
  errorMsg.value = ''
  try {
    await loadAddresses()
    preview.value = await orderApi.preview({
      source_type: sourceType.value,
      cart_item_ids: sourceType.value === 'CART' ? cartItemIds.value : undefined,
      picking_list_id: sourceType.value === 'PICKING_LIST' ? pickingListId.value : undefined,
      address_id: selectedAddress.value?.id
    })
  } catch (e: unknown) {
    errorMsg.value = (e as Error).message
  } finally {
    loading.value = false
  }
}

function chooseAddress() {
  uni.navigateTo({ url: '/pages/address/list?select=1' })
}

async function submitOrder() {
  if (!selectedAddress.value) {
    uni.showToast({ title: '请先选择门店收货地址', icon: 'none' })
    return
  }
  if (submitting.value) return
  submitting.value = true
  try {
    const order = await orderApi.create({
      source_type: sourceType.value,
      cart_item_ids: sourceType.value === 'CART' ? cartItemIds.value : undefined,
      picking_list_id: sourceType.value === 'PICKING_LIST' ? pickingListId.value : undefined,
      picking_list_version: sourceType.value === 'PICKING_LIST' ? pickingVersion.value : undefined,
      address_id: selectedAddress.value.id,
      buyer_remark: buyerRemark.value.trim()
    })
    const target = payMethod.value === 'PROXY' ? `/pages/payment/proxy-pay?orderId=${order.id}` : `/pages/payment/wxpay?orderId=${order.id}`
    uni.redirectTo({ url: target })
  } finally {
    submitting.value = false
  }
}

onLoad((opts) => {
  sourceType.value = opts?.source === 'PICKING_LIST' ? 'PICKING_LIST' : 'CART'
  if (opts?.ids) {
    cartItemIds.value = String(opts.ids).split(',').map(Number).filter((n) => n > 0)
  }
  pickingListId.value = Number(opts?.pickingId || 0)
  pickingVersion.value = Number(opts?.version || 0)
  loadPreview()
})

onShow(() => {
  const picked = uni.getStorageSync('b2b_picked_address') as StoreAddress | null
  if (picked) {
    selectedAddress.value = picked
    uni.removeStorageSync('b2b_picked_address')
  }
})
</script>

<style scoped lang="scss">
.checkout-page { padding: 20rpx 20rpx calc(176rpx + constant(safe-area-inset-bottom));
  padding: 20rpx 20rpx calc(176rpx + env(safe-area-inset-bottom)); }
.addr-card { border-top: 6rpx solid var(--ds-primary); }
.addr-top { display: flex; justify-content: space-between; align-items: center; margin-bottom: 10rpx; }
.recv-wrap { display: flex; align-items: center; gap: 10rpx; }
.addr-badge {
  font-size: 19rpx;
  font-weight: 700;
  color: var(--ds-primary);
  background: var(--ds-primary-soft);
  padding: 2rpx 10rpx;
  border-radius: 6rpx;
}
.recv { font-size: 29rpx; font-weight: 700; color: var(--ds-text-primary); }
.change-link { font-size: 23rpx; color: var(--ds-primary); font-weight: 600; }
.addr-detail { font-size: 24rpx; color: var(--ds-text-secondary); line-height: 1.5; }
.addr-empty { font-size: 28rpx; color: var(--ds-primary); font-weight: 600; }

.cutoff-strip {
  background: var(--ds-primary-soft);
  border-radius: 16rpx;
  padding: 18rpx 22rpx;
  margin-bottom: 18rpx;
}
.cutoff-title { display: block; font-size: 26rpx; font-weight: 700; color: var(--ds-primary); }
.cutoff-desc { display: block; font-size: 22rpx; color: var(--ds-text-secondary); margin-top: 6rpx; line-height: 1.45; }

.sec-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 12rpx; }
.sec-title { display: block; font-size: 28rpx; font-weight: 700; color: var(--ds-text-primary); }
.sec-count { font-size: 22rpx; color: var(--ds-text-muted); }
.snap-row { display: flex; justify-content: space-between; gap: 16rpx; padding: 14rpx 0; border-bottom: 1rpx solid var(--ds-border); }
.snap-row:last-child { border-bottom: none; padding-bottom: 0; }
.snap-left { flex: 1; min-width: 0; }
.snap-name { display: block; font-size: 26rpx; font-weight: 600; color: var(--ds-text-primary); }
.snap-spec { display: block; font-size: 22rpx; color: var(--ds-text-secondary); margin-top: 4rpx; }
.snap-sub { font-size: 27rpx; font-weight: 700; color: var(--ds-text-primary); flex-shrink: 0; }

.amt-row { display: flex; justify-content: space-between; padding: 9rpx 0; font-size: 25rpx; color: var(--ds-text-secondary); }
.amt-row.total { border-top: 1rpx solid var(--ds-border); padding-top: 16rpx; margin-top: 6rpx; font-weight: 700; color: var(--ds-text-primary); font-size: 28rpx; }
.pay-val { color: var(--ds-primary); font-size: 36rpx; font-weight: 800; }

.remark-input {
  margin-top: 12rpx;
  background: var(--ds-surface-muted);
  border-radius: 12rpx;
  height: 76rpx;
  padding: 0 20rpx;
  font-size: 25rpx;
}

.submit-dock { display: flex; justify-content: space-between; align-items: center; gap: 16rpx; }
.bar-label { display: block; font-size: 21rpx; color: var(--ds-text-secondary); }
.bar-amt-row { display: flex; align-items: baseline; gap: 2rpx; }
.bar-yen { font-size: 24rpx; font-weight: 700; color: var(--ds-primary); }
.bar-amt { font-size: 38rpx; font-weight: 800; color: var(--ds-primary); line-height: 1.15; }
.submit-btn { width: 296rpx; margin: 0; height: 84rpx; line-height: 84rpx; }
.pm-list { display: flex; flex-direction: column; gap: 14rpx; margin-top: 14rpx; }
.pm-item { display: flex; justify-content: space-between; align-items: center; gap: 14rpx; padding: 18rpx 20rpx; border-radius: var(--ds-radius-md); border: 1.5rpx solid var(--ds-border); background: var(--ds-bg-subtle); }
.pm-item.active { border-color: var(--ds-primary); background: var(--ds-primary-light); }
.pm-name { display: block; font-size: 26rpx; font-weight: 700; color: var(--ds-text-primary); }
.pm-desc { display: block; font-size: 21rpx; color: var(--ds-text-secondary); margin-top: 4rpx; }
.pm-radio { width: 34rpx; height: 34rpx; border-radius: 50%; border: 3rpx solid var(--ds-border-strong); flex-shrink: 0; }
.pm-radio.checked { border-color: var(--ds-primary); background: var(--ds-primary); box-shadow: inset 0 0 0 6rpx #FFFFFF; }
</style>
