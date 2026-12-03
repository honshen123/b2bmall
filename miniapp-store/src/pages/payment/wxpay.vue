<template>
  <view class="pay-page b2b-fade-in">
    <PageState :loading="loading" :error="errorMsg" :empty="!loading && !order" @retry="loadOrder">
      <template v-if="order">
        <!-- 支付成功状态视图 -->
        <view v-if="paySuccess" class="pay-success-card b2b-modal-in">
          <view class="ok-circle"><DsIcon name="check-plain" size="lg" color="#FFFFFF" /></view>
          <text class="ok-title">微信支付成功</text>
          <text class="ok-amt b2b-num">¥{{ order.payable_amount }}</text>
          <text class="ok-desc">订单 {{ order.order_no }} 已确认入账，系统已自动推送至聚水潭 ERP 安排仓库配货出库。</text>
          <view class="ok-actions">
            <button class="b2b-btn-primary ok-btn" @click="goOrderDetail">查看订单详情</button>
            <button class="b2b-btn-outline ok-btn" @click="goHome">返回采购首页</button>
          </view>
        </view>

        <template v-else>
        <!-- 现代收银台金额聚焦区 -->
        <view class="cashier-hero b2b-num">
          <text class="label">订单应付金额</text>
          <view class="amt-line">
            <text class="yen">¥</text>
            <text class="amount">{{ order.payable_amount }}</text>
          </view>
          <text class="order-no">订单编号 {{ order.order_no }}</text>
          <view v-if="order.pay_expire_at" class="expire-pill">
            库存已锁定 · 请于 {{ order.pay_expire_at }} 前完成支付
          </view>
        </view>

        <!-- 支付方式选择列表 -->
        <view class="b2b-card method-card">
          <text class="sec-title">选择支付方式</text>

          <view class="method-row" :class="{ active: payMode === 'WXPAY' }" @click="payMode = 'WXPAY'">
            <view class="m-icon wx">微</view>
            <view class="m-info">
              <text class="m-name">微信安全支付</text>
              <text class="m-sub">实时入账，支付成功后自动推送聚水潭 ERP 安排出库</text>
            </view>
            <view class="radio" :class="{ checked: payMode === 'WXPAY' }" />
          </view>

          <view class="method-row" :class="{ active: payMode === 'PROXY' }" @click="payMode = 'PROXY'">
            <view class="m-icon proxy">代</view>
            <view class="m-info">
              <text class="m-name">找老板 / 财务微信代付</text>
              <text class="m-sub">生成 15 分钟有效代付链接，金额由服务端锁定防篡改</text>
            </view>
            <view class="radio" :class="{ checked: payMode === 'PROXY' }" />
          </view>
        </view>

        <view v-if="proxySharePath" class="b2b-card share-card">
          <text class="share-title">代付链接已生成{{ proxyExpireAt ? `（截止 ${proxyExpireAt}）` : '（有效期 15 分钟）' }}</text>
          <text class="share-sub">点击下方按钮直接发送给老板或财务微信完成付款</text>
          <button class="b2b-btn-primary share-btn" open-type="share">立即转发给微信好友 / 财务代付</button>
        </view>

        <text class="safe-tip">支付结果以微信支付服务端验签回调为准，请勿重复支付。</text>

        <!-- 底部清晰固定支付操作栏 -->
        <view class="b2b-dock pay-dock">
          <button
            v-if="payMode === 'WXPAY'"
            class="b2b-btn-primary wx-submit"
            :loading="paying"
            @click="handleWxPay"
          >
            立即微信支付 ¥{{ order.payable_amount }}
          </button>
          <button
            v-else
            class="b2b-btn-primary proxy-submit"
            :loading="creatingProxy"
            @click="handleCreateProxyPay"
          >
            生成微信代付链接 ¥{{ order.payable_amount }}
          </button>
        </view>
        </template>
      </template>
    </PageState>
  </view>
</template>

<script setup lang="ts">
import DsIcon from '@/components/DsIcon.vue'
import { ref } from 'vue'
import { onLoad, onShareAppMessage } from '@dcloudio/uni-app'
import { orderApi } from '@/api/order'
import type { OrderRecord } from '@/types/models'
import PageState from '@/components/PageState.vue'

const orderId = ref(0)
const order = ref<OrderRecord | null>(null)
const payMode = ref<'WXPAY' | 'PROXY'>('WXPAY')
const loading = ref(false)
const paying = ref(false)
const creatingProxy = ref(false)
const errorMsg = ref('')
const proxySharePath = ref('')
const proxyExpireAt = ref('')
const paySuccess = ref(false)

function goOrderDetail() {
  if (!order.value) return
  uni.redirectTo({ url: `/pages/order/detail?id=${order.value.id}` })
}

function goHome() {
  uni.switchTab({ url: '/pages/home/index' })
}

async function loadOrder() {
  loading.value = true
  errorMsg.value = ''
  try {
    order.value = await orderApi.detail(orderId.value)
  } catch (e: unknown) {
    errorMsg.value = (e as Error).message
  } finally {
    loading.value = false
  }
}

async function pollServerPaymentStatus(outTradeNo: string): Promise<boolean> {
  for (let i = 0; i < 12; i++) {
    const status = await orderApi.queryPaymentStatus(outTradeNo)
    if (status.pay_status === 'PAID') return true
    await new Promise((r) => setTimeout(r, 2000))
  }
  return false
}

function handleWxPay() {
  if (!order.value || paying.value) return
  paying.value = true
  uni.login({
    provider: 'weixin',
    success: async (loginRes) => {
      try {
        const res = await orderApi.initiateWxPay(order.value!.id, loginRes.code)
        const p = res.pay_params
        uni.requestPayment({
          provider: 'wxpay',
          timeStamp: p.timeStamp,
          nonceStr: p.nonceStr,
          package: p.package,
          signType: p.signType,
          paySign: p.paySign,
          success: async () => {
            uni.showLoading({ title: '正在核验微信支付入账...' })
            const confirmed = await pollServerPaymentStatus(res.out_trade_no)
            uni.hideLoading()
            if (confirmed) {
              uni.showToast({ title: '支付成功', icon: 'success' })
              paySuccess.value = true
            } else {
              uni.showModal({
                title: '支付结果确认中',
                content: '微信支付回调处理中，请稍后在订单详情刷新查看最终状态。',
                showCancel: false,
                success: () => paySuccess.value = true
              })
            }
          },
          fail: () => {
            uni.showToast({ title: '支付未完成，可重试或切换找人代付', icon: 'none' })
          },
          complete: () => {
            paying.value = false
          }
        })
      } catch {
        paying.value = false
      }
    },
    fail: () => {
      paying.value = false
      uni.showToast({ title: '微信授权失败', icon: 'none' })
    }
  })
}

async function handleCreateProxyPay() {
  if (!order.value || creatingProxy.value) return
  creatingProxy.value = true
  try {
    const res = await orderApi.createProxyPay(order.value.id)
    proxySharePath.value = res.share_path
    proxyExpireAt.value = res.expire_at || '' || `/pages/payment/proxy-pay?token=${res.token}`
    uni.showToast({ title: '代付链接已生成，请点击转发', icon: 'success' })
  } finally {
    creatingProxy.value = false
  }
}

onShareAppMessage(() => ({
  title: `请帮我代付门店订货单 ¥${order.value?.payable_amount || ''}`,
  path: proxySharePath.value || `/pages/order/detail?id=${orderId.value}`
}))

onLoad((opts) => {
  orderId.value = Number(opts?.orderId || 0)
  if (orderId.value > 0) loadOrder()
})
</script>

<style scoped lang="scss">
.pay-page { padding: 24rpx 20rpx 164rpx; }
.cashier-hero {
  text-align: center;
  padding: 44rpx 24rpx 36rpx;
}
.label { display: block; font-size: 25rpx; color: var(--ds-text-secondary); }
.amt-line { display: flex; justify-content: center; align-items: baseline; margin: 14rpx 0 12rpx; }
.yen { font-size: 34rpx; font-weight: 700; color: var(--ds-text-primary); margin-right: 4rpx; }
.amount { font-size: 68rpx; font-weight: 800; color: var(--ds-text-primary); letter-spacing: -1rpx; line-height: 1.1; }
.order-no { display: block; font-size: 23rpx; color: var(--ds-text-muted); }
.expire-pill {
  display: inline-block;
  margin-top: 16rpx;
  font-size: 21rpx;
  font-weight: 600;
  color: var(--ds-warning);
  background: var(--ds-warning-bg);
  padding: 6rpx 20rpx;
  border-radius: 999rpx;
}

.method-card { padding: 24rpx; }
.sec-title { display: block; font-size: 27rpx; font-weight: 700; color: var(--ds-text-primary); margin-bottom: 16rpx; }
.method-row {
  display: flex;
  align-items: center;
  gap: 18rpx;
  padding: 22rpx 18rpx;
  border: 1.5rpx solid var(--ds-border);
  border-radius: 16rpx;
  margin-bottom: 14rpx;
}
.method-row:last-child { margin-bottom: 0; }
.method-row.active { border-color: var(--ds-primary); background: var(--ds-primary-soft); }
.m-icon {
  width: 64rpx;
  height: 64rpx;
  border-radius: 16rpx;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 28rpx;
  font-weight: 800;
  color: #FFFFFF;
  flex-shrink: 0;
}
.m-icon.wx { background: var(--ds-success); }
.m-icon.proxy { background: var(--ds-primary); }
.m-info { flex: 1; min-width: 0; }
.m-name { display: block; font-size: 28rpx; font-weight: 700; color: var(--ds-text-primary); }
.m-sub { display: block; font-size: 21rpx; color: var(--ds-text-secondary); margin-top: 4rpx; line-height: 1.4; }
.radio {
  width: 36rpx;
  height: 36rpx;
  border-radius: 50%;
  border: 3rpx solid var(--ds-border-strong);
  flex-shrink: 0;
}
.radio.checked {
  border-color: var(--ds-primary);
  background: var(--ds-primary);
  box-shadow: inset 0 0 0 6rpx #FFFFFF;
}

.share-card { text-align: center; }
.share-title { display: block; font-size: 27rpx; font-weight: 700; color: var(--ds-primary); }
.share-sub { display: block; font-size: 22rpx; color: var(--ds-text-secondary); margin: 8rpx 0 20rpx; }
.share-btn { width: 100%; }
.safe-tip { display: block; font-size: 21rpx; color: var(--ds-text-muted); text-align: center; margin-top: 12rpx; }

.wx-submit { width: 100%; background: var(--ds-success); height: 88rpx; line-height: 88rpx; font-size: 29rpx; }
.proxy-submit { width: 100%; height: 88rpx; line-height: 88rpx; font-size: 29rpx; }
.pay-success-card { background: var(--ds-bg-card); border-radius: 28rpx; padding: 64rpx 36rpx 48rpx; margin: 40rpx 32rpx; text-align: center; box-shadow: var(--ds-shadow-sm); display: flex; flex-direction: column; align-items: center; }
.ok-circle { width: 108rpx; height: 108rpx; border-radius: 50%; background: var(--ds-success-bg); color: var(--ds-success); font-size: 56rpx; font-weight: 700; display: flex; align-items: center; justify-content: center; margin-bottom: 24rpx; }
.ok-title { font-size: 36rpx; font-weight: 700; color: var(--ds-text-primary); }
.ok-amt { font-size: 48rpx; font-weight: 800; color: var(--ds-primary); margin: 14rpx 0 18rpx; }
.ok-desc { font-size: 25rpx; color: var(--ds-text-secondary); line-height: 1.6; margin-bottom: 36rpx; }
.ok-actions { width: 100%; display: flex; flex-direction: column; gap: 18rpx; }
.ok-btn { width: 100%; }

/* 移动端底部安全区域统一兜底 */
page { padding-bottom: constant(safe-area-inset-bottom); padding-bottom: env(safe-area-inset-bottom); }
</style>
