<template>
  <view class="order-list-page b2b-safe-page">
    <scroll-view scroll-x class="tabs-bar">
      <view
        v-for="t in statusTabs"
        :key="t.value"
        class="tab-item"
        :class="{ active: activeStatus === t.value }"
        @click="switchTab(t.value)"
      >
        <text class="tab-text">{{ t.label }}</text>
      </view>
    </scroll-view>

    <view class="list-body">
      <PageState
        :loading="loading && orders.length === 0"
        :error="errorMsg"
        :empty="!loading && orders.length === 0"
        empty-type="order"
        empty-title="暂无门店订单"
        empty-desc="当前筛选状态下没有采购订单记录"
        @retry="loadOrders(true)"
      >
        <view v-for="o in orders" :key="o.id" class="b2b-card order-card" @click="goDetail(o.id)">
          <view class="o-head">
            <view class="o-no-wrap">
              <text class="o-no b2b-num">{{ o.order_no }}</text>
              <text v-if="o.dispatch_batch_date" class="batch-pill">批次 {{ o.dispatch_batch_date }}</text>
            </view>
            <DsStatusTag :status="o.order_status" group="order" />
          </view>

          <view class="o-items">
            <view v-for="it in (o.items || []).slice(0, 3)" :key="it.id" class="o-item-row">
              <DsProductThumb :src="it.product_image" size="116rpx" />
              <view class="o-info">
                <text class="o-name">{{ it.product_name }}</text>
                <text class="o-spec">{{ it.sku_name }} · ¥{{ it.unit_price }} × {{ it.qty }}</text>
              </view>
              <text class="o-sub b2b-num">¥{{ it.subtotal_amount }}</text>
            </view>
            <text v-if="(o.items || []).length > 3" class="more-tip">
              共 {{ o.items.length }} 款商品，点击查看全部明细 &gt;
            </text>
          </view>

          <view class="o-foot">
            <view class="amt-col b2b-num">
              <text class="amt-label">{{ o.created_at ? `${o.created_at.slice(0, 16)} · ` : "" }}共 {{ (o.items || []).reduce((s, x) => s + x.qty, 0) }} 件 · 实付</text>
              <text class="amt-yen">¥</text>
              <text class="amt-val">{{ o.payable_amount }}</text>
            </view>
            <view class="o-btns" @click.stop>
              <button v-if="o.order_status === 'PENDING_PAY'" class="btn-ghost" @click="cancelOrder(o)">取消订单</button>
              <button v-if="o.order_status === 'PENDING_PAY'" class="btn-primary" @click="goPay(o.id)">立即支付</button>
              <button
                v-if="['PARTIAL_SHIPPED', 'SHIPPED', 'PARTIAL_RECEIVED', 'COMPLETED'].includes(o.order_status)"
                class="btn-outline"
                @click="goLogistics(o.id)"
              >
                多包裹物流
              </button>
            </view>
          </view>
        </view>
      </PageState>
    </view>
  </view>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { onLoad, onPullDownRefresh, onReachBottom, onShow } from '@dcloudio/uni-app'
import { orderApi } from '@/api/order'
import type { OrderRecord } from '@/types/models'
import PageState from '@/components/PageState.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'
import DsProductThumb from '@/components/DsProductThumb.vue'

const statusTabs = [
  { label: '全部订单', value: '' },
  { label: '待付款', value: 'PENDING_PAY' },
  { label: '待发货', value: 'PAID_PENDING_SHIP' },
  { label: '待收货', value: 'SHIPPED' },
  { label: '已完成', value: 'COMPLETED' },
  { label: '售后订单', value: 'AFTER_SALE' }
]

const activeStatus = ref('')
const orders = ref<OrderRecord[]>([])
const page = ref(1)
const total = ref(0)
const loading = ref(false)
const errorMsg = ref('')

async function loadOrders(reset = false) {
  if (loading.value) return
  if (reset) page.value = 1
  loading.value = true
  errorMsg.value = ''
  try {
    const res = await orderApi.list({ status: activeStatus.value || undefined, page: page.value, page_size: 15 })
    total.value = res.total
    orders.value = reset ? res.list : [...orders.value, ...res.list]
  } catch (e: unknown) {
    errorMsg.value = (e as Error).message
  } finally {
    loading.value = false
    uni.stopPullDownRefresh()
  }
}

function switchTab(val: string) {
  activeStatus.value = val
  loadOrders(true)
}

function goDetail(id: number) { uni.navigateTo({ url: `/pages/order/detail?id=${id}` }) }
function goPay(id: number) { uni.navigateTo({ url: `/pages/payment/wxpay?orderId=${id}` }) }
function goLogistics(id: number) { uni.navigateTo({ url: `/pages/logistics/detail?orderId=${id}` }) }

function cancelOrder(o: OrderRecord) {
  uni.showModal({
    title: '取消订单',
    content: `确定取消订单 ${o.order_no} 并释放预占库存吗？`,
    success: async (res) => {
      if (!res.confirm) return
      await orderApi.cancel(o.id, '店长主动取消')
      uni.showToast({ title: '订单已取消', icon: 'success' })
      loadOrders(true)
    }
  })
}

onLoad((opts) => {
  if (opts?.status) activeStatus.value = String(opts.status)
})
onMounted(() => loadOrders(true))
onShow(() => {
  const nextStatus = uni.getStorageSync('b2b_order_tab_filter') as string | undefined
  if (nextStatus !== undefined && nextStatus !== '') {
    activeStatus.value = nextStatus
    uni.removeStorageSync('b2b_order_tab_filter')
    loadOrders(true)
  }
})
onPullDownRefresh(() => loadOrders(true))
onReachBottom(() => {
  if (orders.value.length < total.value) {
    page.value += 1
    loadOrders(false)
  }
})
</script>

<style scoped lang="scss">
.tabs-bar {
  position: sticky;
  top: 0;
  z-index: 20;
  white-space: nowrap;
  background: var(--ds-bg-card);
  border-bottom: 1rpx solid var(--ds-border);
  padding: 0 12rpx;
}
.tab-item {
  position: relative;
  display: inline-block;
  padding: 24rpx 22rpx;
  font-size: 26rpx;
  color: var(--ds-text-secondary);
}
.tab-item.active {
  color: var(--ds-primary);
  font-weight: 700;
}
.tab-item.active::after {
  content: '';
  position: absolute;
  left: 28rpx;
  right: 28rpx;
  bottom: 0;
  height: 6rpx;
  border-radius: 6rpx 6rpx 0 0;
  background: var(--ds-primary);
}
.list-body { padding: 20rpx 20rpx 48rpx; }
.o-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12rpx;
  padding-bottom: 16rpx;
  border-bottom: 1rpx solid var(--ds-border);
  margin-bottom: 12rpx;
}
.o-no-wrap { display: flex; align-items: center; gap: 10rpx; flex-wrap: wrap; min-width: 0; }
.o-no { font-size: 25rpx; font-weight: 700; color: var(--ds-text-primary); }
.batch-pill {
  font-size: 19rpx;
  color: var(--ds-primary);
  background: var(--ds-primary-soft);
  padding: 2rpx 10rpx;
  border-radius: 6rpx;
  font-weight: 600;
}
.o-item-row { display: flex; gap: 16rpx; align-items: center; padding: 12rpx 0; }
.o-info { flex: 1; min-width: 0; }
.o-name {
  display: -webkit-box;
  -webkit-line-clamp: 1;
  -webkit-box-orient: vertical;
  overflow: hidden;
  font-size: 26rpx;
  font-weight: 600;
  color: var(--ds-text-primary);
}
.o-spec { display: block; font-size: 22rpx; color: var(--ds-text-secondary); margin-top: 6rpx; }
.o-sub { font-size: 26rpx; font-weight: 700; color: var(--ds-text-primary); flex-shrink: 0; }
.more-tip { display: block; font-size: 21rpx; color: var(--ds-text-muted); text-align: center; padding: 8rpx 0; }
.o-foot {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding-top: 18rpx;
  border-top: 1rpx solid var(--ds-border);
  margin-top: 10rpx;
}
.amt-col { display: flex; align-items: baseline; gap: 4rpx; }
.amt-label { font-size: 22rpx; color: var(--ds-text-secondary); }
.amt-yen { font-size: 22rpx; font-weight: 700; color: var(--ds-primary); }
.amt-val { font-size: 34rpx; font-weight: 800; color: var(--ds-primary); }
.o-btns { display: flex; gap: 12rpx; }
.btn-primary {
  background: var(--ds-primary);
  color: #FFFFFF;
  font-size: 23rpx;
  font-weight: 600;
  padding: 0 26rpx;
  height: 62rpx;
  line-height: 62rpx;
  border-radius: 999rpx;
  margin: 0;
  border: none;
}
.btn-outline {
  background: var(--ds-bg-card);
  color: var(--ds-primary);
  border: 1.5rpx solid var(--ds-primary);
  font-size: 23rpx;
  font-weight: 600;
  padding: 0 24rpx;
  height: 62rpx;
  line-height: 59rpx;
  border-radius: 999rpx;
  margin: 0;
}
.btn-ghost {
  background: var(--ds-surface-muted);
  color: var(--ds-text-secondary);
  font-size: 23rpx;
  font-weight: 600;
  padding: 0 22rpx;
  height: 62rpx;
  line-height: 62rpx;
  border-radius: 999rpx;
  margin: 0;
  border: none;
}

/* 移动端底部安全区域统一兜底 */
page { padding-bottom: constant(safe-area-inset-bottom); padding-bottom: env(safe-area-inset-bottom); }
</style>
