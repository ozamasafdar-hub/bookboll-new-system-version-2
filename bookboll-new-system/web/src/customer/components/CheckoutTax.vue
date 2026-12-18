<script setup>
import { exponent, toMajor } from '../../lib/money.js'
const props = defineProps({ tax: Object, currency: String })
function money(minor) {
  const digits = exponent(props.currency)
  return props.currency + ' ' + toMajor(minor, props.currency).toLocaleString(undefined, { minimumFractionDigits: digits, maximumFractionDigits: digits })
}
</script>

<template>
  <div v-if="tax && (tax.included_minor || tax.added_minor)" class="checkout-tax">
    <div v-if="tax.included_minor"><span>Tax included</span><span>{{ money(tax.included_minor) }}</span></div>
    <div v-if="tax.added_minor"><span>Tax added</span><span>+ {{ money(tax.added_minor) }}</span></div>
    <small v-if="tax.discount_basis === 'before' && tax.basis_minor !== tax.price_minor">Includes tax calculated before discounts.</small>
  </div>
</template>

<style scoped>
.checkout-tax { font-size: 14px; color: var(--text-muted); font-variant-numeric: tabular-nums; }
.checkout-tax > div { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; flex-wrap: wrap; padding-block: 4px; }
.checkout-tax span:last-child { margin-inline-start: auto; }
</style>
