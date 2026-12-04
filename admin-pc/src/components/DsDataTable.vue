<template>
  <div class="ds-table-wrap">
    <el-alert v-if="error" :title="error" type="error" show-icon style="margin-bottom: 12px">
      <template #default>
        <el-button size="small" type="primary" link @click="$emit('retry')">点击重试</el-button>
      </template>
    </el-alert>
    <div class="table-frame">
      <el-table
        :data="data"
        v-loading="loading"
        style="width: 100%"
        @selection-change="(rows: unknown[]) => $emit('selection-change', rows)"
      >
        <slot />
        <template #empty>
          <el-empty :image-size="58" :description="emptyText" />
        </template>
      </el-table>
    </div>
    <div v-if="showPagination" class="ds-pagination">
      <el-pagination
        :current-page="page"
        :page-size="pageSize"
        :total="total"
        layout="total, sizes, prev, pager, next"
        :page-sizes="[10, 20, 50, 100]"
        @current-change="(p: number) => $emit('update:page', p)"
        @size-change="(s: number) => $emit('update:pageSize', s)"
      />
    </div>
  </div>
</template>

<script setup lang="ts">
withDefaults(
  defineProps<{
    data: Array<Record<string, unknown>>
    loading?: boolean
    error?: string
    emptyText?: string
    page?: number
    pageSize?: number
    total?: number
    showPagination?: boolean
  }>(),
  {
    loading: false,
    error: '',
    emptyText: '暂无符合条件的业务数据',
    page: 1,
    pageSize: 20,
    total: 0,
    showPagination: true
  }
)
defineEmits<{
  (e: 'update:page', p: number): void
  (e: 'update:pageSize', s: number): void
  (e: 'selection-change', rows: unknown[]): void
  (e: 'retry'): void
}>()
</script>

<style scoped lang="scss">
.table-frame {
  border: 1px solid var(--ds-border);
  border-radius: var(--ds-radius-lg);
  overflow-x: auto;
  background: var(--ds-bg-card);
}
.ds-pagination {
  display: flex;
  justify-content: flex-end;
  margin-top: 16px;
}
</style>
