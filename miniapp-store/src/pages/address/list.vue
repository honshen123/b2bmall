<template>
  <view class="addr-page">
    <PageState
      :loading="loading && list.length === 0"
      :error="errorMsg"
      :empty="!loading && list.length === 0 && !showForm"
      empty-title="暂无门店收货地址"
      empty-desc="添加常用门店收货地址，结算时一键带入"
      @retry="loadAddresses"
    >
      <view v-for="a in list" :key="a.id" class="b2b-card addr-card" @click="onPick(a)">
        <view class="top">
          <view class="name-wrap">
            <text class="name">{{ a.receiver_name }}</text>
            <text class="mobile b2b-num">{{ a.receiver_mobile }}</text>
          </view>
          <text v-if="a.is_default === 1" class="def-tag">默认地址</text>
        </view>
        <text class="full">{{ a.province }}{{ a.city }}{{ a.district }}{{ a.address }}</text>
        <view class="ops" @click.stop>
          <text class="op-link" @click="openEdit(a)">编辑</text>
          <text class="op-link danger" @click="removeAddr(a.id)">删除</text>
        </view>
      </view>
    </PageState>

    <view v-if="showForm" class="b2b-card form-card">
      <text class="sec-title">{{ editingId ? '编辑收货地址' : '新增门店收货地址' }}</text>
      <input v-model="form.receiver_name" placeholder="收货人姓名 *" class="input" />
      <input v-model="form.receiver_mobile" type="number" maxlength="11" placeholder="联系电话 *" class="input" />
      <view class="row-3">
        <input v-model="form.province" placeholder="省" class="input" />
        <input v-model="form.city" placeholder="市" class="input" />
        <input v-model="form.district" placeholder="区" class="input" />
      </view>
      <input v-model="form.address" placeholder="详细街道门牌号 *" class="input" />
      <view class="form-btns">
        <button class="b2b-btn-outline btn" @click="showForm = false">取消</button>
        <button class="b2b-btn-primary btn" :loading="saving" @click="saveAddress">保存地址</button>
      </view>
    </view>

    <view v-if="!showForm" class="b2b-dock">
      <button class="b2b-btn-primary add-full" @click="openCreate">+ 新增门店收货地址</button>
    </view>
  </view>
</template>

<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import { storeApi } from '@/api/store'
import type { StoreAddress } from '@/types/models'
import PageState from '@/components/PageState.vue'

const selectMode = ref(false)
const list = ref<StoreAddress[]>([])
const loading = ref(false)
const saving = ref(false)
const errorMsg = ref('')
const showForm = ref(false)
const editingId = ref(0)

const form = reactive({
  receiver_name: '',
  receiver_mobile: '',
  province: '',
  city: '',
  district: '',
  address: '',
  is_default: 1
})

async function loadAddresses() {
  loading.value = true
  errorMsg.value = ''
  try {
    list.value = await storeApi.listAddresses()
  } catch (e: unknown) {
    errorMsg.value = (e as Error).message
  } finally {
    loading.value = false
  }
}

function onPick(a: StoreAddress) {
  if (!selectMode.value) return
  uni.setStorageSync('b2b_picked_address', a)
  uni.navigateBack()
}

function openCreate() {
  editingId.value = 0
  Object.assign(form, { receiver_name: '', receiver_mobile: '', province: '', city: '', district: '', address: '', is_default: 0 })
  showForm.value = true
}

function openEdit(a: StoreAddress) {
  editingId.value = a.id
  Object.assign(form, a)
  showForm.value = true
}

async function saveAddress() {
  if (!form.receiver_name || !form.receiver_mobile || !form.address) {
    return uni.showToast({ title: '请完整填写收货人、电话与详细地址', icon: 'none' })
  }
  saving.value = true
  try {
    if (editingId.value) await storeApi.updateAddress(editingId.value, { ...form })
    else await storeApi.createAddress({ ...form })
    showForm.value = false
    loadAddresses()
  } finally {
    saving.value = false
  }
}

function removeAddr(id: number) {
  uni.showModal({
    title: '删除地址',
    content: '确定删除该收货地址吗？',
    success: async (res) => {
      if (!res.confirm) return
      await storeApi.deleteAddress(id)
      loadAddresses()
    }
  })
}

onLoad((opts) => { selectMode.value = opts?.select === '1' })
onMounted(loadAddresses)
</script>

<style scoped lang="scss">
.addr-page { padding: 20rpx 20rpx 164rpx; }
.top { display: flex; justify-content: space-between; align-items: center; margin-bottom: 10rpx; }
.name-wrap { display: flex; align-items: baseline; gap: 12rpx; }
.name { font-size: 29rpx; font-weight: 700; color: var(--ds-text-primary); }
.mobile { font-size: 25rpx; color: var(--ds-text-secondary); }
.def-tag {
  background: var(--ds-primary-soft);
  color: var(--ds-primary);
  font-size: 20rpx;
  padding: 4rpx 14rpx;
  border-radius: 999rpx;
  font-weight: 600;
}
.full { display: block; font-size: 24rpx; color: var(--ds-text-secondary); line-height: 1.5; }
.ops {
  display: flex;
  justify-content: flex-end;
  gap: 28rpx;
  margin-top: 16rpx;
  padding-top: 14rpx;
  border-top: 1rpx solid var(--ds-border);
}
.op-link { font-size: 24rpx; font-weight: 600; color: var(--ds-primary); }
.op-link.danger { color: var(--ds-error); }
.sec-title { display: block; font-size: 28rpx; font-weight: 700; color: var(--ds-text-primary); margin-bottom: 16rpx; }
.input { flex: 1; background: var(--ds-surface-muted); border-radius: 12rpx; height: 76rpx; padding: 0 20rpx; margin-bottom: 14rpx; font-size: 26rpx; }
.row-3 { display: flex; gap: 10rpx; }
.form-btns { display: flex; gap: 16rpx; margin-top: 8rpx; }
.btn { flex: 1; margin: 0; }
.add-full { width: 100%; }
</style>
