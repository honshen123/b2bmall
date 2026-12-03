<template>
  <div>
    <DsPageHeader title="系统动态配置中心" subtitle="统一管理小程序、短信、订单截单规则、库存预占与存储配置并支持 Redis 热刷新" />
    <div class="page-card">
    <DsFilterBar @search="loadConfigs" @reset="loadConfigs">
        <el-select v-model="activeGroup" style="width: 240px" @change="loadConfigs">
        <el-option v-for="g in groups" :key="g.group" :label="`${g.label} (${g.group})`" :value="g.group" />
      </el-select>
        <template #extra>
          <el-button type="primary" :loading="saving" @click="saveBatch">保存当前分组配置</el-button>
          <el-button type="warning" plain @click="clearCache">强制刷新 Redis 缓存</el-button>
        </template>
      </DsFilterBar>

    <DsDataTable
        :data="rows"
        :loading="loading"
        :show-pagination="false"
      >
        <el-table-column prop="config_key" label="配置键" width="240" />
      <el-table-column prop="description" label="说明" min-width="240" />
      <el-table-column label="配置值（敏感项自动加密）" min-width="260">
        <template #default="{ row }">
          <el-input v-model="row.config_value" :show-password="row.is_encrypted === 1" />
        </template>
      </el-table-column>
      <el-table-column prop="updated_at" label="更新时间" width="170" />
      </DsDataTable>
  </div>
  </div>
</template>

<script setup lang="ts">
import DsPageHeader from '@/components/DsPageHeader.vue'
import DsFilterBar from '@/components/DsFilterBar.vue'
import DsDataTable from '@/components/DsDataTable.vue'
import { onMounted, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { adminApi } from '@/api/admin'

const groups = ref<Array<{ group: string; label: string; menu: string }>>([])
const activeGroup = ref('WECHAT_MINIAPP')
const rows = ref<Array<Record<string, unknown>>>([])
const loading = ref(false)
const saving = ref(false)

async function loadConfigs() {
  loading.value = true
  try {
    rows.value = await adminApi.listConfigs(activeGroup.value)
  } finally {
    loading.value = false
  }
}

async function saveBatch() {
  saving.value = true
  try {
    const items: Record<string, unknown> = {}
    for (const r of rows.value) items[String(r.config_key)] = r.config_value
    await adminApi.batchSaveConfigs(activeGroup.value, items)
    ElMessage.success('配置已保存并热更新生效')
    await loadConfigs()
  } finally {
    saving.value = false
  }
}

async function clearCache() {
  await adminApi.clearConfigCache()
  ElMessage.success('全量配置 Redis 缓存已刷新')
}

onMounted(async () => {
  groups.value = (await adminApi.listConfigGroups()).filter((g) => g.group !== 'JUSHUITAN_QIMEN')
  if (groups.value.length) activeGroup.value = groups.value[0].group
  await loadConfigs()
})
</script>
