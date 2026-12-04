<template>
  <view class="freight-page">
    <view class="notice-strip">
      <text class="notice-title">线下运费补偿说明</text>
      <text class="notice-desc">退货运费补偿由总部财务核验后线下打款并登记打款渠道、流水号与凭证，不并入微信支付原路退款。</text>
    </view>

    <view class="b2b-card">
      <text class="sec-title">提交运费补偿登记</text>
      <input v-model="afterSaleIdInput" type="number" placeholder="关联售后单 ID" class="input"  cursor-spacing="100"/>
      <input v-model="amount" type="digit" placeholder="申请补偿运费金额（元）" class="input"  cursor-spacing="100"/>
      <textarea v-model="reason" placeholder="补偿说明（如：总部错发退回垫付运费）" class="textarea" />
      <view class="img-grid">
        <view v-for="(u, i) in vouchers" :key="i" class="v-wrap">
          <image :src="u" mode="aspectFill" class="v-img" />
          <text class="v-del" @click="vouchers.splice(i, 1)">×</text>
        </view>
        <view v-if="vouchers.length < 4" class="v-add" @click="chooseVoucher">+ 快递底单</view>
      </view>
      <button class="b2b-btn-primary submit-btn" :loading="submitting" @click="submitComp">提交补偿登记</button>
    </view>

    <view class="b2b-card">
      <text class="sec-title">本店历史运费补偿记录</text>
      <PageState :loading="loading" :empty="!loading && records.length === 0" empty-title="暂无补偿记录">
        <view v-for="r in records" :key="r.id" class="rec-row">
          <view class="rec-top">
            <text class="rec-no b2b-num">{{ r.comp_no }}</text>
            <DsStatusTag
              :label="r.payout_status === 'PAID' ? '已线下打款' : String(r.payout_status || '待打款')"
              :tone="r.payout_status === 'PAID' ? 'success' : 'warning'"
            />
          </view>
          <text class="rec-amt b2b-num">补偿金额 ¥{{ r.amount }}</text>
          <text class="rec-meta">{{ r.reason }}</text>
          <text v-if="r.payout_tx_no" class="rec-meta b2b-num">财务流水：{{ r.payout_channel }} / {{ r.payout_tx_no }}</text>
        </view>
      </PageState>
    </view>
  </view>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import { aftersaleApi } from '@/api/aftersale'
import { uploadFile } from '@/utils/request'
import type { FreightCompRecord } from '@/types/models'
import PageState from '@/components/PageState.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'

const afterSaleIdInput = ref('')
const amount = ref('')
const reason = ref('')
const vouchers = ref<string[]>([])
const records = ref<FreightCompRecord[]>([])
const loading = ref(false)
const submitting = ref(false)

async function loadRecords() {
  loading.value = true
  try {
    const res = await aftersaleApi.listFreightComps({ page: 1, page_size: 20 })
    records.value = res.list
  } finally {
    loading.value = false
  }
}

function chooseVoucher() {
  uni.chooseImage({
    count: 4 - vouchers.value.length,
    sizeType: ['compressed'],
    success: async (res) => {
      uni.showLoading({ title: '上传中...' })
      try {
        for (const p of res.tempFilePaths) {
          const up = await uploadFile(p, 'freight', 'IMAGE')
          vouchers.value.push(up.url)
        }
      } finally {
        uni.hideLoading()
      }
    }
  })
}

async function submitComp() {
  if (!afterSaleIdInput.value || !amount.value || !reason.value.trim()) {
    return uni.showToast({ title: '请完整填写售后单ID、金额与说明', icon: 'none' })
  }
  submitting.value = true
  try {
    await aftersaleApi.applyFreightComp({
      after_sale_id: Number(afterSaleIdInput.value),
      amount: amount.value,
      reason: reason.value.trim(),
      voucher_urls: vouchers.value
    })
    uni.showToast({ title: '运费补偿已登记', icon: 'success' })
    amount.value = ''
    reason.value = ''
    vouchers.value = []
    loadRecords()
  } finally {
    submitting.value = false
  }
}

onLoad((opts) => { if (opts?.afterSaleId) afterSaleIdInput.value = String(opts.afterSaleId) })
onMounted(loadRecords)
</script>

<style scoped lang="scss">
.freight-page { padding: 20rpx 20rpx 48rpx; }
.notice-strip {
  background: var(--ds-warning-bg);
  border-radius: 16rpx;
  padding: 18rpx 22rpx;
  margin-bottom: 18rpx;
}
.notice-title { display: block; font-size: 26rpx; font-weight: 700; color: var(--ds-warning); }
.notice-desc { display: block; font-size: 22rpx; color: var(--ds-text-secondary); margin-top: 6rpx; line-height: 1.5; }
.sec-title { display: block; font-size: 28rpx; font-weight: 700; color: var(--ds-text-primary); margin-bottom: 16rpx; }
.input { background: var(--ds-surface-muted); border-radius: 12rpx; height: 76rpx; padding: 0 20rpx; margin-bottom: 16rpx; font-size: 26rpx; }
.textarea { width: 100%; height: 140rpx; background: var(--ds-surface-muted); border-radius: 12rpx; padding: 16rpx 20rpx; margin-bottom: 16rpx; font-size: 26rpx; box-sizing: border-box; }
.img-grid { display: flex; flex-wrap: wrap; gap: 14rpx; margin-bottom: 22rpx; }
.v-wrap { position: relative; width: 140rpx; height: 140rpx; }
.v-img { width: 100%; height: 100%; border-radius: 12rpx; display: block; }
.v-del {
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
.v-add {
  width: 140rpx;
  height: 140rpx;
  border-radius: 12rpx;
  border: 2rpx dashed var(--ds-border-strong);
  background: var(--ds-bg-subtle);
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 22rpx;
  font-weight: 600;
  color: var(--ds-text-secondary);
}
.rec-row { padding: 16rpx 0; border-bottom: 1rpx solid var(--ds-border); }
.rec-row:last-child { border-bottom: none; padding-bottom: 0; }
.rec-top { display: flex; justify-content: space-between; align-items: center; }
.rec-no { font-size: 26rpx; font-weight: 700; color: var(--ds-text-primary); }
.rec-amt { display: block; font-size: 28rpx; font-weight: 700; color: var(--ds-primary); margin-top: 8rpx; }
.rec-meta { display: block; font-size: 22rpx; color: var(--ds-text-secondary); margin-top: 6rpx; }

/* 移动端底部安全区域统一兜底 */
page { padding-bottom: constant(safe-area-inset-bottom); padding-bottom: env(safe-area-inset-bottom); }
</style>
