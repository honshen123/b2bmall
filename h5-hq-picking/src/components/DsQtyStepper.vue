<template>
  <view class="ds-stepper" :class="{ disabled }">
    <button
      class="step-btn minus"
      :disabled="disabled || modelValue <= 0"
      aria-label="减少配货数量"
      @click.stop="step(-1)"
    >−</button>
    <input
      v-if="allowInput && !disabled"
      class="step-input b2b-num"
      type="number"
      :value="String(modelValue)"
      @click.stop
      @blur="onManualInput"
      @confirm="onManualInput"
    />
    <text v-else class="step-val b2b-num">{{ modelValue }}</text>
    <button
      class="step-btn plus"
      :disabled="disabled || max <= 0"
      aria-label="增加配货数量"
      @click.stop="step(1)"
    >+</button>
  </view>
</template>

<script setup lang="ts">
const props = withDefaults(
  defineProps<{
    modelValue: number
    minOrderQty?: number
    casePackQty?: number
    wholeCaseOnly?: boolean
    max?: number
    disabled?: boolean
    allowInput?: boolean
  }>(),
  { minOrderQty: 1, casePackQty: 1, wholeCaseOnly: false, max: 999999, disabled: false, allowInput: true }
)

const emit = defineEmits<{
  (e: 'update:modelValue', val: number): void
  (e: 'change', val: number): void
  (e: 'below-min'): void
}>()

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
  emit('update:modelValue', next)
  emit('change', next)
}

function onManualInput(e: any) {
  const raw = Number(e?.detail?.value ?? e?.target?.value ?? props.modelValue)
  if (!Number.isFinite(raw) || raw < 0) return
  if (raw === 0) {
    emit('below-min')
    return
  }
  const unit = props.wholeCaseOnly ? Math.max(1, props.casePackQty) : 1
  const minVal = Math.max(unit, props.minOrderQty)
  let next = Math.max(minVal, Math.round(raw))
  if (props.wholeCaseOnly && next % unit !== 0) {
    next = Math.ceil(next / unit) * unit
    uni.showToast({ title: `整箱商品已自动对齐至 ${next}`, icon: 'none' })
  }
  if (next > props.max) {
    next = props.wholeCaseOnly ? Math.floor(props.max / unit) * unit : props.max
    uni.showToast({ title: `已限制为最大可配库存(${next})`, icon: 'none' })
  }
  if (next !== props.modelValue && next > 0) {
    emit('update:modelValue', next)
    emit('change', next)
  }
}
</script>

<style scoped lang="scss">
.ds-stepper {
  display: inline-flex;
  align-items: center;
  height: var(--ds-ctrl-h-sm);
  border: 1.5rpx solid var(--ds-border-strong);
  border-radius: var(--ds-radius-md);
  overflow: hidden;
  background: var(--ds-bg-card);
}
.ds-stepper.disabled {
  opacity: 0.5;
}
.step-btn {
  width: 66rpx;
  height: var(--ds-ctrl-h-sm);
  line-height: var(--ds-ctrl-h-sm);
  padding: 0;
  margin: 0;
  background: var(--ds-bg-subtle);
  color: var(--ds-text-primary);
  font-size: 30rpx;
  font-weight: 600;
  border-radius: 0;
  border: none;
  transition: opacity 0.12s ease, background-color 0.12s ease;
}
.step-btn:active {
  opacity: 0.72;
}
.step-btn.minus {
  border-right: 1rpx solid var(--ds-border);
}
.step-btn.plus {
  border-left: 1rpx solid var(--ds-border);
  color: var(--ds-primary);
  background: var(--ds-primary-soft);
}
.step-btn[disabled] {
  color: var(--ds-text-muted);
  background: var(--ds-bg-subtle);
}
.step-val,
.step-input {
  width: 76rpx;
  height: var(--ds-ctrl-h-sm);
  line-height: var(--ds-ctrl-h-sm);
  text-align: center;
  font-size: 27rpx;
  font-weight: 700;
  color: var(--ds-text-primary);
  padding: 0 6rpx;
  background: #FFFFFF;
}
</style>
