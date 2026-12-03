<template>
  <view class="page-wrap">
    <PageState :loading="loading" :error="errorMsg" @retry="loadProfile">
      <view v-if="existing && existing.audit_status !== 'NOT_APPLIED'" class="b2b-card status-banner">
        <text class="banner-title">当前门店入驻状态：{{ statusText }}</text>
        <text v-if="existing.audit_remark" class="banner-sub">审核备注：{{ existing.audit_remark }}</text>
      </view>

      <view class="b2b-card">
        <view class="field">
          <text class="label">门店全称 *</text>
          <input v-model="form.store_name" placeholder="请输入营业执照或加盟门店名称" class="input" />
        </view>
        <view class="field">
          <text class="label">店长/联系人 *</text>
          <input v-model="form.contact_name" placeholder="请输入联系人姓名" class="input" />
        </view>
        <view class="field">
          <text class="label">联系电话 *</text>
          <input v-model="form.contact_mobile" type="number" maxlength="11" placeholder="请输入联系电话" class="input" />
        </view>
        <view class="field-row">
          <input v-model="form.province" placeholder="省" class="input" />
          <input v-model="form.city" placeholder="市" class="input" />
          <input v-model="form.district" placeholder="区/县" class="input" />
        </view>
        <view class="field">
          <text class="label">详细经营地址 *</text>
          <input v-model="form.address" placeholder="街道、门牌号" class="input" />
        </view>
        <view class="field">
          <text class="label">营业执照照片 *</text>
          <view class="upload-box" @click="chooseLicense">
            <image v-if="form.business_license_url" :src="form.business_license_url" mode="aspectFit" class="preview" />
            <text v-else class="upload-tip">+ 点击上传营业执照（支持 JPG/PNG）</text>
          </view>
        </view>

        <button class="b2b-btn-primary" :loading="submitting" @click="handleSubmit">
          提交总部审核
        </button>
      </view>
    </PageState>
  </view>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { storeApi } from '@/api/store'
import { uploadFile } from '@/utils/request'
import type { StoreProfile } from '@/types/models'
import PageState from '@/components/PageState.vue'

const loading = ref(false)
const submitting = ref(false)
const errorMsg = ref('')
const existing = ref<StoreProfile | null>(null)

const form = reactive({
  store_name: '',
  contact_name: '',
  contact_mobile: '',
  province: '',
  city: '',
  district: '',
  address: '',
  business_license_url: ''
})

const statusText = computed(() => {
  const map: Record<string, string> = { PENDING: '总部审核中', APPROVED: '已通过认证', REJECTED: '已驳回，请修改后重提' }
  return map[existing.value?.audit_status || ''] || ''
})

async function loadProfile() {
  loading.value = true
  errorMsg.value = ''
  try {
    const p = await storeApi.getProfile()
    existing.value = p
    if (p) {
      Object.assign(form, {
        store_name: p.store_name || '',
        contact_name: p.contact_name || '',
        contact_mobile: p.contact_mobile || '',
        province: p.province || '',
        city: p.city || '',
        district: p.district || '',
        address: p.address || '',
        business_license_url: p.business_license_url || ''
      })
    }
  } catch (e: unknown) {
    errorMsg.value = (e as Error).message
  } finally {
    loading.value = false
  }
}

function chooseLicense() {
  uni.chooseImage({
    count: 1,
    sizeType: ['compressed'],
    success: async (res) => {
      try {
        uni.showLoading({ title: '上传中...' })
        const up = await uploadFile(res.tempFilePaths[0], 'license', 'IMAGE')
        form.business_license_url = up.url
      } finally {
        uni.hideLoading()
      }
    }
  })
}

async function handleSubmit() {
  if (!form.store_name || !form.contact_name || !form.contact_mobile || !form.address || !form.business_license_url) {
    uni.showToast({ title: '请完整填写必填项并上传营业执照', icon: 'none' })
    return
  }
  submitting.value = true
  try {
    await storeApi.applyStore({ ...form })
    uni.showToast({ title: '已提交总部审核', icon: 'success' })
    await loadProfile()
  } finally {
    submitting.value = false
  }
}

onMounted(loadProfile)
</script>

<style scoped lang="scss">
.page-wrap { padding: 24rpx; }
.status-banner { border-left: 8rpx solid var(--ds-primary); }
.banner-title { display: block; font-size: 30rpx; font-weight: 700; color: var(--ds-primary); }
.banner-sub { display: block; font-size: 24rpx; color: var(--ds-text-secondary); margin-top: 8rpx; }
.field { margin-bottom: 22rpx; }
.field-row { display: flex; gap: 12rpx; margin-bottom: 22rpx; }
.label { display: block; font-size: 26rpx; font-weight: 600; margin-bottom: 8rpx; }
.input { flex: 1; background: var(--ds-bg-subtle); border: 2rpx solid var(--ds-border); border-radius: 10rpx; height: 78rpx; padding: 0 18rpx; font-size: 27rpx; }
.upload-box { height: 260rpx; border: 2rpx dashed var(--ds-text-muted); border-radius: 12rpx; display: flex; align-items: center; justify-content: center; background: var(--ds-bg-subtle); }
.preview { width: 100%; height: 100%; }
.upload-tip { font-size: 26rpx; color: var(--ds-text-secondary); }
</style>
