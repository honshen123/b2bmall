<template>
  <view class="login-page">
    <view class="brand-header">
      <text class="brand-title">B2B 供应链门店订货</text>
      <text class="brand-sub">总部直供 · 协议专享价 · 实时分仓库存</text>
    </view>

    <view class="b2b-card login-card">
      <view class="tab-bar">
        <text :class="['tab', mode === 'WX' && 'active']" @click="mode = 'WX'">微信快捷登录</text>
        <text :class="['tab', mode === 'SMS' && 'active']" @click="mode = 'SMS'">手机号验证码登录</text>
      </view>

      <view v-if="mode === 'WX'" class="wx-panel">
        <text class="tip">使用店长微信授权登录，自动关联所属认证门店。</text>
        <button class="b2b-btn-primary" :loading="submitting" @click="handleWxLogin">
          微信一键授权登录
        </button>
        <button
          v-if="pendingBindTicket"
          class="b2b-btn-outline bind-btn"
          open-type="getPhoneNumber"
          @getphonenumber="handleBindPhone"
        >
          授权微信手机号完成门店绑定
        </button>
      </view>

      <view v-else class="sms-panel">
        <view class="field">
          <text class="label">店长手机号</text>
          <input v-model="mobile" type="number" maxlength="11" placeholder="请输入11位手机号" class="input" />
        </view>
        <view class="field">
          <text class="label">短信验证码</text>
          <view class="code-row">
            <input v-model="smsCode" type="number" maxlength="6" placeholder="请输入6位验证码" class="input" />
            <button class="sms-btn" :disabled="countdown > 0" @click="handleSendSms">
              {{ countdown > 0 ? `${countdown}s` : '获取验证码' }}
            </button>
          </view>
        </view>
        <button class="b2b-btn-primary" :loading="submitting" @click="handleMobileLogin">
          登录门店工作台
        </button>
      </view>
    </view>
  </view>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { authApi } from '@/api/auth'
import { useAuthStore } from '@/stores/auth'
import { useStoreInfoStore } from '@/stores/store'

const authStore = useAuthStore()
const storeInfo = useStoreInfoStore()

const mode = ref<'WX' | 'SMS'>('WX')
const mobile = ref('')
const smsCode = ref('')
const countdown = ref(0)
const submitting = ref(false)
const pendingBindTicket = ref('')

async function finishLogin() {
  try {
    const profile = await storeInfo.fetchProfile()
    if (!profile || profile.audit_status === 'NOT_APPLIED') {
      uni.reLaunch({ url: '/pages/store/apply' })
      return
    }
  } catch {
    // 若未入驻则引导门店入驻页
  }
  uni.switchTab({ url: '/pages/home/index' })
}

function handleWxLogin() {
  submitting.value = true
  uni.login({
    provider: 'weixin',
    success: async (loginRes) => {
      try {
        const res = await authApi.wxLogin(loginRes.code)
        if (res.need_bind_mobile) {
          pendingBindTicket.value = res.user?.mobile || 'pending'
          uni.showToast({ title: '请点击下方按钮绑定手机号', icon: 'none' })
          return
        }
        authStore.applyLoginResult(res)
        await finishLogin()
      } finally {
        submitting.value = false
      }
    },
    fail: () => {
      submitting.value = false
      uni.showToast({ title: '微信授权调起失败', icon: 'none' })
    }
  })
}

async function handleBindPhone(e: { detail: { code?: string } }) {
  if (!e.detail?.code) {
    uni.showToast({ title: '您取消了手机号授权', icon: 'none' })
    return
  }
  submitting.value = true
  try {
    const res = await authApi.wxBindMobile(e.detail.code, pendingBindTicket.value)
    authStore.applyLoginResult(res)
    await finishLogin()
  } finally {
    submitting.value = false
  }
}

async function handleSendSms() {
  if (!/^1\d{10}$/.test(mobile.value)) {
    uni.showToast({ title: '请输入正确的11位手机号', icon: 'none' })
    return
  }
  await authApi.sendSms(mobile.value)
  uni.showToast({ title: '验证码已发送', icon: 'success' })
  countdown.value = 60
  const timer = setInterval(() => {
    countdown.value -= 1
    if (countdown.value <= 0) clearInterval(timer)
  }, 1000)
}

async function handleMobileLogin() {
  if (!/^1\d{10}$/.test(mobile.value) || smsCode.value.length < 4) {
    uni.showToast({ title: '请输入完整手机号与验证码', icon: 'none' })
    return
  }
  submitting.value = true
  try {
    const res = await authApi.mobileLogin(mobile.value, smsCode.value)
    authStore.applyLoginResult(res)
    await finishLogin()
  } finally {
    submitting.value = false
  }
}
</script>

<style scoped lang="scss">
.login-page {
  min-height: 100vh;
  background: linear-gradient(180deg, var(--ds-primary) 0%, var(--ds-primary) 360rpx, var(--ds-bg-page) 360rpx);
  padding: 80rpx 32rpx 40rpx;
}
.brand-header {
  color: #FFFFFF;
  margin-bottom: 48rpx;
}
.brand-title {
  display: block;
  font-size: 44rpx;
  font-weight: 700;
  margin-bottom: 12rpx;
}
.brand-sub {
  font-size: 26rpx;
  opacity: 0.85;
}
.login-card {
  padding: 36rpx 30rpx;
}
.tab-bar {
  display: flex;
  border-bottom: 2rpx solid var(--ds-border);
  margin-bottom: 32rpx;
}
.tab {
  flex: 1;
  text-align: center;
  padding-bottom: 20rpx;
  font-size: 30rpx;
  color: var(--ds-text-secondary);
}
.tab.active {
  color: var(--ds-primary);
  font-weight: 700;
  border-bottom: 4rpx solid var(--ds-primary);
}
.tip {
  display: block;
  font-size: 26rpx;
  color: var(--ds-text-secondary);
  margin-bottom: 32rpx;
}
.bind-btn {
  margin-top: 20rpx;
}
.field {
  margin-bottom: 24rpx;
}
.label {
  display: block;
  font-size: 26rpx;
  font-weight: 600;
  margin-bottom: 10rpx;
}
.input {
  background: var(--ds-bg-subtle);
  border: 2rpx solid var(--ds-border);
  border-radius: 10rpx;
  height: 82rpx;
  padding: 0 20rpx;
  font-size: 28rpx;
  flex: 1;
}
.code-row {
  display: flex;
  gap: 16rpx;
}
.sms-btn {
  width: 210rpx;
  height: 82rpx;
  line-height: 82rpx;
  background: var(--ds-primary-soft);
  color: var(--ds-primary);
  font-size: 24rpx;
  font-weight: 600;
  border-radius: 10rpx;
}
</style>
