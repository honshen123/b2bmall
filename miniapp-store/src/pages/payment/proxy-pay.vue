<template>
  <view class="proxy-page">
    <PageState :loading="loading" :error="errorMsg" :empty="!loading && !detail" @retry="loadProxyDetail">
      <template v-if="detail">
        <view class="b2b-card hero-card">
          <text class="store-badge">采购门店：{{ detail.store_name }}</text>
          <text class="amt-label">代付订单金额</text>
          <text class="amt-val">¥{{ detail.payable_amount }}</text>
          <text class="meta">订单号：{{ detail.order_no }} · 截止时间：{{ detail.expire_at }}</text>
        </view>

        <view class="b2b-card">
          <text class="sec-title">订单采购明细</text>
          <view v-for="(it, idx) in (detail.items as Array<Record<string, unknown>>) || []" :key="idx" class="item-row">
            <text class="item-name">{{ it.product_name }} × {{ it.qty }}</text>
            <text class="item-sub">¥{{ it.subtotal_amount }}</text>
          </view>
        </view>

        <view class="b2b-card action-card">
          <view v-if="detail.status === 'PAID'" class="state-pill paid">该订单已完成支付，无需重复代付</view>
          <view v-else-if="detail.status === 'EXPIRED' || detail.status === 'CLOSED'" class="state-pill expired">
            该代付链接已超时失效
          </view>
          <template v-else>
            <button class="b2b-btn-primary wx-btn" :loading="paying" @click="handleProxyPay">
              微信授权并代付 ¥{{ detail.payable_amount }}
            </button>
            <text class="notice">付款人无需成为门店会员；支付完成后原门店订单将自动更新为已支付状态。</text>
          </template>
        </view>
      </template>
    </PageState>
  </view>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import { orderApi } from '@/api/order'
import PageState from '@/components/PageState.vue'

const token = ref('')
const detail = ref<Record<string, unknown> | null>(null)
const loading = ref(false)
const paying = ref(false)
const errorMsg = ref('')

async function loadProxyDetail() {
  loading.value = true
  errorMsg.value = ''
  try {
    detail.value = await orderApi.inspectProxyPay(token.value)
  } catch (e: unknown) {
    errorMsg.value = (e as Error).message
  } finally {
    loading.value = false
  }
}

function handleProxyPay() {
  if (paying.value) return
  paying.value = true
  uni.login({
    provider: 'weixin',
    success: async (loginRes) => {
      try {
        const res = await orderApi.executeProxyPay(token.value, loginRes.code)
        const p = res.pay_params
        uni.requestPayment({
          provider: 'wxpay',
          timeStamp: p.timeStamp,
          nonceStr: p.nonceStr,
          package: p.package,
          signType: p.signType,
          paySign: p.paySign,
          success: async () => {
            uni.showLoading({ title: '正在确认服务端入账...' })
            for (let i = 0; i < 10; i++) {
              await new Promise((r) => setTimeout(r, 2000))
              await loadProxyDetail()
              if (detail.value?.status === 'PAID') break
            }
            uni.hideLoading()
            uni.showToast({ title: '代付已完成', icon: 'success' })
          },
          fail: () => uni.showToast({ title: '代付未完成', icon: 'none' }),
          complete: () => { paying.value = false }
        })
      } catch {
        paying.value = false
      }
    },
    fail: () => {
      paying.value = false
      uni.showToast({ title: '微信身份认证失败', icon: 'none' })
    }
  })
}

onLoad((opts) => {
  token.value = String(opts?.token || '')
  if (token.value) loadProxyDetail()
})
</script>

<style scoped lang="scss">
.proxy-page { padding: 24rpx; }
.hero-card { text-align: center; padding: 40rpx 24rpx; }
.store-badge { display: inline-block; background: var(--ds-primary-soft); color: var(--ds-primary); font-size: 24rpx; font-weight: 600; padding: 6rpx 18rpx; border-radius: 20rpx; margin-bottom: 18rpx; }
.amt-label { display: block; font-size: 25rpx; color: var(--ds-text-secondary); }
.amt-val { display: block; font-size: 60rpx; font-weight: 700; color: var(--ds-primary); margin: 12rpx 0; }
.meta { display: block; font-size: 22rpx; color: var(--ds-text-secondary); }
.sec-title { display: block; font-size: 28rpx; font-weight: 700; margin-bottom: 14rpx; }
.item-row { display: flex; justify-content: space-between; padding: 12rpx 0; border-bottom: 2rpx solid var(--ds-bg-subtle); font-size: 26rpx; }
.item-sub { font-weight: 700; }
.wx-btn { background: var(--ds-success); margin-bottom: 16rpx; }
.notice { display: block; font-size: 22rpx; color: var(--ds-text-secondary); text-align: center; }
.state-pill { text-align: center; padding: 22rpx; border-radius: 12rpx; font-size: 28rpx; font-weight: 700; }
.state-pill.paid { background: var(--ds-success-bg); color: var(--ds-success); }
.state-pill.expired { background: var(--ds-error-bg); color: var(--ds-error); }

/* 移动端底部安全区域统一兜底 */
page { padding-bottom: constant(safe-area-inset-bottom); padding-bottom: env(safe-area-inset-bottom); }
</style>
