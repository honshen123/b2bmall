<template>
  <view class="ds-stepper" :class="{ disabled }">
    <button
      class="step-btn minus"
      :disabled="disabled || modelValue <= 0"
      aria-label="减少数量"
      @click.stop="step(-1)"
    >−</button>
    <text class="step-val b2b-num" :class="{ bump }">{{ modelValue }}</text>
    <button
      class="step-btn plus"
      :disabled="disabled || max <= 0"
      aria-label="增加数量"
      @click.stop="step(1)"
    >+</button>
  </view>
</template>

<script setup lang="ts">
import { ref } from 'vue'

const props = withDefaults(
  defineProps<{
    modelValue: number
    minOrderQty?: number
    casePackQty?: number
    wholeCaseOnly?: boolean
    max?: number
    disabled?: boolean
  }>(),
  { minOrderQty: 1, casePackQty: 1, wholeCaseOnly: false, max: 999999, disabled: false }
)

const emit = defineEmits<{
  (e: 'update:modelValue', val: number): void
  (e: 'change', val: number): void
  (e: 'below-min'): void
}>()

const bump = ref(false)

function triggerBump() {
  bump.value = false
  setTimeout(() => {
    bump.value = true
    setTimeout(() => {
      bump.value = false
    }, 150)
  }, 0)
}

function step(dir: 1 | -1) {
  const unit = props.wholeCaseOnly ? Math.max(1, props.casePackQty) : 1
  const minVal = Math.max(unit, props.minOrderQty)
  let next = props.modelValue + dir * unit
  if (dir > 0 && props.modelValue === 0) next = minVal
  if (dir < 0 && next < minVal) {
    emit('below-min')
    return
  }
  if (next > props.max) {
    uni.showToast({ title: `超出当前可用库存(${props.max})`, icon: 'none' })
    return
  }
  triggerBump()
  emit('update:modelValue', next)
  emit('change', next)
}
</script>

<style scoped lang="scss">
/* 触控热区对齐移动端规范，按压态保持边界稳定无抖动 */
.ds-stepper {
  display: inline-flex;
  align-items: center;
  height: var(--ds-ctrl-h-sm);
  border: 1.5rpx solid var(--ds-border-strong);
  border-radius: var(--ds-radius-md);
  overflow: hidden;
  background: var(--ds-bg-card);
}
.ds-stepper.disabled { opacity: 0.5; }
.step-btn {
  width: 68rpx;
  height: var(--ds-ctrl-h-sm);
  line-height: var(--ds-ctrl-h-sm);
  padding: 0;
  margin: 0;
  background: var(--ds-bg-subtle);
  color: var(--ds-text-primary);
  font-size: 32rpx;
  font-weight: 600;
  border-radius: 0;
  border: none;
  transition: background-color 0.12s ease, opacity 0.12s ease;
}
.step-btn:active { opacity: 0.72; }
.step-btn.minus { border-right: 1rpx solid var(--ds-border); }
.step-btn.plus { border-left: 1rpx solid var(--ds-border); color: var(--ds-primary); background: var(--ds-primary-soft); }
.step-btn[disabled] { color: var(--ds-text-muted); background: var(--ds-bg-subtle); opacity: 0.55; }
.step-val {
  min-width: 72rpx;
  text-align: center;
  font-size: 28rpx;
  font-weight: 700;
  color: var(--ds-text-primary);
  padding: 0 8rpx;
  transition: color 0.14s ease;
}
.step-val.bump {
  color: var(--ds-primary);
}
</style>
