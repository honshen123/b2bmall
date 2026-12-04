<template>
  <div class="login-shell">
    <div class="brand-panel">
      <div class="brand-logo">B2B</div>
      <h1>供应链批发订货商城 · 企业管理中心</h1>
      <p class="lead">
        面向多门店连锁体系的一体化订货、总部配货协同、多仓多包裹履约与聚水潭新版 OpenAPI 管理平台。
      </p>
      <div class="feature-list">
        <div class="feat-item">
          <span class="feat-dot" />
          <span>小程序店长端 · 总部 H5 配货端 · PC 管理后台三端实时协同</span>
        </div>
        <div class="feat-item">
          <span class="feat-dot" />
          <span>门店独立协议价、MOQ/整箱校验与 15 分钟库存预占防护</span>
        </div>
        <div class="feat-item">
          <span class="feat-dot" />
          <span>聚水潭新版 OpenAPI 订单推送、分仓库存对账与微信支付动态配置</span>
        </div>
      </div>
    </div>

    <div class="form-panel">
      <div class="login-card">
        <div class="card-head">
          <h2>管理员登录</h2>
          <p>请使用总部管理员账号登录后台系统</p>
        </div>
        <el-form ref="formRef" :model="form" :rules="rules" label-position="top" size="large">
          <el-form-item label="管理员账号" prop="username">
            <el-input v-model="form.username" placeholder="请输入管理员账号" />
          </el-form-item>
          <el-form-item label="登录密码" prop="password">
            <el-input
              v-model="form.password"
              type="password"
              show-password
              placeholder="请输入登录密码"
              @keyup.enter="submit"
            />
          </el-form-item>
          <el-button type="primary" class="submit-btn" :loading="loading" @click="submit">
            登录管理后台
          </el-button>
        </el-form>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import type { FormInstance } from 'element-plus'
import { useAdminAuthStore } from '@/stores/auth'

const router = useRouter()
const auth = useAdminAuthStore()
const formRef = ref<FormInstance>()
const loading = ref(false)
const form = reactive({ username: '', password: '' })
const rules = {
  username: [{ required: true, message: '请输入账号', trigger: 'blur' }],
  password: [{ required: true, message: '请输入密码', trigger: 'blur' }]
}

async function submit() {
  await formRef.value?.validate()
  loading.value = true
  try {
    await auth.login(form.username, form.password)
    router.replace('/dashboard')
  } finally {
    loading.value = false
  }
}
</script>

<style scoped lang="scss">
.login-shell {
  min-height: 100vh;
  display: grid;
  grid-template-columns: 1.1fr 1fr;
  background: var(--ds-bg-page);
}

.brand-panel {
  background: var(--ds-sidebar-bg);
  color: #FFFFFF;
  padding: 64px 56px;
  display: flex;
  flex-direction: column;
  justify-content: center;
}

.brand-logo {
  width: 48px;
  height: 48px;
  border-radius: 12px;
  background: var(--ds-primary);
  font-weight: 800;
  font-size: 16px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  margin-bottom: 24px;
}

.brand-panel h1 {
  font-size: 28px;
  line-height: 1.35;
  margin: 0 0 14px;
  font-weight: 700;
}

.lead {
  font-size: 14px;
  color: rgba(255, 255, 255, 0.78);
  line-height: 1.7;
  max-width: 460px;
  margin: 0 0 32px;
}

.feature-list {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.feat-item {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 13px;
  color: rgba(255, 255, 255, 0.88);
}

.feat-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: var(--ds-primary-accent);
  flex-shrink: 0;
}

.form-panel {
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 36px;
}

.login-card {
  width: 100%;
  max-width: 400px;
  background: var(--ds-bg-card);
  border: 1px solid var(--ds-border);
  border-radius: 16px;
  padding: 36px 32px;
  box-shadow: var(--ds-shadow-sm);
}

.card-head h2 {
  margin: 0;
  font-size: 22px;
  font-weight: 700;
  color: var(--ds-text-primary);
}

.card-head p {
  margin: 8px 0 26px;
  font-size: 13px;
  color: var(--ds-text-secondary);
}

.submit-btn {
  width: 100%;
  margin-top: 8px;
  height: 44px;
  font-weight: 600;
}

@media (max-width: 900px) {
  .login-shell { grid-template-columns: 1fr; }
  .brand-panel { display: none; }
}
</style>
