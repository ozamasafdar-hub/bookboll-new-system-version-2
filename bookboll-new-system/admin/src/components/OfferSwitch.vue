<script setup>
defineProps({ modelValue: Boolean, disabled: Boolean, label: String })
const emit = defineEmits(['update:modelValue'])
</script>
<template>
  <button type="button" role="switch" class="offer-switch" :class="{on:modelValue}" :aria-label="label" :aria-checked="modelValue" :disabled="disabled" @click="emit('update:modelValue', !modelValue)">
    <span class="offer-switch-track" aria-hidden="true"><span /></span><span>{{ modelValue ? 'On' : 'Off' }}</span>
  </button>
</template>
<style scoped>
.offer-switch{display:inline-flex;align-items:center;gap:8px;flex:none;min-height:44px;padding:3px;border:0;background:none;color:var(--text);font:inherit;font-size:12px;cursor:pointer}.offer-switch-track{display:block;width:40px;height:24px;border-radius:20px;background:var(--text-muted,#63778b);position:relative;transition:background .15s}.offer-switch-track>span{position:absolute;left:3px;top:3px;width:18px;height:18px;background:#fff;border-radius:50%;transition:transform .15s}.on .offer-switch-track{background:var(--primary,#245df6)}.on .offer-switch-track>span{transform:translateX(16px)}.offer-switch:focus-visible{outline:3px solid var(--primary);outline-offset:3px;border-radius:6px}.offer-switch:disabled{opacity:.5;cursor:not-allowed}@media(prefers-reduced-motion:reduce){.offer-switch-track,.offer-switch-track>span{transition:none}}
</style>
