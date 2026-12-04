<template>
  <div>
    <DsPageHeader
      title="ERP 同步中心（聚水潭新版 OpenAPI）"
      subtitle="一期主通道固定为 jst_driver=openapi（商家自有商城模式），所有 Secret / Token 均采用 AES-256-GCM 加密存储并全量审计"
    >
      <template #actions>
        <el-radio-group v-model="env" @change="loadOverview">
          <el-radio-button value="sandbox">测试环境 (sandbox)</el-radio-button>
          <el-radio-button value="prod">正式环境 (prod)</el-radio-button>
        </el-radio-group>
        <el-button v-perm="'erp:config'" type="success" @click="testConn">连通性测试</el-button>
        <el-button v-perm="'inventory:sync'" type="warning" plain @click="triggerInvSync">分仓全量库存对账</el-button>
        <el-button v-perm="'erp:orders'" type="primary" plain @click="triggerOutbound">出库拉单补偿</el-button>
      </template>
    </DsPageHeader>

    <div class="kpi-grid-3">
      <DsKpiCard
        icon="check"
        label="授权与 Token 状态"
        :value="tokenStatus.reauth_required ? '需重新授权' : '授权正常'"
        :sub="`动态 TTL: ${tokenStatus.token_ttl_seconds || 0} 秒`"
        :tone="tokenStatus.reauth_required ? 'error' : 'success'"
        :soft-bg="Boolean(tokenStatus.reauth_required)"
        :status-text="tokenStatus.reauth_required ? '需重授权' : '正常'"
      />
      <DsKpiCard
        icon="truck"
        label="近 24 小时调用 / 失败"
        :value="`${overview.last_24h_calls || 0} / ${overview.last_24h_failures || 0}`"
        :sub="`连续刷新失败: ${tokenStatus.refresh_fail_count || 0} 次`"
        :tone="Number(overview.last_24h_failures || 0) > 0 ? 'warning' : 'primary'"
      />
      <DsKpiCard
        icon="alert"
        label="待人工核实 / 待重试 / 未闭环告警"
        :value="`${overview.manual_verify_tasks || 0} / ${overview.retry_wait_tasks || 0} / ${overview.open_alerts ?? openAlertCount}`"
        :sub="`超时待查单: ${overview.timeout_verify_tasks || 0} · 运行中: ${overview.running_tasks || 0}`"
        :tone="Number(overview.manual_verify_tasks || 0) > 0 || openAlertCount > 0 ? 'error' : 'success'"
        :soft-bg="Number(overview.manual_verify_tasks || 0) > 0 || openAlertCount > 0"
        :status-text="Number(overview.manual_verify_tasks || 0) > 0 ? '需核实' : (openAlertCount > 0 ? '待处理' : '正常')"
      />
    </div>

    <div class="page-card">
      <el-tabs v-model="tab">
        <el-tab-pane label="环境授权与加密凭据" name="auth">
          <el-descriptions :column="3" border size="small" style="margin-bottom: 20px">
            <el-descriptions-item label="授权模式">{{ tokenStatus.auth_mode || '商家自有商城模式' }}</el-descriptions-item>
            <el-descriptions-item label="Token 到期时间">{{ tokenStatus.token_expires_at || '未获取' }}</el-descriptions-item>
            <el-descriptions-item label="当前环境">{{ env }}</el-descriptions-item>
          </el-descriptions>

          <el-form :model="credForm" label-width="150px" style="max-width: 680px">
            <el-form-item label="店铺编号 shop_id"><el-input v-model="credForm.shop_id" placeholder="聚水潭后台店铺编号" /></el-form-item>
            <el-form-item label="AppKey"><el-input v-model="credForm.app_key" placeholder="聚水潭开放平台 AppKey" /></el-form-item>
            <el-form-item label="AppSecret"><el-input v-model="credForm.app_secret" show-password placeholder="留空不覆盖原密文" /></el-form-item>
            <el-form-item label="独立消息验签密钥">
              <el-input v-model="credForm.webhook_secret" show-password placeholder="严格独立配置，禁止复用 AppSecret" />
            </el-form-item>
            <el-form-item>
              <el-button v-perm="'erp:config'" type="primary" @click="saveAuth">保存环境与加密凭据</el-button>
              <el-button v-perm="'erp:config'" type="success" plain @click="initToken">初始化获取 Token</el-button>
            </el-form-item>
          </el-form>
        </el-tab-pane>

        <el-tab-pane label="同步任务中心" name="tasks">
          <DsFilterBar @search="loadTasks" @reset="() => { taskStatusFilter = ''; loadTasks() }">
            <el-select v-model="taskStatusFilter" placeholder="全部任务状态" clearable style="width: 190px">
              <el-option label="待执行 (PENDING)" value="PENDING" />
              <el-option label="执行中 (RUNNING)" value="RUNNING" />
              <el-option label="待重试 (RETRY_WAIT)" value="RETRY_WAIT" />
              <el-option label="超时待查单 (TIMEOUT_VERIFY)" value="TIMEOUT_VERIFY" />
              <el-option label="待人工核实 (MANUAL_VERIFY)" value="MANUAL_VERIFY" />
              <el-option label="失败 (FAILED)" value="FAILED" />
              <el-option label="成功 (SUCCESS)" value="SUCCESS" />
            </el-select>
          </DsFilterBar>
          <DsDataTable :data="tasks" :loading="tasksLoading" :show-pagination="false" empty-text="暂无 ERP 同步任务">
            <el-table-column prop="id" label="任务ID" width="85" />
            <el-table-column prop="task_type" label="任务类型" width="135" />
            <el-table-column prop="biz_no" label="业务单号" width="175" />
            <el-table-column prop="task_status" label="任务状态" width="150">
              <template #default="{ row }">
                <DsStatusTag :status="String(row.task_status || 'PENDING')" group="erp" />
              </template>
            </el-table-column>
            <el-table-column prop="external_id" label="ERP 单号" width="140" />
            <el-table-column prop="retry_count" label="重试次数" width="90" align="right" />
            <el-table-column prop="last_error_msg" label="最近异常摘要" min-width="200" />
            <el-table-column prop="updated_at" label="更新时间" width="165" />
            <el-table-column label="操作" width="140" fixed="right">
              <template #default="{ row }">
                <el-button link type="primary" @click="openTaskDetail(Number(row.id))">详情</el-button>
                <el-button
                  v-if="row.task_status !== 'SUCCESS'"
                  v-perm="'erp:orders'"
                  link
                  type="warning"
                  @click="retryTask(Number(row.id))"
                >
                  重试
                </el-button>
              </template>
            </el-table-column>
          </DsDataTable>
        </el-tab-pane>

        <el-tab-pane label="四类同步日志" name="logs">
          <DsFilterBar @search="loadLogs" @reset="() => { logBizType = ''; loadTasks(); loadLogs() }">
            <el-select v-model="logBizType" placeholder="全部业务类型" clearable style="width: 180px">
              <el-option label="订单推送 (ORDER)" value="ORDER" />
              <el-option label="库存同步 (INVENTORY)" value="INVENTORY" />
              <el-option label="出库补偿 (OUTBOUND)" value="OUTBOUND" />
              <el-option label="售后同步 (AFTERSALE)" value="AFTERSALE" />
            </el-select>
            <template #actions>
              <el-button v-perm="'erp:logs'" type="success" plain size="small" @click="exportLogs">导出同步日志</el-button>
            </template>
          </DsFilterBar>

          <div v-if="selectedLogs.length > 0" class="batch-bar">
            <span class="batch-count">已勾选 <strong>{{ selectedLogs.length }}</strong> 条日志</span>
            <div class="batch-actions">
              <el-button v-perm="'erp:orders'" size="small" type="warning" plain @click="batchRetryTasks">批量重试失败任务</el-button>
              <el-button v-perm="'erp:logs'" size="small" plain @click="exportLogs">导出所选</el-button>
            </div>
          </div>

          <DsDataTable
            :data="logs"
            :loading="logsLoading"
            :show-pagination="false"
            empty-text="暂无 ERP 同步日志"
            @selection-change="(s) => (selectedLogs = s as Array<Record<string, unknown>>)"
          >
            <el-table-column type="selection" width="46" />
            <el-table-column prop="biz_type" label="类型" width="110" />
            <el-table-column prop="api_path" label="接口路径" min-width="200" />
            <el-table-column prop="biz_no" label="业务单号" width="165" />
            <el-table-column label="同步状态" width="110">
              <template #default="{ row }">
                <DsStatusTag
                  :status="Number(row.biz_code) === 0 && Number(row.http_status) === 200 ? 'SUCCESS' : 'FAILED'"
                  group="erp"
                />
              </template>
            </el-table-column>
            <el-table-column prop="cost_ms" label="耗时(ms)" width="90" align="right" />
            <el-table-column prop="error_msg" label="错误摘要" min-width="190" />
            <el-table-column prop="created_at" label="时间" width="165" />
            <el-table-column label="操作" width="145" fixed="right">
              <template #default="{ row }">
                <el-button link type="primary" @click="openPayloadDetail('同步日志报文详情', row)">详情</el-button>
                <el-button
                  v-if="row.task_id && Number(row.biz_code) !== 0"
                  v-perm="'erp:orders'"
                  link
                  type="warning"
                  @click="retryTask(Number(row.task_id))"
                >
                  重试
                </el-button>
              </template>
            </el-table-column>
          </DsDataTable>
        </el-tab-pane>

        <el-tab-pane label="物流回调收件箱" name="inbox">
          <DsDataTable :data="inbox" :show-pagination="false">
            <el-table-column prop="method" label="事件 method" width="160" />
            <el-table-column prop="biz_no" label="订单号" width="170" />
            <el-table-column label="验签状态" width="115">
              <template #default="{ row }">
                <DsStatusTag :status="row.verify_status === 'PASSED' ? 'SUCCESS' : 'FAILED'" group="erp" :label="String(row.verify_status || '-')" />
              </template>
            </el-table-column>
            <el-table-column label="消费状态" width="120">
              <template #default="{ row }">
                <DsStatusTag :status="String(row.process_status || 'PENDING')" group="erp" />
              </template>
            </el-table-column>
            <el-table-column prop="received_at" label="接收时间" width="170" />
            <el-table-column label="操作" width="160" fixed="right">
              <template #default="{ row }">
                <el-button link type="primary" @click="openPayloadDetail('物流回调报文详情', row)">报文</el-button>
                <el-button v-perm="'erp:orders'" size="small" type="warning" link @click="replayInbox(Number(row.id))">重放消费</el-button>
              </template>
            </el-table-column>
          </DsDataTable>
        </el-tab-pane>

        <el-tab-pane label="异常告警工单" name="alerts">
          <div v-if="selectedAlerts.length > 0" class="batch-bar">
            <span class="batch-count">已勾选 <strong>{{ selectedAlerts.length }}</strong> 条告警</span>
            <div class="batch-actions">
              <el-button v-perm="'erp:orders'" size="small" type="success" plain @click="batchResolveAlerts">批量标记已解决</el-button>
            </div>
          </div>
          <DsDataTable
            :data="alerts"
            :show-pagination="false"
            @selection-change="(s) => (selectedAlerts = s as Array<Record<string, unknown>>)"
          >
            <el-table-column type="selection" width="46" />
            <el-table-column label="级别" width="100">
              <template #default="{ row }">
                <DsStatusTag
                  :label="String(row.alert_level || 'WARN')"
                  :tone="row.alert_level === 'CRITICAL' ? 'error' : 'warning'"
                />
              </template>
            </el-table-column>
            <el-table-column prop="alert_type" label="告警类型" width="170" />
            <el-table-column prop="biz_no" label="关联单号" width="160" />
            <el-table-column prop="title" label="标题" min-width="220" />
            <el-table-column label="处理状态" width="110">
              <template #default="{ row }">
                <DsStatusTag
                  :label="row.status === 'OPEN' ? '待处理' : '已解决'"
                  :tone="row.status === 'OPEN' ? 'error' : 'success'"
                />
              </template>
            </el-table-column>
            <el-table-column label="操作" width="130" fixed="right">
              <template #default="{ row }">
                <el-button
                  v-if="row.status === 'OPEN'"
                  v-perm="'erp:orders'"
                  size="small"
                  type="success"
                  link
                  @click="resolveAlert(Number(row.id))"
                >
                  标记已解决
                </el-button>
              </template>
            </el-table-column>
          </DsDataTable>
        </el-tab-pane>
      </el-tabs>
    </div>

    <!-- 同步报文/回调详情抽屉 -->
    <DsDetailDrawer v-model="payloadDrawer.visible" :title="payloadDrawer.title" size="680px">
      <pre class="payload-pre">{{ JSON.stringify(payloadDrawer.data, null, 2) }}</pre>
    </DsDetailDrawer>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { adminApi } from '@/api/admin'
import { exportRowsToExcel } from '@/utils/exportExcel'
import DsPageHeader from '@/components/DsPageHeader.vue'
import DsKpiCard from '@/components/DsKpiCard.vue'
import DsFilterBar from '@/components/DsFilterBar.vue'
import DsDataTable from '@/components/DsDataTable.vue'
import DsStatusTag from '@/components/DsStatusTag.vue'
import DsDetailDrawer from '@/components/DsDetailDrawer.vue'

const tab = ref('auth')
const env = ref('sandbox')
const overview = ref<Record<string, unknown>>({})
const tokenStatus = ref<Record<string, unknown>>({})
const logBizType = ref('')
const taskStatusFilter = ref('')
const tasksLoading = ref(false)
const tasks = ref<Array<Record<string, unknown>>>([])
const logsLoading = ref(false)
const logs = ref<Array<Record<string, unknown>>>([])
const inbox = ref<Array<Record<string, unknown>>>([])
const alerts = ref<Array<Record<string, unknown>>>([])
const selectedLogs = ref<Array<Record<string, unknown>>>([])
const selectedAlerts = ref<Array<Record<string, unknown>>>([])

const credForm = reactive({ shop_id: '', app_key: '', app_secret: '', webhook_secret: '' })
const payloadDrawer = reactive({ visible: false, title: '', data: {} as Record<string, unknown> })

const openAlertCount = computed(() => alerts.value.filter((a) => a.status === 'OPEN').length)

function openPayloadDetail(title: string, row: Record<string, unknown>) {
  payloadDrawer.title = title
  payloadDrawer.data = row
  payloadDrawer.visible = true
}

async function loadOverview() {
  overview.value = await adminApi.erpOverview(env.value)
  tokenStatus.value = (overview.value.token_status as Record<string, unknown>) || {}
  const active = (overview.value.active_integration as Record<string, unknown>) || {}
  credForm.shop_id = String(active.shop_id || '')
}

async function saveAuth() {
  await ElMessageBox.confirm(`确认更新「${env.value}」环境的聚水潭 OpenAPI 凭据？密钥将以 AES-256-GCM 密文存储。`, '保存凭据确认', { type: 'warning' })
  await adminApi.erpSaveIntegration({ env: env.value, shop_id: credForm.shop_id, is_active: true })
  await adminApi.erpSaveCredentials({
    env: env.value,
    app_key: credForm.app_key,
    app_secret: credForm.app_secret,
    webhook_secret: credForm.webhook_secret
  })
  ElMessage.success('聚水潭 OpenAPI 环境与加密凭据已保存')
  loadOverview()
}

async function initToken() {
  await ElMessageBox.confirm(`确认重新初始化「${env.value}」环境的访问 Token？`, '初始化 Token 确认', { type: 'warning' })
  await adminApi.erpInitToken(env.value, '')
  ElMessage.success('Token 初始化获取成功')
  loadOverview()
}

async function testConn() {
  const res = await adminApi.erpTestConnection(env.value)
  if (res.connected) ElMessage.success(`连通性测试通过，耗时 ${res.cost_ms}ms`)
  else ElMessage.error(`连通失败：${res.error || res.biz_message}`)
}

async function triggerInvSync() {
  await ElMessageBox.confirm('确认触发分仓全量库存对账？', '全量库存对账确认', { type: 'warning' })
  await adminApi.erpTriggerInvSync(1)
  ElMessage.success('已触发分仓全量库存对账')
}

async function triggerOutbound() {
  await ElMessageBox.confirm('确认触发销售出库单拉单补偿？', '出库补偿确认', { type: 'warning' })
  await adminApi.erpTriggerOutboundReconcile()
  ElMessage.success('已触发销售出库单拉单补偿')
}

async function openTaskDetail(taskId: number) {
  const detail = await adminApi.erpTaskDetail(taskId)
  openPayloadDetail(`同步任务追溯 #${taskId}`, detail)
}

async function loadTasks() {
  tasksLoading.value = true
  try {
    const res = await adminApi.erpTasks({ env: env.value, task_status: taskStatusFilter.value || undefined, page: 1, page_size: 50 })
    tasks.value = res.list || []
  } finally {
    tasksLoading.value = false
  }
}

async function loadLogs() {
  logsLoading.value = true
  try { logs.value = (await adminApi.erpLogs({ env: env.value, biz_type: logBizType.value || undefined, page: 1, page_size: 30 })).list } finally { logsLoading.value = false }
}

async function retryTask(id: number) {
  await ElMessageBox.confirm(`确认重新入队重试任务 #${id}？`, '任务重试确认', { type: 'warning' })
  await adminApi.erpRetryTask(id)
  ElMessage.success('已重新入队重试')
  loadLogs()
}

async function batchRetryTasks() {
  const failed = selectedLogs.value.filter((r) => r.task_id && Number(r.biz_code) !== 0)
  if (!failed.length) return ElMessage.warning('所选日志中没有可重试的失败任务')
  await ElMessageBox.confirm(`确认批量重试 ${failed.length} 条失败任务？`, '批量重试确认', { type: 'warning' })
  for (const r of failed) {
    await adminApi.erpRetryTask(Number(r.task_id))
  }
  ElMessage.success(`已批量提交 ${failed.length} 条重试任务`)
  selectedLogs.value = []
  loadLogs()
}

function exportLogs() {
  const target = selectedLogs.value.length ? selectedLogs.value : logs.value
  exportRowsToExcel(
    'erp_sync_logs',
    [
      { key: 'biz_type', label: '业务类型' },
      { key: 'api_path', label: '接口路径' },
      { key: 'biz_no', label: '业务单号' },
      { key: 'http_status', label: 'HTTP状态' },
      { key: 'cost_ms', label: '耗时(ms)' },
      { key: 'error_msg', label: '错误摘要' },
      { key: 'created_at', label: '时间' }
    ],
    target
  )
}

async function loadInbox() {
  inbox.value = (await adminApi.erpWebhookInbox({ page: 1, page_size: 30 })).list
}
async function loadAlerts() {
  alerts.value = (await adminApi.erpAlerts({ env: env.value, page: 1, page_size: 30 })).list
}
async function replayInbox(id: number) {
  await ElMessageBox.confirm(`确认重放消费物流回调消息 #${id}？`, '重放消息确认', { type: 'warning' })
  await adminApi.erpReplayWebhook(id)
  ElMessage.success('消息重放成功')
  loadInbox()
}
async function resolveAlert(id: number) {
  await ElMessageBox.confirm(`确认将告警工单 #${id} 标记为已解决？`, '关闭告警确认', { type: 'warning' })
  await adminApi.erpResolveAlert(id)
  ElMessage.success('告警已关闭')
  loadAlerts()
}
async function batchResolveAlerts() {
  const openList = selectedAlerts.value.filter((a) => a.status === 'OPEN')
  if (!openList.length) return ElMessage.warning('所选告警均已关闭')
  await ElMessageBox.confirm(`确认批量关闭 ${openList.length} 条待处理告警？`, '批量关闭告警', { type: 'warning' })
  for (const a of openList) {
    await adminApi.erpResolveAlert(Number(a.id))
  }
  ElMessage.success(`已批量关闭 ${openList.length} 条告警`)
  selectedAlerts.value = []
  loadAlerts()
}

onMounted(() => {
  loadOverview()
  loadLogs()
  loadInbox()
  loadAlerts()
})
</script>

<style scoped lang="scss">
.batch-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 10px 14px;
  margin-bottom: 12px;
  border-radius: 8px;
  background: var(--ds-primary-soft, #eef4fc);
  border: 1px solid rgba(36, 87, 167, 0.2);
}
.batch-count { font-size: 13px; color: var(--ds-text-primary); }
.batch-actions { display: flex; gap: 8px; }
.payload-pre {
  background: #0f172a;
  color: #e2e8f0;
  padding: 14px;
  border-radius: 8px;
  font-size: 12px;
  line-height: 1.55;
  overflow-x: auto;
  white-space: pre-wrap;
  word-break: break-all;
}
</style>
