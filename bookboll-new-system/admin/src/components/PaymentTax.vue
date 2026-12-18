<script setup>
import { ReceiptText } from 'lucide-vue-next'
const props = defineProps({ tax: Object, refund: Boolean })
function amount(n) {
  const { currency, factor } = props.tax
  const digits = Math.log10(factor)
  return currency + ' ' + (n / factor).toLocaleString(undefined, { minimumFractionDigits:digits, maximumFractionDigits:digits })
}
</script>
<template>
  <details v-if="tax" class="payment-tax" :open="refund">
    <summary><ReceiptText :size="17" aria-hidden="true"/>{{refund ? 'Tax in this refund' : 'Provider tax'}} <b>{{amount(tax.tax_minor)}}</b></summary>
    <dl>
      <div><dt>Excluding tax</dt><dd>{{amount(tax.net_minor)}}</dd></div>
      <div v-for="(part,i) in tax.components" :key="i"><dt>{{part.name}} · {{part.rate_bps/100}}%</dt><dd>{{amount(part.amount_minor)}}</dd></div>
      <div><dt>Including tax</dt><dd>{{amount(tax.total_minor)}}</dd></div>
      <div v-if="!refund && tax.returned_minor"><dt>Tax refunded</dt><dd>− {{amount(tax.returned_minor)}}</dd></div>
      <div v-if="!refund && tax.returned_minor"><dt>Net tax</dt><dd>{{amount(tax.tax_minor-tax.returned_minor)}}</dd></div>
    </dl>
  </details>
</template>
<style scoped>
.payment-tax{background:var(--surface);color:var(--text);font-size:14px;border:1px solid var(--border);padding:14px;border-radius:12px;font-variant-numeric:tabular-nums}
summary{cursor:pointer;font-weight:600}summary svg{vertical-align:middle;margin-inline-end:6px;color:var(--primary)}
b{float:right}dl{margin:12px 0 0;display:grid;gap:9px}dl div{display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap}
dt{color:var(--text-secondary);overflow-wrap:anywhere}dd{margin:0;font-weight:600}
</style>
