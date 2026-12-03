<template>
  <div class="ds-filter-bar">
    <div class="filter-main">
      <div class="filter-fields"><slot /></div>
      <div class="filter-actions">
        <el-button type="primary" @click="$emit('search')">查询</el-button>
        <el-button @click="$emit('reset')">重置</el-button>
        <el-button v-if="$slots.more" link type="primary" @click="expanded = !expanded">
          {{ expanded ? '收起筛选' : '更多筛选' }}
        </el-button>
        <slot name="extra" />
      </div>
    </div>
    <div v-if="$slots.more && expanded" class="filter-more">
      <slot name="more" />
    </div>
  </div>
</template>

<script setup lang="ts">
import { ref } from 'vue'

const expanded = ref(false)
defineEmits<{ (e: 'search'): void; (e: 'reset'): void }>()
</script>

<style scoped lang="scss">
.ds-filter-bar {
  padding: 14px 16px;
  margin-bottom: 16px;
  background: var(--ds-bg-subtle);
  border: 1px solid var(--ds-border);
  border-radius: var(--ds-radius-lg);
}
.filter-main {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
}
.filter-fields { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
.filter-actions { display: flex; gap: 8px; align-items: center; flex-shrink: 0; }
.filter-more {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  align-items: center;
  margin-top: 12px;
  padding-top: 12px;
  border-top: 1px dashed var(--ds-border);
}
</style>
