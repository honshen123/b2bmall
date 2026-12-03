<template>
  <view class="h5-container">
    <ActiveStoreBanner active="pages/store/aftersales" />

    <view class="body">
      <DsStateBlock
        :loading="loading && list.length === 0"
        :empty="!loading && list.length === 0"
        empty-title="该门店暂无售后记录"
        empty-desc="当前门店近阶段履约正常，无退货退款或售后单"
      >
      <view class="tablet-grid-2">
        <view v-for="(a, i) in list" :key="String(a.id || a.after_sale_no || i)" class="hq-card">
          <view class="row">
            <text class="no b2b-num">{{ a.after_sale_no }}</text>
            <DsStatusTag
              :label="resolveAfterSaleLabel(String(a.after_sale_status || ''))"
              :tone="resolveAfterSaleTone(String(a.after_sale_status || ''))"
            />
          </view>

          <view class="amount-row">
            <text class="type-pill">{{ resolveAfterSaleType(String(a.after_sale_type || '')) }}</text>
            <text class="amt b2b-num">申请退款 {{ formatCurrency(a.apply_refund_amount as string | number) }}</text>
          </view>

          <view class="meta-block">
            <text v-if="a.order_no" class="meta">关联订单：{{ a.order_no }}</text>
            <text v-if="a.reason" class="meta">申请原因：{{ a.reason }}</text>
            <text class="meta">提交时间：{{ formatDateTime(String(a.created_at || '')) }}</text>
          </view>
        </view>
      </view>
      </DsStateBlock>
    </view>
  </view>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { h5Api } from '@/api/h5'
import { useActiveStoreStore } from '@/stores/activeStore'
import { formatCurrency, formatDateTime } from '@/utils/format'
import type { SemanticTone } from '@/constants/statusMap'
import ActiveStoreBanner from '@/components/ActiveStoreBanner.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'
import DsStateBlock from '@/components/DsStateBlock.vue'

const activeStore = useActiveStoreStore()
const list = ref<Array<Record<string, unknown>>>([])
const loading = ref(false)

function resolveAfterSaleLabel(status: string): string {
  const map: Record<string, string> = {
    PENDING_AUDIT: '待审核',
    APPROVED: '已同意',
    WAIT_RETURN: '待寄回',
    RETURNED: '已寄回',
    REFUNDING: '退款中',
    REFUNDED: '已退款',
    COMPLETED: '已完成',
    REJECTED: '已驳回',
    CANCELLED: '已取消'
  }
  return map[status] || status || '-'
}

function resolveAfterSaleTone(status: string): SemanticTone {
  if (['REFUNDED', 'COMPLETED', 'APPROVED'].includes(status)) return 'success'
  if (['PENDING_AUDIT', 'WAIT_RETURN', 'REFUNDING'].includes(status)) return 'warning'
  if (['REJECTED'].includes(status)) return 'error'
  if (['RETURNED'].includes(status)) return 'info'
  return 'neutral'
}

function resolveAfterSaleType(type: string): string {
  const map: Record<string, string> = {
    REFUND_ONLY: '仅退款',
    RETURN_REFUND: '退货退款',
    EXCHANGE: '换货',
    FREIGHT_COMPENSATION: '运费补偿'
  }
  return map[type] || type || '售后单'
}

onMounted(async () => {
  if (!activeStore.storeId) return
  loading.value = true
  try {
    const res = await h5Api.listStoreAfterSales(activeStore.storeId)
    list.value = res.list
  } finally {
    loading.value = false
  }
})
</script>

<style scoped lang="scss">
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
  align-items: center;
  padding: 12rpx 16rpx;
  background: var(--ds-bg-subtle);
  border-radius: 12rpx;
  margin-bottom: 12rpx;
}

.type-pill {
  font-size: 22rpx;
  font-weight: 600;
  color: var(--ds-primary);
  background: var(--ds-primary-tint);
  padding: 4rpx 12rpx;
  border-radius: 8rpx;
}

.amt {
  font-size: 27rpx;
  font-weight: 700;
  color: var(--ds-text-primary);
}

.meta-block {
  display: flex;
  flex-direction: column;
  gap: 6rpx;
}

.meta {
  font-size: 23rpx;
  color: var(--ds-text-secondary);
}
</style>
