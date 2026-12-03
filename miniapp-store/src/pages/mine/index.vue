<template>
  <view class="mine-page b2b-safe-page">
    <!-- 1. 门店资料卡片（清晰区分审核状态） -->
    <view class="profile-header">
      <view class="avatar">{{ storeInitial }}</view>
      <view class="profile-info">
        <view class="name-row">
          <text class="store-name">{{ storeInfo.storeName }}</text>
          <text class="level-tag" :class="storeInfo.isApproved ? 'ok' : 'pending'">
            {{ storeInfo.isApproved ? (storeInfo.profile?.level_name || '已认证门店') : '资质审核中' }}
          </text>
        </view>
        <text class="user-meta b2b-num">
          {{ authStore.user?.nickname || '门店店长' }}<text v-if="authStore.user?.mobile"> · {{ authStore.user.mobile }}</text>
        </text>
        <view v-if="storeInfo.profile" class="store-pills">
          <text class="s-pill b2b-num">{{ storeInfo.profile.store_code }}</text>
          <text class="s-pill">{{ storeInfo.profile.warehouse_name || '默认主仓' }}</text>
        </view>
      </view>
    </view>

    <!-- 未审核门店专属提示卡片（明确说明价格权限，绝不泄露批发价） -->
    <view v-if="storeInfo.profile && !storeInfo.isApproved" class="audit-card" @click="go('/pages/store/apply')">
      <view class="audit-left">
        <text class="audit-title">
          {{ storeInfo.profile.audit_status === 'REJECTED' ? '门店资质审核未通过' : '门店入驻资质审核中' }}
        </text>
        <text class="audit-desc">
          未审核通过期间仅可浏览零售参考价；审核通过后将自动开通门店批发价与总部集中配货权限。
        </text>
      </view>
      <text class="audit-cta">查看资料 &gt;</text>
    </view>

    <!-- 2. 我的采购订单 -->
    <view class="b2b-card order-panel">
      <view class="panel-head" @click="goOrderList('')">
        <text class="panel-title">我的订单</text>
        <text class="panel-more">全部订单 &gt;</text>
      </view>
      <view class="order-grid">
        <view class="og-item" @click="goOrderList('PENDING_PAY')">
          <view class="og-icon warn">付<text v-if="orderCounts.pendingPay > 0" class="og-badge b2b-num">{{ orderCounts.pendingPay }}</text></view>
          <text class="og-t">待付款</text>
        </view>
        <view class="og-item" @click="goOrderList('PAID_PENDING_SHIP')">
          <view class="og-icon info">发<text v-if="orderCounts.pendingShip > 0" class="og-badge b2b-num">{{ orderCounts.pendingShip }}</text></view>
          <text class="og-t">待发货</text>
        </view>
        <view class="og-item" @click="goOrderList('SHIPPED')">
          <view class="og-icon primary">收<text v-if="orderCounts.shipped > 0" class="og-badge b2b-num">{{ orderCounts.shipped }}</text></view>
          <text class="og-t">待收货</text>
        </view>
        <view class="og-item" @click="goOrderList('COMPLETED')">
          <view class="og-icon ok">完</view>
          <text class="og-t">已完成</text>
        </view>
      </view>
    </view>

    <!-- 3. 采购与履约服务 -->
    <view class="b2b-card menu-group">
      <text class="group-title">采购与履约服务</text>
      <view class="menu-row" @click="go('/pages/picking/list')">
        <text class="m-label">总部配货清单</text>
        <text class="m-sub">核对总部集中配货 &gt;</text>
      </view>
      <view class="menu-row" @click="goTab('/pages/cart/index')">
        <text class="m-label">采购购物车</text>
        <text class="m-sub">双端实时同步 &gt;</text>
      </view>
      <view class="menu-row" @click="go('/pages/logistics/scan')">
        <text class="m-label">微信扫码查件签收</text>
        <text class="m-sub">扫快递条码直达包裹 &gt;</text>
      </view>
      <view class="menu-row" @click="go('/pages/logistics/manual-query')">
        <text class="m-label">手动运单号查询</text>
        <text class="arrow">&gt;</text>
      </view>
      <view class="menu-row" @click="go('/pages/aftersale/apply')">
        <text class="m-label">退换货与售后申请</text>
        <text class="m-sub">{{ orderCounts.afterSales > 0 ? `处理中 ${orderCounts.afterSales} 单 >` : '破损/少件/退货 >' }}</text>
      </view>
      <view class="menu-row" @click="go('/pages/freight/apply')">
        <text class="m-label">售后服务与运费补偿</text>
        <text class="arrow">&gt;</text>
      </view>
    </view>

    <!-- 4. 账户、对账与客服 -->
    <view class="b2b-card menu-group">
      <text class="group-title">门店账户与支持</text>
      <view class="menu-row" @click="go('/pages/purchase/records')">
        <text class="m-label">采购对账单与支付流水</text>
        <text class="arrow">&gt;</text>
      </view>
      <view class="menu-row" @click="go('/pages/address/list')">
        <text class="m-label">收货地址管理</text>
        <text class="arrow">&gt;</text>
      </view>
      <view class="menu-row" @click="go('/pages/store/apply')">
        <text class="m-label">门店入驻与资质资料</text>
        <text class="arrow">&gt;</text>
      </view>
      <view class="menu-row" @click="openNotifications">
        <text class="m-label">消息通知</text>
        <text class="m-sub">配货提醒与审核通知 &gt;</text>
      </view>
      <view class="menu-row" @click="contactSupport">
        <text class="m-label">联系总部客服</text>
        <text class="m-sub">工作日 09:00–18:00 &gt;</text>
      </view>
    </view>

    <button class="logout-btn" @click="handleLogout">退出登录</button>
  </view>
</template>

<script setup lang="ts">
import { computed, reactive } from 'vue'
import { orderApi } from '@/api/order'
import { aftersaleApi } from '@/api/aftersale'
import { onPullDownRefresh, onShow } from '@dcloudio/uni-app'
import { useAuthStore } from '@/stores/auth'
import { useStoreInfoStore } from '@/stores/store'

const authStore = useAuthStore()
const storeInfo = useStoreInfoStore()

const storeInitial = computed(() => (storeInfo.storeName || '门').slice(0, 1))
const orderCounts = reactive({ pendingPay: 0, pendingShip: 0, shipped: 0, afterSales: 0 })

async function loadCounts() {
  const [p1, p2, p3, asRes] = await Promise.all([
    orderApi.list({ status: 'PENDING_PAY', page: 1, page_size: 1 }).catch(() => ({ total: 0 })),
    orderApi.list({ status: 'PAID_PENDING_SHIP', page: 1, page_size: 1 }).catch(() => ({ total: 0 })),
    orderApi.list({ status: 'SHIPPED', page: 1, page_size: 1 }).catch(() => ({ total: 0 })),
    aftersaleApi.list({ page: 1, page_size: 1 }).catch(() => ({ total: 0 }))
  ])
  orderCounts.pendingPay = Number((p1 as any)?.total || 0)
  orderCounts.pendingShip = Number((p2 as any)?.total || 0)
  orderCounts.shipped = Number((p3 as any)?.total || 0)
  orderCounts.afterSales = Number((asRes as any)?.total || 0)
}

function go(url: string) { uni.navigateTo({ url }) }
function goTab(url: string) { uni.switchTab({ url }) }
function goOrderList(status: string) {
  uni.setStorageSync('b2b_order_tab_filter', status)
  uni.navigateTo({ url: '/pages/order/list' })
}

function openNotifications() {
  uni.showModal({
    title: '消息通知',
    content: '总部配货变更、订单发货与门店审核状态通知将通过微信服务通知与小程序内提醒同步。',
    showCancel: false
  })
}

function contactSupport() {
  uni.showModal({
    title: '联系总部供应链客服',
    content: '如需协助处理配货调整、对账开票或售后异常，请联系您的总部对接配货专员。',
    showCancel: false
  })
}

function handleLogout() {
  uni.showModal({
    title: '退出登录',
    content: '确定退出当前门店店长账号吗？',
    success: async (res) => {
      if (!res.confirm) return
      await authStore.logout()
      storeInfo.clear()
      uni.reLaunch({ url: '/pages/auth/login' })
    }
  })
}

onShow(() => { storeInfo.fetchProfile().catch(() => {}); loadCounts() })
onPullDownRefresh(async () => {
  await storeInfo.fetchProfile().catch(() => {})
  uni.stopPullDownRefresh()
})
</script>

<style scoped lang="scss">
.mine-page { padding: 0 32rpx 60rpx; }
.profile-header {
  display: flex;
  align-items: center;
  gap: 22rpx;
  background: var(--ds-bg-card);
  margin: 0 -32rpx 20rpx;
  padding: 32rpx 32rpx 28rpx;
  border-bottom: 1rpx solid var(--ds-border);
}
.avatar { width: 100rpx; height: 100rpx; border-radius: 28rpx; background: var(--ds-primary); color: #FFFFFF; font-size: 40rpx; font-weight: 800; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
.profile-info { flex: 1; min-width: 0; }
.name-row { display: flex; align-items: center; gap: 10rpx; flex-wrap: wrap; }
.store-name { font-size: 34rpx; font-weight: 700; color: var(--ds-text-primary); }
.level-tag { font-size: 19rpx; font-weight: 600; padding: 3rpx 12rpx; border-radius: 999rpx; }
.level-tag.ok { color: var(--ds-primary); background: var(--ds-primary-soft); }
.level-tag.pending { color: var(--ds-warning); background: var(--ds-warning-bg); }
.user-meta { display: block; font-size: 23rpx; color: var(--ds-text-secondary); margin-top: 8rpx; }
.store-pills { display: flex; gap: 10rpx; margin-top: 10rpx; }
.s-pill { font-size: 20rpx; color: var(--ds-text-secondary); background: var(--ds-surface-muted); padding: 3rpx 12rpx; border-radius: 6rpx; }

.audit-card {
  background: var(--ds-warning-bg);
  border-radius: 20rpx;
  padding: 20rpx 24rpx;
  margin-bottom: 18rpx;
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 16rpx;
}
.audit-left { flex: 1; min-width: 0; }
.audit-title { display: block; font-size: 26rpx; font-weight: 700; color: var(--ds-warning); }
.audit-desc { display: block; font-size: 22rpx; color: var(--ds-text-secondary); margin-top: 6rpx; line-height: 1.45; }
.audit-cta { font-size: 22rpx; font-weight: 700; color: var(--ds-warning); flex-shrink: 0; }

.panel-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 22rpx; }
.panel-title { font-size: 29rpx; font-weight: 700; color: var(--ds-text-primary); }
.panel-more { font-size: 23rpx; color: var(--ds-text-muted); }
.order-grid { display: grid; grid-template-columns: repeat(4, 1fr); text-align: center; }
.og-item { display: flex; flex-direction: column; align-items: center; gap: 10rpx; }
.og-icon { width: 64rpx; height: 64rpx; border-radius: 18rpx; display: flex; align-items: center; justify-content: center; font-size: 26rpx; font-weight: 700; }
.og-icon.warn { background: var(--ds-warning-bg); color: var(--ds-warning); }
.og-icon.info { background: var(--ds-info-bg); color: var(--ds-info); }
.og-icon.primary { background: var(--ds-primary-soft); color: var(--ds-primary); }
.og-icon.ok { background: var(--ds-success-bg); color: var(--ds-success); }
.og-t { font-size: 23rpx; font-weight: 600; color: var(--ds-text-primary); }

.menu-group { padding: 20rpx 24rpx 6rpx; }
.group-title { display: block; font-size: 22rpx; font-weight: 600; color: var(--ds-text-muted); margin-bottom: 6rpx; }
.menu-row { display: flex; justify-content: space-between; align-items: center; padding: 24rpx 0; border-bottom: 1rpx solid var(--ds-border); }
.menu-row:last-child { border-bottom: none; }
.m-label { font-size: 27rpx; font-weight: 600; color: var(--ds-text-primary); }
.m-sub { font-size: 22rpx; color: var(--ds-text-muted); }
.arrow { font-size: 24rpx; color: var(--ds-text-muted); }

.logout-btn { margin-top: 24rpx; height: 82rpx; line-height: 82rpx; border-radius: 999rpx; background: var(--ds-bg-card); color: var(--ds-error); font-size: 26rpx; font-weight: 600; border: none; box-shadow: var(--ds-shadow-xs); }

/* 移动端底部安全区域统一兜底 */
page { padding-bottom: constant(safe-area-inset-bottom); padding-bottom: env(safe-area-inset-bottom); }
.og-icon { position: relative; }
.og-badge { position: absolute; top: -8rpx; right: -10rpx; min-width: 30rpx; height: 30rpx; padding: 0 8rpx; border-radius: 999rpx; background: #DC3E42; color: #fff; font-size: 18rpx; font-weight: 700; display: flex; align-items: center; justify-content: center; }
</style>
