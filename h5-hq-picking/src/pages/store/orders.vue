<template>
  <view class="h5-container">
    <ActiveStoreBanner active="pages/store/orders" />

    <view class="filter-bar">
      <scroll-view scroll-x class="pill-scroll">
        <text
          v-for="tab in tabs"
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
        :loading="loading && orders.length === 0"
        :empty="!loading && filteredOrders.length === 0"
        empty-title="暂无匹配的门店订单"
        empty-desc="可切换状态标签或先为该门店创建配货单"
      >
        <view class="tablet-grid-2">
          <view v-for="(o, i) in filteredOrders" :key="String(o.id || o.order_no || i)" class="hq-card order-card">
            <view class="row">
              <text class="no b2b-num">{{ o.order_no }}</text>
              <DsStatusTag :status="String(o.order_status || '')" group="order" />
            </view>

            <view class="amount-row">
              <text class="label">实付金额</text>
              <text class="amt b2b-num">{{ formatCurrency(o.payable_amount as string | number) }}</text>
            </view>

            <view class="meta-grid">
              <text class="meta">下单时间：{{ formatDateTime(String(o.created_at || '')) }}</text>
              <text v-if="o.erp_sync_status" class="meta">
                ERP 状态：{{ resolveStatusSpec(String(o.erp_sync_status), 'erp').label }}
              </text>
              <text v-if="o.pay_status" class="meta">支付状态：{{ o.pay_status }}</text>
            </view>
          </view>
        </view>

        <button v-if="hasMore" class="hq-btn-outline load-more" :loading="loading" @click="loadMore">
          加载更多历史订单
        </button>
      </DsStateBlock>
    </view>
  </view>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { h5Api } from '@/api/h5'
import { useActiveStoreStore } from '@/stores/activeStore'
import { formatCurrency, formatDateTime } from '@/utils/format'
import { resolveStatusSpec } from '@/constants/statusMap'
import ActiveStoreBanner from '@/components/ActiveStoreBanner.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'
import DsStateBlock from '@/components/DsStateBlock.vue'

const activeStore = useActiveStoreStore()
const orders = ref<Array<Record<string, unknown>>>([])
const loading = ref(false)
const page = ref(1)
const total = ref(0)
const activeTab = ref('ALL')

const tabs = [
  { key: 'ALL', label: '全部订单' },
  { key: 'PENDING_PAY', label: '待付款' },
  { key: 'PAID_PENDING_SHIP', label: '待出库' },
  { key: 'SHIPPED', label: '已发货' },
  { key: 'COMPLETED', label: '已完成' }
]

const hasMore = computed(() => orders.value.length < total.value)

const filteredOrders = computed(() => {
  if (activeTab.value === 'ALL') return orders.value
  return orders.value.filter((o) => String(o.order_status || '') === activeTab.value)
})

async function fetchOrders(nextPage = 1) {
  if (!activeStore.storeId) return
  loading.value = true
  try {
    const res = await h5Api.listStoreOrders(activeStore.storeId, nextPage)
    orders.value = nextPage === 1 ? res.list : [...orders.value, ...res.list]
    total.value = res.total
    page.value = nextPage
  } finally {
    loading.value = false
  }
}

function loadMore() {
  fetchOrders(page.value + 1)
}

onMounted(() => fetchOrders(1))
</script>

<style scoped lang="scss">
.filter-bar {
  position: sticky;
  top: 0;
  z-index: 15;
  background: var(--ds-bg-card);
  padding: 14rpx 24rpx;
  border-bottom: 1rpx solid var(--ds-border);
}

.pill-scroll {
  white-space: nowrap;
}

.status-pill {
  display: inline-block;
  padding: 8rpx 22rpx;
  border-radius: 999rpx;
  background: var(--ds-bg-subtle);
  color: var(--ds-text-secondary);
  font-size: 23rpx;
  font-weight: 600;
  margin-right: 12rpx;
}

.status-pill.active {
  background: var(--ds-primary);
  color: #FFFFFF;
}

.body {
  padding: 20rpx 24rpx 48rpx;
}

.row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12rpx;
  margin-bottom: 12rpx;
}

.no {
  font-size: 27rpx;
  font-weight: 700;
  color: var(--ds-text-primary);
}

.amount-row {
  display: flex;
  justify-content: space-between;
  align-items: baseline;
  padding: 12rpx 16rpx;
  background: var(--ds-bg-subtle);
  border-radius: 12rpx;
  margin-bottom: 12rpx;
}

.label {
  font-size: 22rpx;
  color: var(--ds-text-secondary);
}

.amt {
  font-size: 32rpx;
  font-weight: 700;
  color: var(--ds-primary);
}

.meta-grid {
  display: flex;
  flex-direction: column;
  gap: 6rpx;
}

.meta {
  font-size: 23rpx;
  color: var(--ds-text-secondary);
}

.load-more {
  margin-top: 12rpx;
}
</style>
