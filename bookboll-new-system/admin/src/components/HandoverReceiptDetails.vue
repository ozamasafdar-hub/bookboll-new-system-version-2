<script setup>
import { walletMoney } from '../lib/walletDirectory.js'
defineProps({ handover: {type:Object,required:true} })
</script>
<template><section class="handover-receipt"><h3>Reviewed financial handover</h3><p>{{handover.from_name}} → {{handover.to_name}}</p><dl>
<dt>Original receipt</dt><dd>{{handover.payment_reference}}</dd>
<dt>Customer paid</dt><dd>{{walletMoney(handover.original_minor,handover.original_currency,handover.original_factor)}}</dd>
<dt>Entitlement transferred</dt><dd>{{walletMoney(handover.transferred_minor,handover.currency)}}</dd>
<template v-if="handover.current_entitlement_minor!==handover.transferred_minor"><dt>After later adjustments</dt><dd>{{walletMoney(handover.current_entitlement_minor,handover.currency)}}</dd></template>
<dt>Refunds and disputes</dt><dd>{{handover.to_name}}</dd><dt>Accepted payment costs</dt><dd>{{handover.cost_payer}}</dd>
<dt>Existing collection rights</dt><dd>{{handover.future_collections?'Transferred':'Unchanged'}}</dd>
</dl><small>Original receipt ownership stays in its history. This entry records the reviewed transfer.</small></section></template>
<style scoped>.handover-receipt{border:1px solid var(--border);border-radius:12px;padding:18px;background:var(--bg)}.handover-receipt h3{margin:0;font-size:14px}.handover-receipt p{font-size:13px;line-height:1.5;margin:8px 0 18px}.handover-receipt dl{display:grid;grid-template-columns:1fr 1fr;gap:12px;font-size:12px;line-height:1.5}.handover-receipt dt{color:var(--text-secondary)}.handover-receipt dd{margin:0;text-align:right;overflow-wrap:anywhere}.handover-receipt small{display:block;font-size:11px;color:var(--text-secondary);line-height:1.5;margin-top:16px}</style>
