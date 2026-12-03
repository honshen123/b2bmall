<template>
  <view class="order-detail-page">
    <PageState :loading="loading" :error="errorMsg" :empty="!loading && !order" @retry="loadDetail">
      <template v-if="order">
        <!-- 顶部订单状态与连接轨道时间轴 -->
        <view class="hero-card">
          <view class="hero-top">
            <view>
              <text class="order-no b2b-num">{{ order.order_no }}</text>
              <text v-if="order.dispatch_batch_date" class="batch-meta">
                配货批次 {{ order.dispatch_batch_date }} · {{ order.is_after_cutoff ? '截单后顺延' : '截单前当日' }}
              </text>
            </view>
            <DsStatusTag :status="order.order_status" group="order" />
          </view>
          <view class="timeline-box">
            <DsOrderTimeline :status="order.order_status" :erp-push-status="order.erp_order_id ? 'SUCCESS' : 'PENDING'" />
          </view>
        </view>

        <!-- 收货地址摘要区 -->
        <view class="section-card">
          <view class="sec-head">
            <text class="sec-title">收货地址快照</text>
          </view>
          <view class="addr-box">
            <text class="addr-main">{{ order.receiver_name }} · {{ order.receiver_mobile }}</text>
            <text class="addr-sub">
              {{ order.receiver_province }}{{ order.receiver_city }}{{ order.receiver_district }}{{ order.receiver_address }}
            </text>
          </view>
        </view>

        <!-- 商品与价格快照表 -->
        <view class="section-card">
          <view class="sec-head">
            <text class="sec-title">商品明细</text>
            <text class="sec-count b2b-num">共 {{ order.items.length }} 项</text>
          </view>
          <view v-for="it in order.items" :key="it.id" class="item-row">
            <DsProductThumb :src="it.product_image" size="116rpx" />
            <view class="info">
              <text class="name">{{ it.product_name }}</text>
              <text class="spec">{{ it.sku_name }} ({{ it.spec_text }})</text>
              <text class="unit-line b2b-num">¥{{ it.unit_price }} × {{ it.qty }}</text>
            </view>
            <text class="sub b2b-num">¥{{ it.subtotal_amount }}</text>
          </view>
        </view>

        <!-- 金额与履约元数据 -->
        <view class="section-card b2b-num">
          <view class="sec-head"><text class="sec-title">结算与履约信息</text></view>
          <view class="kv"><text>商品总额</text><text>¥{{ order.goods_amount }}</text></view>
          <view class="kv"><text>优惠减免</text><text>-¥{{ order.discount_amount }}</text></view>
          <view class="kv"><text>物流运费</text><text>¥{{ order.freight_amount }}</text></view>
          <view class="kv total">
            <text>实付金额</text>
            <text class="pay">¥{{ order.payable_amount }}</text>
          </view>
          <view v-if="order.paid_at" class="kv meta-kv"><text>支付时间</text><text>{{ order.paid_at }}</text></view>
          <view v-if="order.erp_order_id" class="kv meta-kv"><text>ERP 内部单号</text><text>{{ order.erp_order_id }}</text></view>
        </view>

        <view class="action-bar">
          <template v-if="order.order_status === 'PENDING_PAY'">
            <button class="b2b-btn-outline act-btn" @click="cancelOrder">取消订单</button>
            <button class="b2b-btn-primary act-btn" @click="goPay">微信支付 / 代付</button>
          </template>
          <template v-else>
            <button
              v-if="['PARTIAL_SHIPPED', 'SHIPPED', 'PARTIAL_RECEIVED', 'COMPLETED'].includes(order.order_status)"
              class="b2b-btn-outline act-btn"
              @click="goLogistics"
            >
              多包裹物流详情
            </button>
            <button
              v-if="order.pay_status === 1 && order.order_status !== 'CANCELLED'"
              class="b2b-btn-primary act-btn"
              @click="goAfterSale"
            >
              申请售后
            </button>
          </template>
        </view>
      </template>
    </PageState>
  </view>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { onLoad, onShow } from '@dcloudio/uni-app'
import { orderApi } from '@/api/order'
import type { OrderRecord } from '@/types/models'
import PageState from '@/components/PageState.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'
import DsOrderTimeline from '@/components/DsOrderTimeline.vue'
import DsProductThumb from '@/components/DsProductThumb.vue'

const orderId = ref(0)
const order = ref<OrderRecord | null>(null)
const loading = ref(false)
const errorMsg = ref('')

async function loadDetail() {
  if (!orderId.value) return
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

function goPay() { uni.navigateTo({ url: `/pages/payment/wxpay?orderId=${orderId.value}` }) }
function goLogistics() { uni.navigateTo({ url: `/pages/logistics/detail?orderId=${orderId.value}` }) }
function goAfterSale() { uni.navigateTo({ url: `/pages/aftersale/apply?orderId=${orderId.value}` }) }

function cancelOrder() {
  uni.showModal({
    title: '取消订单',
    content: '确认取消订单并释放 15 分钟预占库存吗？',
    success: async (res) => {
      if (!res.confirm) return
      await orderApi.cancel(orderId.value, '店长详情页取消')
      loadDetail()
    }
  })
}

onLoad((opts) => { orderId.value = Number(opts?.id || 0) })
onShow(() => { if (orderId.value) loadDetail() })
</script>

<style scoped lang="scss">
.order-detail-page { padding: 20rpx 24rpx 150rpx; }
.hero-card {
  background: var(--ds-bg-card);
  border: 1rpx solid var(--ds-border);
  border-radius: 20rpx;
  overflow: hidden;
  margin-bottom: 18rpx;
  box-shadow: var(--ds-shadow-xs);
}
.hero-top {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  padding: 22rpx 24rpx;
  background: var(--ds-bg-subtle);
  border-bottom: 1rpx solid var(--ds-border);
}
.order-no { display: block; font-size: 30rpx; font-weight: 700; color: var(--ds-text-primary); }
.batch-meta { display: block; font-size: 21rpx; color: var(--ds-text-secondary); margin-top: 6rpx; }
.timeline-box { padding: 12rpx 20rpx 18rpx; }
.section-card {
  background: var(--ds-bg-card);
  border: 1rpx solid var(--ds-border);
  border-radius: 18rpx;
  padding: 22rpx 24rpx;
  margin-bottom: 18rpx;
  box-shadow: var(--ds-shadow-xs);
}
.sec-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 14rpx; }
.sec-title { font-size: 27rpx; font-weight: 700; color: var(--ds-text-primary); }
.sec-count { font-size: 22rpx; color: var(--ds-text-muted); }
.addr-box {
  background: var(--ds-bg-subtle);
  border-radius: 12rpx;
  padding: 16rpx 18rpx;
}
.addr-main { display: block; font-size: 26rpx; font-weight: 600; color: var(--ds-text-primary); }
.addr-sub { display: block; font-size: 23rpx; color: var(--ds-text-secondary); margin-top: 6rpx; line-height: 1.5; }
.item-row { display: flex; gap: 16rpx; padding: 16rpx 0; border-bottom: 1rpx solid var(--ds-border); }
.item-row:last-child { border-bottom: none; padding-bottom: 0; }
.info { flex: 1; min-width: 0; }
.name { display: block; font-size: 26rpx; font-weight: 600; color: var(--ds-text-primary); line-height: 1.35; }
.spec { display: block; font-size: 21rpx; color: var(--ds-text-secondary); margin-top: 4rpx; }
.unit-line { display: block; font-size: 22rpx; color: var(--ds-primary); margin-top: 6rpx; font-weight: 600; }
.sub { font-size: 27rpx; font-weight: 700; color: var(--ds-text-primary); flex-shrink: 0; }
.kv { display: flex; justify-content: space-between; padding: 8rpx 0; font-size: 24rpx; color: var(--ds-text-secondary); }
.kv.total {
  border-top: 1rpx solid var(--ds-border);
  padding-top: 14rpx;
  margin-top: 8rpx;
  color: var(--ds-text-primary);
  font-weight: 700;
  font-size: 27rpx;
}
.kv.meta-kv { font-size: 22rpx; color: var(--ds-text-muted); }
.pay { color: var(--ds-primary); font-size: 34rpx; }
.action-bar {
  position: fixed;
  left: 0;
  right: 0;
  bottom: 0;
  background: var(--ds-bg-card);
  border-top: 1rpx solid var(--ds-border);
  padding: 16rpx 24rpx calc(16rpx + env(safe-area-inset-bottom));
  display: flex;
  gap: 16rpx;
  box-shadow: 0 -2px 10px rgba(23, 32, 51, 0.05);
}
.act-btn { flex: 1; margin: 0; }
</style>
