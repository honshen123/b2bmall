<template>
  <view class="as-apply-page">
    <PageState :loading="loading" :error="errorMsg" :empty="!loading && !order" @retry="loadOrder">
      <template v-if="order">
        <view class="b2b-card">
          <view class="sec-head">
            <text class="sec-title">选择售后商品</text>
            <text class="sec-sub b2b-num">订单 {{ order.order_no }}</text>
          </view>
          <view v-for="it in order.items" :key="it.id" class="item-row">
            <DsProductThumb :src="it.product_image" size="112rpx" />
            <view class="item-info">
              <text class="name">{{ it.product_name }}</text>
              <text class="spec">{{ it.sku_name }} · ¥{{ it.unit_price }} · 原购 {{ it.qty }} 件</text>
            </view>
            <DsQtyStepper
              :model-value="selectedQty[it.id] || 0"
              :min-order-qty="1"
              :max="it.qty"
              @update:model-value="(v) => (selectedQty[it.id] = v)"
              @below-min="() => (selectedQty[it.id] = 0)"
            />
          </view>
        </view>

        <view class="b2b-card">
          <text class="sec-title">售后类型</text>
          <view class="type-grid">
            <text
              v-for="t in typeOptions"
              :key="t.value"
              class="type-pill"
              :class="{ active: afterSaleType === t.value }"
              @click="afterSaleType = t.value"
            >
              {{ t.label }}
            </text>
          </view>

          <view class="field">
            <text class="label">售后原因 *</text>
            <input v-model="reasonType" placeholder="如：破损 / 少发 / 临期 / 发错货" class="input"  cursor-spacing="100"/>
          </view>
          <view class="field">
            <text class="label">问题描述 *</text>
            <textarea v-model="reasonDetail" placeholder="请详细描述异常情况，便于总部快速判责审核" class="textarea" />
          </view>
          <view class="field">
            <text class="label">现场凭证照片（最多 6 张）</text>
            <view class="img-grid">
              <view v-for="(u, idx) in evidenceUrls" :key="idx" class="ev-wrap">
                <image :src="u" mode="aspectFill" class="ev-img" />
                <text class="ev-del" @click="evidenceUrls.splice(idx, 1)">×</text>
              </view>
              <view v-if="evidenceUrls.length < 6" class="ev-add" @click="chooseEvidence">+ 上传凭证</view>
            </view>
          </view>
        </view>

        <view class="b2b-dock">
          <button class="b2b-btn-primary submit-full" :loading="submitting" @click="submitApply">
            提交总部售后审核
          </button>
        </view>
      </template>
    </PageState>
  </view>
</template>

<script setup lang="ts">
import { reactive, ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import { orderApi } from '@/api/order'
import { aftersaleApi } from '@/api/aftersale'
import { uploadFile } from '@/utils/request'
import type { OrderRecord } from '@/types/models'
import PageState from '@/components/PageState.vue'
import DsProductThumb from '@/components/DsProductThumb.vue'
import DsQtyStepper from '@/components/DsQtyStepper.vue'

const typeOptions = [
  { label: '退货退款', value: 'RETURN_REFUND' as const },
  { label: '仅退款', value: 'REFUND_ONLY' as const },
  { label: '换货', value: 'EXCHANGE' as const },
  { label: '补发', value: 'RESEND' as const }
]

const orderId = ref(0)
const order = ref<OrderRecord | null>(null)
const selectedQty = reactive<Record<number, number>>({})
const afterSaleType = ref<'REFUND_ONLY' | 'RETURN_REFUND' | 'EXCHANGE' | 'RESEND'>('RETURN_REFUND')
const reasonType = ref('')
const reasonDetail = ref('')
const evidenceUrls = ref<string[]>([])
const loading = ref(false)
const submitting = ref(false)
const errorMsg = ref('')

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

function chooseEvidence() {
  uni.chooseImage({
    count: 6 - evidenceUrls.value.length,
    sizeType: ['compressed'],
    success: async (res) => {
      uni.showLoading({ title: '上传凭证中...' })
      try {
        for (const path of res.tempFilePaths) {
          const up = await uploadFile(path, 'aftersale', 'IMAGE')
          evidenceUrls.value.push(up.url)
        }
      } finally {
        uni.hideLoading()
      }
    }
  })
}

async function submitApply() {
  const items = Object.entries(selectedQty)
    .filter(([, q]) => q > 0)
    .map(([id, qty]) => ({ order_item_id: Number(id), qty }))
  if (!items.length) return uni.showToast({ title: '请选择至少一项售后商品数量', icon: 'none' })
  if (!reasonType.value.trim() || !reasonDetail.value.trim()) {
    return uni.showToast({ title: '请填写售后原因与问题描述', icon: 'none' })
  }
  submitting.value = true
  try {
    const created = await aftersaleApi.apply({
      order_id: orderId.value,
      after_sale_type: afterSaleType.value,
      reason_type: reasonType.value.trim(),
      reason_detail: reasonDetail.value.trim(),
      evidence_urls: evidenceUrls.value,
      items
    })
    uni.showToast({ title: '售后申请已提交', icon: 'success' })
    uni.redirectTo({ url: `/pages/aftersale/detail?id=${created.id}` })
  } finally {
    submitting.value = false
  }
}

onLoad((opts) => {
  orderId.value = Number(opts?.orderId || 0)
  if (orderId.value) loadOrder()
})
</script>

<style scoped lang="scss">
.as-apply-page { padding: 20rpx 20rpx 164rpx; }
.sec-head { display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 14rpx; }
.sec-title { display: block; font-size: 28rpx; font-weight: 700; color: var(--ds-text-primary); }
.sec-sub { font-size: 21rpx; color: var(--ds-text-muted); }
.item-row { display: flex; justify-content: space-between; align-items: center; gap: 14rpx; padding: 14rpx 0; border-bottom: 1rpx solid var(--ds-border); }
.item-row:last-child { border-bottom: none; padding-bottom: 0; }
.item-info { flex: 1; min-width: 0; }
.name { display: block; font-size: 26rpx; font-weight: 600; color: var(--ds-text-primary); }
.spec { display: block; font-size: 21rpx; color: var(--ds-text-secondary); margin-top: 6rpx; }
.type-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12rpx; margin: 14rpx 0 24rpx; }
.type-pill {
  text-align: center;
  padding: 14rpx 0;
  font-size: 23rpx;
  font-weight: 600;
  background: var(--ds-surface-muted);
  border-radius: 999rpx;
  color: var(--ds-text-secondary);
}
.type-pill.active { background: var(--ds-primary); color: #FFFFFF; }
.field { margin-bottom: 20rpx; }
.label { display: block; font-size: 24rpx; font-weight: 600; color: var(--ds-text-primary); margin-bottom: 10rpx; }
.input { background: var(--ds-surface-muted); border-radius: 12rpx; height: 76rpx; padding: 0 20rpx; font-size: 26rpx; }
.textarea { width: 100%; height: 160rpx; background: var(--ds-surface-muted); border-radius: 12rpx; padding: 16rpx 20rpx; font-size: 26rpx; box-sizing: border-box; }
.img-grid { display: flex; flex-wrap: wrap; gap: 14rpx; }
.ev-wrap { position: relative; width: 150rpx; height: 150rpx; }
.ev-img { width: 100%; height: 100%; border-radius: 12rpx; display: block; }
.ev-del {
  position: absolute;
  top: -10rpx;
  right: -10rpx;
  width: 34rpx;
  height: 34rpx;
  line-height: 32rpx;
  text-align: center;
  border-radius: 50%;
  background: rgba(20, 27, 41, 0.72);
  color: #FFFFFF;
  font-size: 22rpx;
}
.ev-add {
  width: 150rpx;
  height: 150rpx;
  border-radius: 12rpx;
  border: 2rpx dashed var(--ds-border-strong);
  background: var(--ds-bg-subtle);
  display: flex;
  align-items: center;
  justify-content: center;
  color: var(--ds-text-secondary);
  font-size: 22rpx;
  font-weight: 600;
}
.submit-full { width: 100%; }

/* 移动端底部安全区域统一兜底 */
page { padding-bottom: constant(safe-area-inset-bottom); padding-bottom: env(safe-area-inset-bottom); }
</style>
