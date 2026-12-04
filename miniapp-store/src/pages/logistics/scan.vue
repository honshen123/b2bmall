<template>
  <view class="scan-page">
    <view class="b2b-card hero">
      <text class="title">扫码查件与到店签收</text>
      <text class="desc">使用微信扫一扫读取快递面单条码；系统由服务端严格核验当前门店身份，仅返回本店待收货订单包裹。</text>
      <button class="b2b-btn-primary scan-btn" @click="startScan">立即扫描快递面单条码</button>
      <button class="b2b-btn-outline manual-btn" @click="goManual">面单破损？手动输入运单号</button>
    </view>

    <view v-if="lastCode" class="result-wrap">
      <PageState
        :loading="loading"
        :error="errorMsg"
        :empty="!loading && packages.length === 0"
        empty-title="未匹配到本店待收货包裹"
        :empty-desc="`运单号 ${lastCode} 不属于当前门店或已完成签收`"
        @retry="queryCode(lastCode)"
      >
        <view v-for="pkg in packages" :key="pkg.id" class="b2b-card pkg-card">
          <view class="row">
            <text class="company">{{ pkg.logistics_company }}</text>
            <text class="tag-pending">本店待收货</text>
          </view>
          <text class="meta">运单号：{{ pkg.tracking_no }}</text>
          <text v-if="pkg.order_no" class="meta">关联订单：{{ pkg.order_no }}</text>
          <view class="btn-row">
            <button class="b2b-btn-outline btn" @click="goDetail(pkg)">查看轨迹</button>
            <button class="b2b-btn-primary btn" @click="confirmReceive(pkg.id)">确认到店签收</button>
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

const lastCode = ref('')
const packages = ref<OrderPackage[]>([])
const loading = ref(false)
const errorMsg = ref('')

function startScan() {
  uni.scanCode({
    onlyFromCamera: false,
    scanType: ['barCode', 'qrCode'],
    success: (res) => {
      const code = (res.result || '').trim()
      if (!code) return uni.showToast({ title: '未识别到有效条码', icon: 'none' })
      queryCode(code)
    },
    fail: () => {
      uni.showToast({ title: '扫码已取消', icon: 'none' })
    }
  })
}

async function queryCode(code: string) {
  lastCode.value = code
  loading.value = true
  errorMsg.value = ''
  try {
    const res = await logisticsApi.scanTrackingNo(code)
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

function confirmReceive(pkgId: number) {
  uni.showModal({
    title: '确认到店签收',
    content: '确认该快递包裹货物完好并完成签收？',
    success: async (res) => {
      if (!res.confirm) return
      await logisticsApi.confirmPackageReceive(pkgId)
      uni.showToast({ title: '签收成功', icon: 'success' })
      queryCode(lastCode.value)
    }
  })
}

function goManual() {
  uni.navigateTo({ url: '/pages/logistics/manual-query' })
}
</script>

<style scoped lang="scss">
.scan-page { padding: 24rpx; }
.hero { text-align: center; padding: 36rpx 28rpx; }
.title { display: block; font-size: 34rpx; font-weight: 700; color: var(--ds-primary); margin-bottom: 12rpx; }
.desc { display: block; font-size: 24rpx; color: var(--ds-text-secondary); line-height: 1.6; margin-bottom: 28rpx; }
.scan-btn { margin-bottom: 18rpx; }
.row { display: flex; justify-content: space-between; align-items: center; margin-bottom: 10rpx; }
.company { font-size: 30rpx; font-weight: 700; }
.tag-pending { background: var(--ds-warning-bg); color: var(--ds-warning); font-size: 22rpx; padding: 4rpx 14rpx; border-radius: 8rpx; font-weight: 600; }
.meta { display: block; font-size: 25rpx; color: var(--ds-text-secondary); margin-bottom: 8rpx; }
.btn-row { display: flex; gap: 16rpx; margin-top: 18rpx; }
.btn { flex: 1; margin: 0; }
</style>
