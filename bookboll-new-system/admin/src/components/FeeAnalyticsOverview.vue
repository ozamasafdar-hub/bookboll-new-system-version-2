<script setup>
import { computed } from 'vue'
import { orderedCurrencies } from '../lib/serviceAnalytics.js'
import { money, labelFor } from '../lib/paymentReport.js'
import TrendChart from './viz/TrendChart.vue'

const props = defineProps({
  summary: { type:Array, required:true },
  analytics: { type:Object, required:true },
  types: { type:Array, required:true },
  currency: { type:String, required:true },
  canReset: Boolean,
  aud: Object,
})
defineEmits(['update:currency', 'reset'])
const currencies = computed(() => orderedCurrencies(props.summary))
const selected = rows => rows.find(row => row.currency === props.currency)
const points = computed(() => props.analytics.timeline.map(group => ({
  label:group.key, value:selected(group.summary)?.earned_fees ?? 0,
})))
const feeTypes = computed(() => (props.analytics.fee_types || [])
  .map(group => ({label:labelFor(props.types,group.key), totals:selected(group.summary)}))
  .filter(group => group.totals)
  .sort((a,b) => b.totals.earned_fees - a.totals.earned_fees || a.label.localeCompare(b.label)))
</script>

<template>
  <section v-if="!currencies.length" class="fee-empty" aria-live="polite">
    <h3>No matching fee transactions</h3>
    <button v-if="canReset" class="btn" @click="$emit('reset')">Clear filters</button>
  </section>
  <template v-else>
    <section class="fee-panel">
      <div v-if="aud" class="fee-aud">
        <div>
          <h3>Bookboll fee revenue</h3>
          <p>Earned fees in AUD before processing costs, using recorded conversions.</p>
          <p v-if="aud.missing_count" class="fee-missing">{{ aud.missing_count.toLocaleString() }} {{ aud.missing_count === 1 ? 'fee has' : 'fees have' }} no AUD conversion. See the original currencies below.</p>
        </div>
        <strong v-if="Number.isSafeInteger(aud.amount_minor)" dir="ltr">
          <span v-if="aud.missing_count">Partial total</span>{{ money(aud.amount_minor / 100, 'AUD') }}
        </strong>
        <strong v-else>Awaiting AUD rates</strong>
      </div>
      <header><h3>Fee totals by currency</h3><p>Choose a currency to see when fees were earned and which service they came from.</p></header>
      <div class="fee-scroll"><table>
        <thead><tr><th>Currency</th><th>Earned fees</th><th>Pending fees</th><th>Refunded fees</th><th>Transactions</th></tr></thead>
        <tbody><tr v-for="row in currencies" :key="row.currency" :class="{selected:row.currency === currency}">
          <th scope="row"><label><input type="radio" name="fee-breakdown-currency" :checked="row.currency === currency" :aria-label="'Show breakdown for ' + row.currency" @change="$emit('update:currency',row.currency)" />{{ row.currency }}</label></th>
          <td class="earned" data-label="Earned">{{ money(row.earned_fees,row.currency) }}</td><td data-label="Pending">{{ money(row.pending_fees,row.currency) }}</td><td data-label="Refunded">{{ money(row.refunded,row.currency) }}</td><td data-label="Transactions">{{ row.fee_records.toLocaleString() }}</td>
        </tr></tbody>
      </table></div>
    </section>
    <section class="fee-panel">
      <header><h3>Earned fees over time</h3><p>{{ analytics.grain === 'month' ? 'Monthly' : 'Daily' }} · {{ currency }}</p></header>
      <div class="fee-chart"><TrendChart :points="points" mode="bars" color="var(--primary)" :height="190" :value-formatter="value => money(value,currency)" /></div>
      <p v-if="analytics.undated_allocations" class="fee-note">Fee transactions without a recorded date appear in totals only.</p>
    </section>
    <section class="fee-panel">
      <header><h3>Fees by type</h3><p>{{ currency }}</p></header>
      <div class="fee-scroll"><table>
        <thead><tr><th>Fee type</th><th>Earned fees</th><th>Pending fees</th><th>Refunded fees</th><th>Transactions</th></tr></thead>
        <tbody><tr v-for="item in feeTypes" :key="item.label"><th scope="row">{{ item.label }}</th>
          <td class="earned" data-label="Earned">{{ money(item.totals.earned_fees,currency) }}</td><td data-label="Pending">{{ money(item.totals.pending_fees,currency) }}</td><td data-label="Refunded">{{ money(item.totals.refunded,currency) }}</td><td data-label="Transactions">{{ item.totals.fee_records.toLocaleString() }}</td>
        </tr></tbody>
      </table></div>
    </section>
  </template>
</template>

<style scoped>
.fee-aud { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:12px; padding:18px 20px; border-bottom:1px solid var(--border); }
.fee-aud p { margin:4px 0 0; font-size:13px; color:var(--text-muted); }
.fee-aud .fee-missing, .fee-aud span { color:var(--warning-ink); }
.fee-aud strong { font-size:21px; font-variant-numeric:tabular-nums; }
.fee-aud span { display:block; font-size:12px; font-weight:600; margin-bottom:4px; }
.fee-panel,.fee-empty{min-width:0;border:1px solid var(--border);border-radius:12px;background:var(--surface);overflow:hidden}
.fee-panel header{padding:18px 20px 12px}.fee-panel h3,.fee-empty h3{margin:0;font-size:16px}.fee-panel p{margin:5px 0 0;color:var(--muted);font-size:12px;line-height:1.5}
.fee-scroll{overflow-x:auto}.fee-panel table{width:100%;border-collapse:collapse;font-size:13px;font-variant-numeric:tabular-nums}
.fee-panel th,.fee-panel td{padding:12px 20px;text-align:end;white-space:nowrap;border-top:1px solid var(--border)}.fee-panel th:first-child{text-align:start}
.fee-panel thead th{background:var(--bg);color:var(--muted);font-size:12px;font-weight:600}.fee-panel tbody th{font-weight:600}
.fee-panel .earned{font-weight:700}.selected{background:var(--primary-soft)}.selected th:first-child{box-shadow:inset 3px 0 var(--primary)}
.fee-panel label{display:inline-flex;align-items:center;gap:9px;cursor:pointer}.fee-panel input{accent-color:var(--primary);margin:0}
.fee-chart{padding:0 16px 12px}.fee-panel .fee-note{padding:0 20px 12px}.fee-empty{padding:28px;text-align:center}.fee-empty button{margin-top:12px}
@media(max-width:700px){.fee-panel td,.fee-panel th{padding:10px 12px}.fee-panel header{padding:14px 12px}.fee-chart{padding:0 4px 8px}}
@media(max-width:700px){
 .fee-panel table,.fee-panel tbody{display:block}
 .fee-panel thead{position:absolute;clip-path:inset(50%);overflow:hidden;width:1px;height:1px}
 .fee-panel tbody tr{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));border-top:1px solid var(--border);padding:12px 16px;gap:10px 16px}
 .fee-panel tbody th,.fee-panel tbody td{padding:0;text-align:start;border:0;white-space:normal;overflow-wrap:anywhere;color:var(--text)}
 .fee-panel tbody th{grid-column:1/-1}
 .fee-panel tbody th label{cursor:pointer;width:100%;min-height:32px}
 .fee-panel tbody .selected{box-shadow:inset 3px 0 var(--primary)}
 .fee-panel tbody .selected th{box-shadow:none}
 .fee-panel tbody td::before{content:attr(data-label);display:block;font-size:11px;font-weight:500;color:var(--text-muted)}
}
</style>
