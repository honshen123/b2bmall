<template>
  <view class="as-detail-page">
    <PageState :loading="loading" :error="errorMsg" :empty="!loading && !detail" @retry="loadDetail">
      <template v-if="detail">
        <!-- 顶部售后单状态与金额摘要 -->
        <view class="b2b-card head-card">
          <view class="head-top">
            <text class="as-no b2b-num">{{ detail.after_sale_no }}</text>
            <DsStatusTag :label="statusLabel" :tone="statusTone" />
          </view>
          <text class="meta">原订单号：{{ detail.order_no }}</text>
          <view class="amt-strip b2b-num">
            <view class="amt-item">
              <text class="a-k">申请金额</text>
              <text class="a-v">¥{{ detail.apply_refund_amount }}</text>
            </view>
            <view v-if="Number(detail.approved_refund_amount) > 0" class="amt-item">
              <text class="a-k">总部核准金额</text>
              <text class="a-v primary">¥{{ detail.approved_refund_amount }}</text>
            </view>
          </view>
        </view>

        <!-- 回填退货快递信息 -->
        <view v-if="detail.after_sale_status === 'WAIT_RETURN_SHIP'" class="b2b-card">
          <text class="sec-title">回填退货快递信息</text>
          <input v-model="returnCompany" placeholder="物流公司名称（如 顺丰 / 中通）" class="input"  cursor-spacing="100"/>
          <input v-model="returnTrackingNo" placeholder="退货快递单号" class="input"  cursor-spacing="100"/>
          <button class="b2b-btn-primary" :loading="submitting" @click="submitReturn">提交退货单号</button>
        </view>

        <!-- 垂直处理时间轴 -->
        <view class="b2b-card">
          <text class="sec-title">售后处理进度</text>
          <view class="log-timeline">
            <view v-for="(log, idx) in detail.logs || []" :key="idx" class="log-row" :class="{ first: idx === 0 }">
              <view class="log-dot" />
              <view class="log-content">
                <text class="log-title">{{ log.action_desc || log.remark }}</text>
                <text class="log-time b2b-num">{{ log.created_at }}</text>
              </view>
            </view>
          </view>
        </view>

        <view class="b2b-dock">
          <button class="b2b-btn-outline dock-btn" @click="goFreightComp">申请线下运费补偿登记</button>
        </view>
      </template>
    </PageState>
  </view>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import { aftersaleApi } from '@/api/aftersale'
import { AFTERSALE_STATUS_MAP } from '@/constants/orderStatus'
import type { SemanticTone } from '@/constants/statusMap'
import PageState from '@/components/PageState.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'

const afterSaleId = ref(0)
const detail = ref<Awaited<ReturnType<typeof aftersaleApi.detail>> | null>(null)
const returnCompany = ref('')
const returnTrackingNo = ref('')
const loading = ref(false)
const submitting = ref(false)
const errorMsg = ref('')

const statusLabel = computed(() => {
  const s = detail.value?.after_sale_status || ''
  return AFTERSALE_STATUS_MAP[s]?.label || s
})

const statusTone = computed<SemanticTone>(() => {
  const s = detail.value?.after_sale_status || ''
  if (['REFUNDED', 'COMPLETED', 'APPROVED'].includes(s)) return 'success'
  if (['REJECTED'].includes(s)) return 'error'
  if (['PENDING_AUDIT', 'WAIT_RETURN_SHIP', 'REFUNDING'].includes(s)) return 'warning'
  return 'info'
})

async function loadDetail() {
  loading.value = true
  errorMsg.value = ''
  try {
    detail.value = await aftersaleApi.detail(afterSaleId.value)
  } catch (e: unknown) {
    errorMsg.value = (e as Error).message
  } finally {
    loading.value = false
  }
}

async function submitReturn() {
  if (!returnCompany.value.trim() || !returnTrackingNo.value.trim()) {
    return uni.showToast({ title: '请填写完整物流公司与单号', icon: 'none' })
  }
  submitting.value = true
  try {
    await aftersaleApi.submitReturnExpress(afterSaleId.value, returnCompany.value.trim(), returnTrackingNo.value.trim())
    uni.showToast({ title: '退货单号已提交', icon: 'success' })
    loadDetail()
  } finally {
    submitting.value = false
  }
}

function goFreightComp() {
  uni.navigateTo({ url: `/pages/freight/apply?afterSaleId=${afterSaleId.value}` })
}

onLoad((opts) => {
  afterSaleId.value = Number(opts?.id || 0)
  if (afterSaleId.value) loadDetail()
})
</script>

<style scoped lang="scss">
.as-detail-page { padding: 20rpx 20rpx 164rpx; }
.head-card { border-top: 6rpx solid var(--ds-primary); }
.head-top { display: flex; justify-content: space-between; align-items: center; gap: 12rpx; }
.as-no { font-size: 30rpx; font-weight: 700; color: var(--ds-text-primary); }
.meta { display: block; font-size: 23rpx; color: var(--ds-text-secondary); margin-top: 10rpx; }
.amt-strip {
  display: flex;
  gap: 32rpx;
  margin-top: 18rpx;
  padding: 16rpx 20rpx;
  background: var(--ds-bg-subtle);
  border-radius: 12rpx;
}
.a-k { display: block; font-size: 21rpx; color: var(--ds-text-muted); }
.a-v { display: block; font-size: 30rpx; font-weight: 700; color: var(--ds-text-primary); margin-top: 4rpx; }
.a-v.primary { color: var(--ds-primary); }
.sec-title { display: block; font-size: 28rpx; font-weight: 700; color: var(--ds-text-primary); margin-bottom: 16rpx; }
.input { background: var(--ds-surface-muted); border-radius: 12rpx; height: 76rpx; padding: 0 20rpx; margin-bottom: 16rpx; font-size: 26rpx; }
.log-timeline { padding-left: 8rpx; }
.log-row { position: relative; display: flex; gap: 18rpx; padding-bottom: 24rpx; }
.log-row:not(:last-child)::before {
  content: '';
  position: absolute;
  left: 7rpx;
  top: 22rpx;
  bottom: 0;
  width: 2rpx;
  background: var(--ds-border);
}
.log-dot { width: 16rpx; height: 16rpx; border-radius: 50%; background: var(--ds-border-strong); margin-top: 10rpx; flex-shrink: 0; }
.log-row.first .log-dot { background: var(--ds-primary); box-shadow: 0 0 0 6rpx rgba(36, 87, 167, 0.14); }
.log-title { display: block; font-size: 25rpx; color: var(--ds-text-primary); line-height: 1.45; }
.log-time { display: block; font-size: 21rpx; color: var(--ds-text-muted); margin-top: 4rpx; }
.dock-btn { width: 100%; }

/* 移动端底部安全区域统一兜底 */
page { padding-bottom: constant(safe-area-inset-bottom); padding-bottom: env(safe-area-inset-bottom); }
</style>
