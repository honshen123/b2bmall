<template>
  <view class="manual-page">
    <view class="b2b-card">
      <text class="label">输入快递运单号</text>
      <view class="input-row">
        <input v-model="trackingNo" placeholder="请输入或粘贴快递单号" class="input" confirm-type="search" @confirm="doQuery" />
        <button class="b2b-btn-primary q-btn" :loading="loading" @click="doQuery">查询</button>
      </view>
      <text class="hint">服务端强制校验当前门店身份，仅查询本店待收货订单包裹。</text>
    </view>

    <view v-if="queried">
      <PageState
        :loading="loading"
        :error="errorMsg"
        :empty="!loading && packages.length === 0"
        empty-title="未查到本店待收货包裹"
        empty-desc="请核对运单号是否正确，或确认该包裹是否属于当前门店"
        @retry="doQuery"
      >
        <view v-for="pkg in packages" :key="pkg.id" class="b2b-card">
          <text class="company">{{ pkg.logistics_company }} · {{ pkg.tracking_no }}</text>
          <text v-if="pkg.order_no" class="meta">关联订单：{{ pkg.order_no }}</text>
          <text class="meta">发货时间：{{ pkg.shipped_at }}</text>
          <view class="btn-row">
            <button class="b2b-btn-outline btn" @click="goDetail(pkg)">物流详情</button>
            <button class="b2b-btn-primary btn" @click="confirmReceive(pkg.id)">确认签收</button>
          </view>
        </view>
      </PageState>
    </view>
  </view>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { logisticsApi } from '@/api/logistics'
import type { OrderPackage } from '@/types/models'
import PageState from '@/components/PageState.vue'

const trackingNo = ref('')
const queried = ref(false)
const loading = ref(false)
const errorMsg = ref('')
const packages = ref<OrderPackage[]>([])

async function doQuery() {
  const no = trackingNo.value.trim()
  if (!no) return uni.showToast({ title: '请输入快递运单号', icon: 'none' })
  queried.value = true
  loading.value = true
  errorMsg.value = ''
  try {
    const res = await logisticsApi.scanTrackingNo(no)
    packages.value = res.packages || []
  } catch (e: unknown) {
    errorMsg.value = (e as Error).message
  } finally {
    loading.value = false
  }
}

function goDetail(pkg: OrderPackage) {
  uni.navigateTo({ url: `/pages/logistics/detail?orderId=${pkg.order_id}&packageId=${pkg.id}` })
}

async function confirmReceive(pkgId: number) {
  await logisticsApi.confirmPackageReceive(pkgId)
  uni.showToast({ title: '签收成功', icon: 'success' })
  doQuery()
}
</script>

<style scoped lang="scss">
.manual-page { padding: 24rpx; }
.label { display: block; font-size: 28rpx; font-weight: 700; margin-bottom: 14rpx; }
.input-row { display: flex; gap: 14rpx; }
.input { flex: 1; height: 80rpx; background: var(--ds-bg-subtle); border: 2rpx solid var(--ds-border); border-radius: 10rpx; padding: 0 20rpx; font-size: 27rpx; }
.q-btn { width: 150rpx; height: 80rpx; line-height: 80rpx; margin: 0; font-size: 27rpx; }
.hint { display: block; font-size: 22rpx; color: var(--ds-text-muted); margin-top: 14rpx; }
.company { display: block; font-size: 29rpx; font-weight: 700; margin-bottom: 8rpx; }
.meta { display: block; font-size: 24rpx; color: var(--ds-text-secondary); margin-bottom: 6rpx; }
.btn-row { display: flex; gap: 16rpx; margin-top: 18rpx; }
.btn { flex: 1; margin: 0; }
</style>
