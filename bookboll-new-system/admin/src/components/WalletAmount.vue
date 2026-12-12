<script setup>
import { computed } from 'vue'
import { walletAmountLabels, walletAmountTone } from '../lib/walletAmounts.js'

const props = defineProps({
  minor: [Number, String],
  currency: { type: String, default: 'AUD' },
  factor: { type: Number, default: 100 },
  quote: Object,
  recordedMinor: [Number, String],
  allocatedMinor: [Number, String],
  signed: Boolean,
})
const amounts = computed(() => walletAmountLabels(props))
</script>

<template>
  <span class="wallet-amount" :data-tone="walletAmountTone(minor, signed)">
    <strong class="wallet-amount-primary" :title="amounts.explanation">{{ amounts.primary }}</strong>
    <small v-if="amounts.secondary" class="wallet-amount-secondary">Wallet · {{ amounts.secondary }}</small>
  </span>
</template>

<style scoped>
.wallet-amount{display:inline-flex;flex-direction:column;align-items:inherit;gap:3px;max-width:100%;font-variant-numeric:tabular-nums;line-height:1.4}
.wallet-amount-primary{font-size:inherit;font-weight:inherit;overflow-wrap:anywhere}
.wallet-amount-secondary{display:block;color:var(--text-muted);font-size:12px;font-weight:450;line-height:1.45;letter-spacing:normal;overflow-wrap:anywhere}
.wallet-amount[data-tone=debit] .wallet-amount-primary{color:var(--danger-ink)}
.wallet-amount[data-tone=credit] .wallet-amount-primary{color:var(--positive-ink)}
.wallet-amount[data-tone=neutral] .wallet-amount-primary{color:var(--text)}
.wallet-amount[data-tone=debit] .wallet-amount-secondary{color:var(--danger-ink)}
</style>
