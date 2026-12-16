<script setup>
import { computed } from 'vue'
import { sourceAmounts } from '../lib/creditPool.js'
const props = defineProps({entry:Object, money:Function})
const lines = computed(()=>{
  const e = props.entry
  const a = sourceAmounts(e)
  return [
    ['Issued',e.amount_minor],['Used',a.used],['Held at checkout',a.checkout],
    ...(a.restoredSoon ? [['Restoration pending',a.restoredSoon]] : []),
    ...(a.cardPending ? [['Returning to card',a.cardPending]] : []),
    ...(e.reversed_minor ? [['Reversed',e.reversed_minor]] : []),
    ['Returned to card',a.returned],['Unused credit',e.remaining_minor],
    ...(e.source_type==='refund_credit' ? [['Eligible for card refund now',a.eligible]] : []),
  ]
})
</script>
<template>
  <dl class="source-summary">
    <div v-for="[label,value] in lines" :key="label"><dt>{{label}}</dt><dd>{{money(value,entry.currency)}}</dd></div>
  </dl>
</template>
<style scoped>
.source-summary {display:grid;gap:7px;margin:12px 0;padding:12px;background:var(--bg);border-radius:10px;font-size:13px}
.source-summary div {display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap}
.source-summary dt {color:var(--text-secondary)}
.source-summary dd {font-weight:600;margin:0;font-variant-numeric:tabular-nums}
.source-summary div:last-child {border-top:1px solid var(--border);padding-top:8px}
</style>
