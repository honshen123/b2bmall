<template>
  <div>
    <DsPageHeader
      title="微信支付配置与交易流水"
      subtitle="动态管理微信支付 API v3 商户证书、回调验签配置与实时交易对账流水"
    />
    <el-tabs v-model="activeTab" class="page-card">
      <el-tab-pane label="微信支付配置（动态加密入库）" name="config">
        <el-alert
          :title="readiness.ready ? '微信支付 API v3 配置完备，已可正常调起' : '当前配置未就绪：' + (readiness.issues || []).join('；')"
          :type="readiness.ready ? 'success' : 'warning'"
          show-icon
          style="margin-bottom: 16px"
        />

        <el-form ref="formRef" :model="form" :rules="rules" label-width="190px" style="max-width: 780px; width: 100%">
          <el-form-item label="启用微信支付总开关"><el-switch v-model="form.wxpay_enabled" /></el-form-item>
          <el-form-item label="微信支付商户号 (mchid)" prop="wxpay_mchid"><el-input v-model="form.wxpay_mchid" /></el-form-item>
          <el-form-item label="商户主体名称"><el-input v-model="form.wxpay_merchant_subject" placeholder="营业执照主体名称" /></el-form-item>
          <el-form-item label="商户API证书序列号" prop="wxpay_serial_no"><el-input v-model="form.wxpay_serial_no" /></el-form-item>
          <el-form-item label="APIv3 密钥 (32字节)">
            <el-input v-model="form.wxpay_api_v3_key" show-password placeholder="留空或保持 ***ENCRYPTED*** 不覆盖原密文" />
          </el-form-item>
          <el-form-item label="商户私钥 apiclient_key.pem">
            <el-upload :auto-upload="false" :show-file-list="false" accept=".pem,.key" :on-change="(f: any) => uploadPem('private_key', f.raw)">
              <el-button type="primary" plain>上传私钥 .pem 加密入库</el-button>
            </el-upload>
          </el-form-item>
          <el-form-item label="微信支付平台证书/公钥">
            <el-upload :auto-upload="false" :show-file-list="false" accept=".pem,.crt,.cer" :on-change="(f: any) => uploadPem('platform_cert', f.raw)">
              <el-button type="primary" plain>上传平台证书/公钥 .pem 加密入库</el-button>
            </el-upload>
          </el-form-item>
          <el-form-item label="微信支付公钥ID (可选)"><el-input v-model="form.wxpay_platform_pub_key_id" placeholder="PUB_KEY_ID_..." /></el-form-item>
          <el-form-item label="支付回调 HTTPS URL" prop="wxpay_pay_notify_url"><el-input v-model="form.wxpay_pay_notify_url" placeholder="https://.../api/v1/callbacks/wechat/pay-notify" /></el-form-item>
          <el-form-item label="退款回调 HTTPS URL"><el-input v-model="form.wxpay_refund_notify_url" placeholder="https://.../api/v1/callbacks/wechat/refund-notify" /></el-form-item>
          <el-form-item label="已确认商户JSAPI与AppID绑定"><el-switch v-model="form.wxpay_merchant_jsapi_verified" /></el-form-item>
          <el-form-item label="启用微信小程序找人代付"><el-switch v-model="form.proxy_pay_miniapp_enabled" /></el-form-item>
          <el-form-item label="代付链接有效分钟数"><el-input-number v-model="form.proxy_pay_expire_minutes" :min="5" :max="120" /></el-form-item>
          <el-form-item>
            <el-button type="primary" :loading="saving" @click="saveConfig">保存并即时生效</el-button>
            <el-button type="success" plain :loading="testing" @click="runSelfTest">一键签名与配置自检</el-button>
          </el-form-item>
        </el-form>
      </el-tab-pane>

      <el-tab-pane label="微信支付流水" name="ledger">
        <DsFilterBar @search="loadPayments" @reset="loadPayments">
        
        <template #extra>
          <el-button @click="loadPayments">刷新</el-button>
          <el-button type="success" plain @click="exportPayments">导出 Excel</el-button>
        </template>
      </DsFilterBar>
        <DsDataTable
        :data="payments"
        :loading="loadingPay"
        :show-pagination="false"
      >
        <el-table-column prop="out_trade_no" label="商户支付单号" min-width="190" />
          <el-table-column prop="wx_transaction_id" label="微信流水号" min-width="210" />
          <el-table-column prop="pay_mode" label="支付方式" width="130" />
          <el-table-column prop="amount" label="金额(元)" width="110" align="right" />
          <el-table-column prop="pay_status" label="状态" width="100" />
          <el-table-column prop="paid_at" label="支付时间" width="170" />
      </DsDataTable>
      </el-tab-pane>
    </el-tabs>
  </div>
</template>

<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { ElMessage, type FormInstance } from 'element-plus'
import { adminApi } from '@/api/admin'
import DsPageHeader from '@/components/DsPageHeader.vue'
import DsFilterBar from '@/components/DsFilterBar.vue'
import DsDataTable from '@/components/DsDataTable.vue'
import { exportRowsToExcel } from '@/utils/exportExcel'

const activeTab = ref('config')
const formRef = ref<FormInstance>()
const saving = ref(false)
const testing = ref(false)
const loadingPay = ref(false)
const readiness = ref<{ ready?: boolean; issues?: string[] }>({})
const payments = ref<Array<Record<string, unknown>>>([])

const form = reactive({
  wxpay_enabled: false,
  wxpay_mchid: '',
  wxpay_merchant_subject: '',
  wxpay_serial_no: '',
  wxpay_api_v3_key: '',
  wxpay_platform_pub_key_id: '',
  wxpay_pay_notify_url: '',
  wxpay_refund_notify_url: '',
  wxpay_merchant_jsapi_verified: false,
  proxy_pay_miniapp_enabled: false,
  proxy_pay_expire_minutes: 15
})

const rules = {
  wxpay_mchid: [{ required: true, message: '请输入商户号', trigger: 'blur' }],
  wxpay_serial_no: [{ required: true, message: '请输入证书序列号', trigger: 'blur' }],
  wxpay_pay_notify_url: [{ required: true, message: '请输入 HTTPS 回调地址', trigger: 'blur' }]
}

async function loadConfig() {
  const res = await adminApi.getWechatPayConfig()
  readiness.value = (res.readiness as { ready?: boolean; issues?: string[] }) || {}
  const cfg = (res.config as Record<string, { value: string }>) || {}
  form.wxpay_enabled = cfg.wxpay_enabled?.value === '1'
  form.wxpay_mchid = cfg.wxpay_mchid?.value || ''
  form.wxpay_merchant_subject = cfg.wxpay_merchant_subject?.value || ''
  form.wxpay_serial_no = cfg.wxpay_serial_no?.value || ''
  form.wxpay_api_v3_key = cfg.wxpay_api_v3_key?.value || ''
  form.wxpay_platform_pub_key_id = cfg.wxpay_platform_pub_key_id?.value || ''
  form.wxpay_pay_notify_url = cfg.wxpay_pay_notify_url?.value || ''
  form.wxpay_refund_notify_url = cfg.wxpay_refund_notify_url?.value || ''
  form.wxpay_merchant_jsapi_verified = cfg.wxpay_merchant_jsapi_verified?.value === '1'
  form.proxy_pay_miniapp_enabled = cfg.proxy_pay_miniapp_enabled?.value === '1'
  form.proxy_pay_expire_minutes = Number(cfg.proxy_pay_expire_minutes?.value || 15)
}

async function saveConfig() {
  await formRef.value?.validate()
  saving.value = true
  try {
    await adminApi.saveWechatPayConfig({ ...form })
    ElMessage.success('微信支付配置已保存并热生效')
    await loadConfig()
  } finally {
    saving.value = false
  }
}

async function uploadPem(type: 'private_key' | 'platform_cert', file: File) {
  await adminApi.uploadWechatPem(type, file)
  ElMessage.success('证书校验通过并已加密保存')
  await loadConfig()
}

async function runSelfTest() {
  testing.value = true
  try {
    const res = await adminApi.testWechatPayConfig()
    if (res.ready) ElMessage.success(String(res.summary || '自检通过'))
    else ElMessage.warning(String(res.summary || '自检未通过'))
    await loadConfig()
  } finally {
    testing.value = false
  }
}

async function loadPayments() {
  loadingPay.value = true
  try {
    const res = await adminApi.listPayments({ page: 1, page_size: 50 })
    payments.value = res.list
  } finally {
    loadingPay.value = false
  }
}

function exportPayments() {
  exportRowsToExcel('wechat_payments', [
    { key: 'out_trade_no', label: '商户支付单号' },
    { key: 'wx_transaction_id', label: '微信流水号' },
    { key: 'pay_mode', label: '支付方式' },
    { key: 'amount', label: '金额' },
    { key: 'pay_status', label: '状态' },
    { key: 'paid_at', label: '支付时间' }
  ], payments.value)
}

onMounted(() => { loadConfig(); loadPayments() })
</script>
