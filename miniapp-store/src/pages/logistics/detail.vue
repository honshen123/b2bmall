<template>
  <view class="logistics-page">
    <PageState
      :loading="loading"
      :error="errorMsg"
      :empty="!loading && packages.length === 0"
      empty-title="暂未出库发货"
      empty-desc="聚水潭仓库完成出库后将按包裹独立同步运单号"
      @retry="loadShipments"
    >
      <view class="summary-strip">
        本订单共拆分为 <text class="bold b2b-num">{{ packages.length }}</text> 个独立包裹，每个包裹独立追踪与签收
      </view>

      <!-- 独立多包裹卡片列表（绝不合并多个运单） -->
      <view v-for="(pkg, idx) in packages" :key="pkg.id" class="pkg-card">
        <view class="pkg-head">
          <view class="pkg-head-left">
            <view class="pkg-title-row">
              <text class="pkg-badge b2b-num">包裹 {{ idx + 1 }}</text>
              <text class="pkg-company">{{ pkg.logistics_company }}</text>
            </view>
            <text class="track-no b2b-num" @click="copyNo(pkg.tracking_no)">
              运单号 {{ pkg.tracking_no }} · 复制
            </text>
            <text class="pkg-meta b2b-num">
              {{ pkg.warehouse_name ? `${pkg.warehouse_name} · ` : '' }}发货时间 {{ pkg.shipped_at || '-' }}
            </text>
          </view>
          <DsStatusTag
            :label="pkg.package_status === 'RECEIVED' ? '已签收' : '运输中'"
            :tone="pkg.package_status === 'RECEIVED' ? 'success' : 'info'"
          />
        </view>

        <view class="pkg-body">
          <view v-if="pkg.items && pkg.items.length > 0" class="pkg-items">
            <text class="sub-label">包裹内商品 ({{ pkg.items.length }} 项)</text>
            <view v-for="(it, j) in pkg.items" :key="j" class="pkg-item-line">
              <text class="pi-name">{{ it.product_name || it.sku_name }}</text>
              <text class="pi-qty b2b-num">× {{ it.qty }}</text>
            </view>
          </view>

          <view class="trace-box">
            <text class="sub-label">物流轨迹</text>
            <view v-if="!(tracesByPkg[pkg.id]?.length)" class="trace-empty">暂无轨迹节点，可点击下方刷新</view>
            <view
              v-for="(tr, i) in (tracesByPkg[pkg.id] || []).slice(0, 5)"
              :key="tr.id"
              class="trace-row"
              :class="{ latest: i === 0 }"
            >
              <view class="t-dot" />
              <view class="t-content">
                <text class="t-desc">{{ tr.trace_desc }}</text>
                <text class="t-time b2b-num">{{ tr.trace_time }}</text>
              </view>
            </view>
          </view>
        </view>

        <view class="pkg-foot">
          <button class="b2b-btn-outline btn-sm" @click="reloadTraces(pkg.id)">刷新轨迹</button>
          <button
            v-if="pkg.package_status !== 'RECEIVED'"
            class="b2b-btn-primary btn-sm"
            @click="confirmReceive(pkg.id)"
          >
            确认包裹 {{ idx + 1 }} 签收
          </button>
        </view>
      </view>
    </PageState>
  </view>
</template>

<script setup lang="ts">
import { reactive, ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import { logisticsApi } from '@/api/logistics'
import type { LogisticsTrace, OrderPackage } from '@/types/models'
import PageState from '@/components/PageState.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'

type PackageWithMeta = OrderPackage & {
  warehouse_name?: string
  items?: Array<{ product_name?: string; sku_name?: string; qty: number }>
}

const orderId = ref(0)
const packages = ref<PackageWithMeta[]>([])
const tracesByPkg = reactive<Record<number, LogisticsTrace[]>>({})
const loading = ref(false)
const errorMsg = ref('')

async function loadShipments() {
  loading.value = true
  errorMsg.value = ''
  try {
    const res = await logisticsApi.getOrderShipments(orderId.value)
    packages.value = (res.packages as PackageWithMeta[]) || []
    await Promise.all(packages.value.map((p) => reloadTraces(p.id)))
  } catch (e: unknown) {
    errorMsg.value = (e as Error).message
  } finally {
    loading.value = false
  }
}

async function reloadTraces(pkgId: number) {
  try {
    const res = await logisticsApi.getPackageTraces(pkgId)
    tracesByPkg[pkgId] = res.traces || []
  } catch {
    tracesByPkg[pkgId] = []
  }
}

function copyNo(no: string) { uni.setClipboardData({ data: no }) }

function confirmReceive(pkgId: number) {
  uni.showModal({
    title: '确认包裹签收',
    content: '确认该独立包裹已到店验收无误？',
    success: async (res) => {
      if (!res.confirm) return
      await logisticsApi.confirmPackageReceive(pkgId)
      uni.showToast({ title: '已确认签收', icon: 'success' })
      await loadShipments()
    }
  })
}

onLoad((opts) => {
  orderId.value = Number(opts?.orderId || 0)
  if (orderId.value > 0) loadShipments()
})
</script>

<style scoped lang="scss">
.logistics-page { padding: 20rpx 20rpx 56rpx; }
.summary-strip {
  font-size: 23rpx;
  color: var(--ds-text-secondary);
  background: var(--ds-primary-soft);
  padding: 14rpx 20rpx;
  border-radius: 14rpx;
  margin-bottom: 18rpx;
}
.bold { font-weight: 700; color: var(--ds-primary); }

.pkg-card {
  background: var(--ds-bg-card);
  border-radius: 20rpx;
  overflow: hidden;
  margin-bottom: 20rpx;
  box-shadow: var(--ds-shadow-xs);
}
.pkg-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 12rpx;
  padding: 20rpx 24rpx;
  background: var(--ds-bg-subtle);
  border-bottom: 1rpx solid var(--ds-border);
}
.pkg-title-row { display: flex; align-items: center; gap: 10rpx; }
.pkg-badge {
  font-size: 20rpx;
  font-weight: 700;
  color: #FFFFFF;
  background: var(--ds-primary);
  padding: 2rpx 12rpx;
  border-radius: 999rpx;
}
.pkg-company { font-size: 28rpx; font-weight: 700; color: var(--ds-text-primary); }
.track-no { display: block; font-size: 23rpx; color: var(--ds-primary); margin-top: 8rpx; font-weight: 600; }
.pkg-meta { display: block; font-size: 21rpx; color: var(--ds-text-secondary); margin-top: 4rpx; }

.pkg-body { padding: 18rpx 24rpx 8rpx; }
.sub-label { display: block; font-size: 22rpx; font-weight: 700; color: var(--ds-text-muted); margin-bottom: 12rpx; }
.pkg-items { padding-bottom: 16rpx; margin-bottom: 16rpx; border-bottom: 1rpx solid var(--ds-border); }
.pkg-item-line { display: flex; justify-content: space-between; font-size: 24rpx; padding: 6rpx 0; color: var(--ds-text-primary); }
.pi-qty { font-weight: 700; color: var(--ds-text-secondary); }

.trace-empty { font-size: 23rpx; color: var(--ds-text-muted); padding: 10rpx 0 18rpx; }
.trace-row { display: flex; gap: 16rpx; padding: 0 0 20rpx 22rpx; margin-left: 10rpx; border-left: 2rpx solid var(--ds-border); position: relative; }
.trace-row:last-child { border-left-color: transparent; }
.t-dot { width: 14rpx; height: 14rpx; border-radius: 50%; background: var(--ds-border-strong); position: absolute; left: -8rpx; top: 8rpx; }
.trace-row.latest .t-dot { background: var(--ds-primary); box-shadow: 0 0 0 6rpx rgba(36, 87, 167, 0.14); }
.t-desc { display: block; font-size: 24rpx; color: var(--ds-text-primary); line-height: 1.45; }
.t-time { display: block; font-size: 21rpx; color: var(--ds-text-muted); margin-top: 4rpx; }

.pkg-foot {
  display: flex;
  justify-content: flex-end;
  gap: 14rpx;
  padding: 16rpx 24rpx;
  background: var(--ds-bg-subtle);
  border-top: 1rpx solid var(--ds-border);
}
.btn-sm { padding: 0 26rpx; height: 64rpx; line-height: 62rpx; font-size: 23rpx; margin: 0; }

/* 移动端底部安全区域统一兜底 */
page { padding-bottom: constant(safe-area-inset-bottom); padding-bottom: env(safe-area-inset-bottom); }
</style>
