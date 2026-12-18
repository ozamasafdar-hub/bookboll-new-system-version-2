<script setup>
import { computed } from 'vue'
import { sourceAmounts } from '../lib/creditPool.js'
import RefundBreakdown from './RefundBreakdown.vue'
const props = defineProps({entry:Object, money:Function})
const amounts = computed(()=>sourceAmounts(props.entry))
const summary = computed(()=>{
  const e=props.entry, a=amounts.value
  const held=e.decision_state && e.decision_state!=='credit_accepted'
  return {
    currency:e.currency, factor:10**new Intl.NumberFormat(undefined,{style:'currency',currency:e.currency}).resolvedOptions().maximumFractionDigits,
    original_minor:e.original_currency===e.currency ? e.original_minor : null,
    total_minor:e.amount_minor, card_minor:a.returned, remaining_minor:held?0:e.remaining_minor,
    decision_minor:held?e.remaining_minor:0,
    pending_card_minor:a.cardPending, spent_minor:a.used, reserved_minor:a.checkout,
    restoring_minor:a.restoredSoon, reversed_minor:e.reversed_minor, on_hold:e.state==='on_hold',
  }
})
const lines = computed(()=>{
  const e = props.entry
  const a = amounts.value
  return [
    ['Issued',e.amount_minor],['Used',a.used],['Held at checkout',a.checkout],
    ...(a.restoredSoon ? [['Restoration pending',a.restoredSoon]] : []),
    ...(a.cardPending ? [['Returning to card',a.cardPending]] : []),
    ...(e.reversed_minor ? [['Reversed',e.reversed_minor]] : []),
    ['Unused credit',e.remaining_minor],
  ]
})
</script>
<template>
  <template v-if="entry.source_type==='refund_credit'">
    <RefundBreakdown :summary="summary"/>
    <div v-if="!entry.decision_state" class="eligible">Eligible for card refund now <strong>{{money(amounts.eligible,entry.currency)}}</strong></div>
  </template>
  <dl v-else class="source-summary">
    <div v-for="[label,value] in lines" :key="label"><dt>{{label}}</dt><dd>{{money(value,entry.currency)}}</dd></div>
  </dl>
</template>
<style scoped>
.eligible{display:flex;justify-content:space-between;flex-wrap:wrap;gap:6px;margin-bottom:12px;font-size:13px;color:var(--text-secondary)}
.source-summary {display:grid;gap:7px;margin:12px 0;padding:12px;background:var(--bg);border-radius:10px;font-size:13px}
.source-summary div {display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap}
.source-summary dt {color:var(--text-secondary)}
.source-summary dd {font-weight:600;margin:0;font-variant-numeric:tabular-nums}
.source-summary div:last-child {border-top:1px solid var(--border);padding-top:8px}
</style>
