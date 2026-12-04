<script setup>
import { computed } from 'vue'
import { CircleCheck, Clock, RotateCcw } from 'lucide-vue-next'
import { money } from '../lib/paymentReport.js'
import { refundOrigins } from '../lib/paymentFilterControls.js'

const props = defineProps({ report:{type:Object,required:true}, currency:{type:String,required:true} })
const states = [
  {key:'paid',label:'Paid',icon:CircleCheck,detail:'Customer payments collected before fees.'},
  {key:'pending',label:'Pending',icon:Clock,detail:'Customer payments still to collect.'},
  {key:'refunded',label:'Refunded',icon:RotateCcw,detail:'Amounts marked refunded in the payment register.'},
]
const outcomes = computed(() => props.report.outcomes || {})
const origins = computed(() => refundOrigins.map(({value,label}) => ({
  label, ...props.report.refund_origins?.[value],
})).filter(row => row.count).sort((a,b) => b.amount - a.amount))
</script>

<template>
  <section class="outcome-panel" aria-label="Customer payment status">
    <header><h3>Customer payment status</h3><span>{{ currency }}</span></header>
    <div class="outcome-grid">
      <article v-for="state in states" :key="state.key" :class="state.key">
        <h4><component :is="state.icon" :size="16" aria-hidden="true" />{{ state.label }}</h4>
        <strong>{{ money(outcomes[state.key]?.amount ?? 0,currency) }}</strong>
        <span>{{ (outcomes[state.key]?.count ?? 0).toLocaleString() }} {{ outcomes[state.key]?.count === 1 ? 'payment' : 'payments' }}</span>
        <small>{{ state.detail }}</small>
      </article>
    </div>
    <p>Partly collected or refunded payments can appear in two counts. Each amount appears under its recorded status.</p>
    <details v-if="origins.length" :key="currency">
      <summary>Who requested the refunds?</summary>
      <table><thead><tr><th scope="col">Requested by</th><th scope="col">Payments</th><th scope="col">Refunded amount</th></tr></thead>
        <tbody><tr v-for="row in origins" :key="row.label"><td>{{ row.label }}</td><td>{{ row.count.toLocaleString() }}</td><td>{{ money(row.amount,currency) }}</td></tr></tbody>
      </table>
    </details>
  </section>
</template>

<style scoped>
.outcome-panel{min-width:0;border:1px solid var(--border);border-radius:12px;background:var(--surface);padding:18px 20px}
.outcome-panel header{display:flex;align-items:baseline;gap:10px;margin-bottom:16px}.outcome-panel h3,.outcome-panel h4{margin:0}.outcome-panel header span,.outcome-panel small,.outcome-panel article span,.outcome-panel p{color:var(--muted);font-size:12px}
.outcome-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px}
.outcome-grid article{display:grid;align-content:start;gap:4px}.outcome-grid article+article{border-inline-start:1px solid var(--border);padding-inline-start:16px}
.outcome-grid h4{display:flex;align-items:center;gap:7px;font-size:14px;margin-bottom:4px}.paid svg{color:var(--positive-ink)}.pending svg{color:var(--warning-ink)}.refunded svg{color:var(--purple-ink)}
.outcome-grid strong{font-size:clamp(17px,1.6vw,24px);font-variant-numeric:tabular-nums;overflow-wrap:anywhere}.outcome-panel p{margin:15px 0 0;line-height:1.5}
.outcome-panel details{margin-top:12px;border-top:1px solid var(--border);padding-top:12px}.outcome-panel summary{color:var(--primary);font-weight:600;font-size:13px;cursor:pointer}
.outcome-panel table{width:100%;font-size:13px;border-collapse:collapse;margin-top:10px;font-variant-numeric:tabular-nums}.outcome-panel th,.outcome-panel td{padding:8px;text-align:end;border-top:1px solid var(--border)}.outcome-panel th:first-child,.outcome-panel td:first-child{text-align:start}
@media(max-width:640px){.outcome-grid{grid-template-columns:1fr;gap:10px}.outcome-grid article{grid-template-columns:1fr auto}.outcome-grid strong,.outcome-grid article span{justify-self:end}.outcome-grid article span{grid-column:2;grid-row:2}.outcome-grid small{grid-column:1;grid-row:2}.outcome-grid article+article{padding:10px 0 0;border-inline-start:0;border-top:1px solid var(--border)}}
</style>
