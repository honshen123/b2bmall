<template>
  <el-drawer
    :model-value="modelValue"
    :title="title"
    :size="size"
    destroy-on-close
    class="ds-detail-drawer"
    @update:model-value="(v: boolean) => $emit('update:modelValue', v)"
  >
    <div class="drawer-body"><slot /></div>
    <template v-if="$slots.footer" #footer>
      <div class="drawer-footer"><slot name="footer" /></div>
    </template>
  </el-drawer>
</template>

<script setup lang="ts">
withDefaults(
  defineProps<{ modelValue: boolean; title: string; size?: string }>(),
  { size: '780px' }
)
defineEmits<{ (e: 'update:modelValue', v: boolean): void }>()
</script>

<style scoped lang="scss">
.drawer-body { padding: 4px 2px 20px; }
.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  padding-top: 12px;
  border-top: 1px solid var(--ds-border);
}
</style>
