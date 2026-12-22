<script setup>
import { Minus, Plus } from 'lucide-vue-next'
const count = defineModel({ type: Number, required: true })
defineProps({
  min: { type: Number, default: 1 }, max: { type: Number, required: true },
  label: { type: String, required: true }, decrease: { type: String, required: true },
  increase: { type: String, required: true },
})
</script>

<template>
  <div role="group" :aria-label="label" class="quantity">
    <button type="button" :aria-label="decrease" :disabled="count <= min" @click="count--"><Minus aria-hidden="true" :size="17" /></button>
    <output :aria-label="label">{{ count }}</output>
    <button type="button" :aria-label="increase" :disabled="count >= max" @click="count++"><Plus aria-hidden="true" :size="17" /></button>
  </div>
</template>

<style scoped>
.quantity { display: inline-flex; align-items: center; border: 1px solid var(--ev-border); border-radius: 13px; background: var(--ev-paper); }
output { min-width: 2rem; font-size: 1rem; font-weight: 700; text-align: center; }
button { display: grid; place-items: center; min-width: 44px; min-height: 44px; padding: 0; border-radius: 12px; color: var(--ev-accent); }
button:hover:enabled { background: var(--ev-tint); }
button:disabled { color: var(--ev-secondary); opacity: .5; }
</style>
