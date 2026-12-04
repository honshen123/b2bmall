<template>
  <div class="ds-page-header">
    <div>
      <div class="title-row">
        <h1 class="ds-title">{{ title }}</h1>
        <slot name="badge" />
      </div>
      <p v-if="subtitle" class="ds-subtitle">{{ subtitle }}</p>
    </div>
    <div class="header-actions">
      <slot name="actions" />
    </div>
  </div>
</template>

<script setup lang="ts">
defineProps<{ title: string; subtitle?: string }>()
</script>

<style scoped lang="scss">
.ds-page-header { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; margin-bottom: 18px; }
.title-row { display: flex; align-items: center; gap: 10px; }
.ds-title { margin: 0; font-size: 22px; font-weight: 600; color: var(--ds-text-primary); line-height: 1.3; }
.ds-subtitle { margin: 6px 0 0; font-size: 13px; color: var(--ds-text-secondary); }
.header-actions { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
</style>
