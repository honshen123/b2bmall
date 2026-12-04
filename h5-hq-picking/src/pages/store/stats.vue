<template>
  <view class="h5-container">
    <ActiveStoreBanner active="pages/store/stats" />

    <view class="body">
      <DsStateBlock
        :loading="loading"
        :empty="!loading && !stats"
        empty-title="暂无门店采购统计数据"
        empty-desc="请先确认已选定合作门店并完成至少一笔订货"
      >
        <template v-if="stats">
          <view v-if="activeStore.current" class="hq-sheet">
            <view class="hq-sheet-head">
              <view>
                <text class="hq-section-title">{{ activeStore.current.store_name }}</text>
                <text class="sp-sub">
                  {{ activeStore.current.store_code }} · {{ activeStore.current.warehouse_name || '默认主仓' }} ·
                  {{ activeStore.current.level_name || '标准门店' }}
                </text>
              </view>
              <DsStatusTag label="协议合作中" tone="success" />
            </view>
            <view class="sp-body">
              <text class="sp-contact">
                店长联系人：{{ activeStore.current.contact_name }} ({{ activeStore.current.contact_mobile }})
              </text>
            </view>
          </view>

          <!-- 4 项真实 API 统计 KPI -->
          <view class="kpi-grid tablet-grid-2">
            <DsKpiCard
              label="累计采购订单数"
              :value="formatQty(stats.total_orders as number)"
              hint="历史已创建正式订货单"
              tone="primary"
            />
            <DsKpiCard
              label="累计采购金额"
              :value="formatCurrency(stats.total_amount as string | number)"
              hint="按门店实际结算金额统计"
              tone="primary"
            />
            <DsKpiCard
              label="进行中配货清单"
              :value="formatQty(stats.active_picking_lists as number)"
              hint="待店长确认或待付款清单"
            />
            <DsKpiCard
              label="累计售后单数"
              :value="formatQty(stats.total_after_sales as number)"
              hint="含退货退款及运费补偿单"
              :tone="Number(stats.total_after_sales || 0) > 0 ? 'warning' : 'success'"
            />
          </view>

          <!-- 趋势与商品采购排行（严格使用真实 API 字段，无数据时诚实展示空状态） -->
          <view class="tablet-grid-2">
            <view class="hq-sheet">
              <view class="hq-sheet-head"><text class="hq-section-title">商品采购排行</text></view>
              <view class="panel-pad">
                <view v-if="topProducts.length === 0" class="empty-inline">
                  后端统计接口暂未返回该门店商品排行明细
                </view>
                <view v-for="(item, idx) in topProducts" :key="idx" class="rank-row">
                  <text class="rank-name">{{ idx + 1 }}. {{ item.product_name || item.name }}</text>
                  <text class="rank-val b2b-num">{{ formatCurrency(item.amount as number) }}</text>
                </view>
              </view>
            </view>

            <view class="hq-sheet">
              <view class="hq-sheet-head"><text class="hq-section-title">近期采购趋势</text></view>
              <view class="panel-pad">
                <view v-if="trendList.length === 0" class="empty-inline">
                  后端统计接口暂未返回按日采购趋势序列
                </view>
                <view v-for="(t, idx) in trendList" :key="idx" class="rank-row">
                  <text class="rank-name b2b-num">{{ t.date }}</text>
                  <text class="rank-val b2b-num">{{ formatCurrency(t.amount as number) }}</text>
                </view>
              </view>
            </view>
          </view>
        </template>
      </DsStateBlock>
    </view>
  </view>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { h5Api } from '@/api/h5'
import { useActiveStoreStore } from '@/stores/activeStore'
import { formatCurrency, formatQty } from '@/utils/format'
import ActiveStoreBanner from '@/components/ActiveStoreBanner.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'
import DsKpiCard from '@/components/DsKpiCard.vue'
import DsStateBlock from '@/components/DsStateBlock.vue'

const activeStore = useActiveStoreStore()
const stats = ref<Record<string, unknown> | null>(null)
const loading = ref(false)

const topProducts = computed(() =>
  Array.isArray(stats.value?.top_products) ? (stats.value?.top_products as Array<Record<string, unknown>>) : []
)
const trendList = computed(() =>
  Array.isArray(stats.value?.daily_trend) ? (stats.value?.daily_trend as Array<Record<string, unknown>>) : []
)

onMounted(async () => {
  if (!activeStore.storeId) return
  loading.value = true
  try {
    stats.value = await h5Api.getStoreStats(activeStore.storeId)
  } finally {
    loading.value = false
  }
})
</script>

<style scoped lang="scss">
.body { padding: 20rpx 24rpx 48rpx; }
.sp-sub { display: block; font-size: 21rpx; color: var(--ds-text-secondary); margin-top: 4rpx; }
.sp-body { padding: 16rpx 22rpx; }
.sp-contact { font-size: 23rpx; color: var(--ds-text-secondary); }
.kpi-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14rpx; margin-bottom: 18rpx; }
.panel-pad { padding: 18rpx 22rpx; }
.empty-inline { padding: 36rpx 16rpx; text-align: center; font-size: 23rpx; color: var(--ds-text-muted); }
.rank-row { display: flex; justify-content: space-between; padding: 12rpx 0; border-bottom: 1rpx solid var(--ds-border); font-size: 24rpx; }
.rank-row:last-child { border-bottom: none; }
.rank-name { color: var(--ds-text-primary); font-weight: 600; }
.rank-val { color: var(--ds-primary); font-weight: 700; }
</style>
