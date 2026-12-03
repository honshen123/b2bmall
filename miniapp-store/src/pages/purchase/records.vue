<template>
  <view class="records-page">
    <view class="seg-wrap">
      <view class="seg-tabs">
        <text :class="['seg', tab === 'ORDERS' && 'active']" @click="switchTab('ORDERS')">历史采购单</text>
        <text :class="['seg', tab === 'PAYMENTS' && 'active']" @click="switchTab('PAYMENTS')">微信支付 / 代付流水</text>
      </view>
    </view>

    <view class="body">
      <PageState
        :loading="loading"
        :error="errorMsg"
        :empty="!loading && currentCount === 0"
        empty-title="暂无采购记录"
        @retry="loadData"
      >
        <template v-if="tab === 'ORDERS'">
          <view v-for="o in orders" :key="o.id" class="b2b-card rec-card" @click="goOrder(o.id)">
            <view class="row">
              <text class="no b2b-num">{{ o.order_no }}</text>
              <DsStatusTag :status="o.order_status" group="order" />
            </view>
            <view class="foot-row">
              <text class="meta b2b-num">{{ o.created_at }}</text>
              <text class="amt b2b-num">¥{{ o.payable_amount }}</text>
            </view>
          </view>
        </template>
        <template v-else>
          <view v-for="(p, idx) in payments" :key="idx" class="b2b-card rec-card">
            <view class="row">
              <text class="no b2b-num">{{ p.out_trade_no }}</text>
              <text class="amt b2b-num">¥{{ p.amount }}</text>
            </view>
            <view class="foot-row">
              <text class="mode-pill">{{ p.pay_mode === 'PROXY_MINIAPP' ? '微信小程序代付' : '店长自主支付' }}</text>
              <DsStatusTag
                :label="p.pay_status === 'PAID' ? '已入账' : String(p.pay_status || '-')"
                :tone="p.pay_status === 'PAID' ? 'success' : 'warning'"
              />
            </view>
            <text v-if="p.wx_transaction_id" class="meta b2b-num">微信流水：{{ p.wx_transaction_id }}</text>
          </view>
        </template>
      </PageState>
    </view>
  </view>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { onPullDownRefresh } from '@dcloudio/uni-app'
import { orderApi } from '@/api/order'
import type { OrderRecord } from '@/types/models'
import PageState from '@/components/PageState.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'

const tab = ref<'ORDERS' | 'PAYMENTS'>('ORDERS')
const orders = ref<OrderRecord[]>([])
const payments = ref<Array<Record<string, unknown>>>([])
const loading = ref(false)
const errorMsg = ref('')

const currentCount = computed(() => (tab.value === 'ORDERS' ? orders.value.length : payments.value.length))

async function loadData() {
  loading.value = true
  errorMsg.value = ''
  try {
    if (tab.value === 'ORDERS') {
      const res = await orderApi.list({ page: 1, page_size: 30 })
      orders.value = res.list
    } else {
      const res = await orderApi.listPayments({ page: 1, page_size: 30 })
      payments.value = res.list
    }
  } catch (e: unknown) {
    errorMsg.value = (e as Error).message
  } finally {
    loading.value = false
    uni.stopPullDownRefresh()
  }
}

function switchTab(next: 'ORDERS' | 'PAYMENTS') {
  tab.value = next
  loadData()
}

function goOrder(id: number) { uni.navigateTo({ url: `/pages/order/detail?id=${id}` }) }

onMounted(loadData)
onPullDownRefresh(loadData)
</script>

<style scoped lang="scss">
.seg-wrap {
  position: sticky;
  top: 0;
  z-index: 20;
  background: var(--ds-bg-card);
  padding: 16rpx 24rpx;
  border-bottom: 1rpx solid var(--ds-border);
}
.seg-tabs {
  display: flex;
  background: var(--ds-surface-muted);
  border-radius: 999rpx;
  padding: 6rpx;
}
.seg {
  flex: 1;
  text-align: center;
  padding: 14rpx 0;
  font-size: 25rpx;
  font-weight: 600;
  color: var(--ds-text-secondary);
  border-radius: 999rpx;
}
.seg.active {
  background: var(--ds-bg-card);
  color: var(--ds-primary);
  box-shadow: var(--ds-shadow-xs);
}
.body { padding: 20rpx 20rpx 48rpx; }
.row, .foot-row { display: flex; justify-content: space-between; align-items: center; gap: 12rpx; }
.foot-row { margin-top: 12rpx; }
.no { font-size: 26rpx; font-weight: 700; color: var(--ds-text-primary); }
.amt { font-size: 32rpx; font-weight: 800; color: var(--ds-primary); }
.mode-pill {
  font-size: 21rpx;
  color: var(--ds-primary);
  background: var(--ds-primary-soft);
  padding: 4rpx 14rpx;
  border-radius: 999rpx;
  font-weight: 600;
}
.meta { display: block; font-size: 22rpx; color: var(--ds-text-secondary); margin-top: 8rpx; }
</style>
