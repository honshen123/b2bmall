<template>
  <view class="banner-sticky">
    <view class="store-banner">
      <view class="left">
        <view class="title-line">
          <text class="badge">当前配货门店</text>
          <text class="name">{{ activeStore.current?.store_name || '未选择门店' }}</text>
        </view>
        <view v-if="activeStore.current" class="meta-line">
          <text class="meta-pill">{{ activeStore.current.store_code }}</text>
          <text class="meta-text">{{ activeStore.current.warehouse_name || '默认主仓' }}</text>
          <text v-if="activeStore.current.level_name" class="meta-text">· {{ activeStore.current.level_name }}</text>
          <text class="sync-pill">实时协同</text>
        </view>
      </view>
      <view class="right">
        <button class="wb-btn" @click="go('/pages/workbench/index')">工作台</button>
        <button class="switch-btn" @click="goSelect">切换门店</button>
      </view>
    </view>

    <scroll-view scroll-x class="sub-nav-scroll">
      <view class="sub-nav">
        <view
          v-for="item in navItems"
          :key="item.url"
          class="nav-item"
          :class="{ active: currentRoute === item.route }"
          @click="go(item.url)"
        >
          <text class="nav-text">{{ item.label }}</text>
          <text v-if="item.badge && item.badge > 0" class="nav-badge b2b-num">{{ item.badge }}</text>
        </view>
      </view>
    </scroll-view>
  </view>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useActiveStoreStore } from '@/stores/activeStore'
import { useHqCartStore } from '@/stores/cart'

const props = defineProps<{ active?: string }>()

const activeStore = useActiveStoreStore()
const cartStore = useHqCartStore()

const currentRoute = computed(() => {
  if (props.active) return props.active
  const pages = getCurrentPages()
  const cur = pages[pages.length - 1]
  return cur?.route || ''
})

const navItems = computed(() => [
  { label: '选品配货', route: 'pages/picking/catalog', url: '/pages/picking/catalog', badge: 0 },
  { label: '配货车', route: 'pages/cart/index', url: '/pages/cart/index', badge: cartStore.totalQty },
  { label: '配货记录', route: 'pages/picking/history', url: '/pages/picking/history', badge: 0 },
  { label: '历史订单', route: 'pages/store/orders', url: '/pages/store/orders', badge: 0 },
  { label: '售后记录', route: 'pages/store/aftersales', url: '/pages/store/aftersales', badge: 0 },
  { label: '采购看板', route: 'pages/store/stats', url: '/pages/store/stats', badge: 0 }
])

function goSelect() {
  uni.navigateTo({ url: '/pages/store/select' })
}

function go(url: string) {
  if (`/${currentRoute.value}` === url) return
  uni.redirectTo({ url })
}
</script>

<style scoped lang="scss">
.banner-sticky {
  position: sticky;
  top: 0;
  z-index: 25;
  box-shadow: var(--ds-shadow-xs);
}

.store-banner {
  background: var(--ds-primary-dark);
  color: #FFFFFF;
  padding: 20rpx 24rpx;
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 16rpx;
}

.left {
  flex: 1;
  min-width: 0;
}

.title-line {
  display: flex;
  align-items: center;
  gap: 10rpx;
  flex-wrap: wrap;
}

.badge {
  display: inline-block;
  background: rgba(79, 131, 241, 0.35);
  border: 2rpx solid rgba(255, 255, 255, 0.28);
  color: #FFFFFF;
  font-size: 20rpx;
  padding: 2rpx 10rpx;
  border-radius: 8rpx;
  font-weight: 600;
}

.name {
  font-size: 30rpx;
  font-weight: 700;
  color: #FFFFFF;
}

.meta-line {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10rpx;
  margin-top: 8rpx;
}

.meta-pill {
  font-size: 20rpx;
  background: rgba(255, 255, 255, 0.14);
  color: var(--ds-primary-light);
  padding: 2rpx 10rpx;
  border-radius: 6rpx;
  font-weight: 600;
}

.meta-text {
  font-size: 22rpx;
  color: rgba(255, 255, 255, 0.82);
}

.sync-pill {
  font-size: 20rpx;
  background: rgba(22, 163, 106, 0.25);
  color: #A7F3D0;
  padding: 2rpx 10rpx;
  border-radius: 6rpx;
  font-weight: 600;
}

.right {
  display: flex;
  align-items: center;
  gap: 10rpx;
  flex-shrink: 0;
}

.wb-btn {
  background: rgba(255, 255, 255, 0.12);
  color: #FFFFFF;
  font-size: 22rpx;
  padding: 0 18rpx;
  height: 58rpx;
  line-height: 58rpx;
  border-radius: 10rpx;
  margin: 0;
  border: none;
}

.switch-btn {
  background: #FFFFFF;
  color: var(--ds-primary-dark);
  font-size: 23rpx;
  font-weight: 700;
  padding: 0 22rpx;
  height: 58rpx;
  line-height: 58rpx;
  border-radius: 10rpx;
  margin: 0;
  border: none;
}

.sub-nav-scroll {
  background: var(--ds-bg-card);
  border-bottom: 2rpx solid var(--ds-border);
  white-space: nowrap;
}

.sub-nav {
  display: flex;
  align-items: center;
  padding: 0 16rpx;
}

.nav-item {
  position: relative;
  display: inline-flex;
  align-items: center;
  gap: 8rpx;
  padding: 20rpx 20rpx;
  color: var(--ds-text-secondary);
  font-size: 25rpx;
  font-weight: 600;
  flex-shrink: 0;
}

.nav-item.active {
  color: var(--ds-primary);
}

.nav-item.active::after {
  content: '';
  position: absolute;
  left: 20rpx;
  right: 20rpx;
  bottom: 0;
  height: 6rpx;
  border-radius: 6rpx 6rpx 0 0;
  background: var(--ds-primary);
}

.nav-badge {
  background: var(--ds-primary);
  color: #FFFFFF;
  font-size: 20rpx;
  font-weight: 700;
  min-width: 32rpx;
  height: 32rpx;
  line-height: 32rpx;
  text-align: center;
  padding: 0 8rpx;
  border-radius: 999rpx;
}
</style>
