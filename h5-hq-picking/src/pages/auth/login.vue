<template>
  <view class="login-wrap">
    <view class="login-shell">
      <view class="brand-head">
        <view class="brand-mark">HQ</view>
        <view>
          <text class="brand-title">总部供应链配货工作台</text>
          <text class="brand-sub">内部配货专员端 · 门店独立购物车实时协同</text>
        </view>
      </view>

      <view class="hq-card login-card">
        <text class="card-title">员工账号登录</text>
        <text class="card-desc">请使用总部后台分配的配货员账号登录，登录后将先选择目标配货门店。</text>

        <DsAlertBanner v-if="errorMsg" tone="error" :title="errorMsg" />

        <view class="field">
          <text class="label">总部员工账号</text>
          <input v-model="username" placeholder="请输入员工账号" class="hq-input input" cursor-spacing="120" @confirm="doLogin" />
        </view>

        <view class="field">
          <text class="label">登录密码</text>
          <input v-model="password" password placeholder="请输入登录密码" class="hq-input input" cursor-spacing="120" @confirm="doLogin" />
        </view>

        <button class="hq-btn-primary submit-btn" :loading="submitting" @click="doLogin">
          登录配货工作台
        </button>

        <view class="security-note">
          <text class="dot" />
          <text class="note-text">严禁跨店混单：切换门店后自动隔离并重载对应门店服务端购物车</text>
        </view>
      </view>
      <text class="ver-foot b2b-num">Professional Mobile Picking Workbench · v4.0</text>
    </view>
  </view>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { useHqAuthStore } from '@/stores/auth'
import DsAlertBanner from '@/components/DsAlertBanner.vue'

const auth = useHqAuthStore()
const username = ref('')
const password = ref('')
const submitting = ref(false)
const errorMsg = ref('')

async function doLogin() {
  errorMsg.value = ''
  if (!username.value.trim() || !password.value) {
    errorMsg.value = '请输入总部员工账号和登录密码'
    return
  }
  submitting.value = true
  try {
    await auth.login(username.value.trim(), password.value)
    uni.reLaunch({ url: '/pages/store/select' })
  } catch (e: unknown) {
    errorMsg.value = (e as Error).message || '登录失败，请检查账号密码或网络连接'
  } finally {
    submitting.value = false
  }
}
</script>

<style scoped lang="scss">
.login-wrap { min-height: 100vh; background: var(--ds-bg-page); display: flex; align-items: center; justify-content: center; padding: 36rpx 28rpx calc(36rpx + env(safe-area-inset-bottom)); }
.login-shell { width: 100%; max-width: 440px; }
.brand-head { display: flex; align-items: center; gap: 20rpx; margin-bottom: 28rpx; }
.brand-mark { width: 84rpx; height: 84rpx; border-radius: 18rpx; background: var(--ds-primary); color: #FFFFFF; font-size: 32rpx; font-weight: 800; display: flex; align-items: center; justify-content: center; }
.brand-title { display: block; font-size: 36rpx; font-weight: 700; color: var(--ds-text-primary); }
.brand-sub { display: block; font-size: 23rpx; color: var(--ds-text-secondary); margin-top: 6rpx; }
.login-card { padding: 36rpx 30rpx; box-shadow: var(--ds-shadow-sm); }
.card-title { display: block; font-size: 32rpx; font-weight: 700; color: var(--ds-text-primary); }
.card-desc { display: block; font-size: 23rpx; color: var(--ds-text-secondary); margin: 10rpx 0 24rpx; line-height: 1.5; }
.field { margin-bottom: 22rpx; }
.label { display: block; font-size: 24rpx; font-weight: 600; color: var(--ds-text-primary); margin-bottom: 10rpx; }
.input { width: 100%; height: 84rpx; box-sizing: border-box; }
.submit-btn { margin-top: 12rpx; height: var(--ds-ctrl-h-lg); line-height: var(--ds-ctrl-h-lg); }
.security-note { display: flex; align-items: center; gap: 10rpx; margin-top: 24rpx; padding: 16rpx 18rpx; border-radius: 12rpx; background: var(--ds-primary-soft); }
.dot { width: 12rpx; height: 12rpx; border-radius: 50%; background: var(--ds-primary); flex-shrink: 0; }
.note-text { font-size: 22rpx; color: var(--ds-primary-dark); line-height: 1.45; }
.ver-foot { display: block; text-align: center; font-size: 21rpx; color: var(--ds-text-muted); margin-top: 24rpx; }
</style>
