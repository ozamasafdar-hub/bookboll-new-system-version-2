<script setup>
import { computed } from 'vue'
import { Banknote, Landmark, ReceiptText, Wallet } from 'lucide-vue-next'
import InfoTip from './InfoTip.vue'
import { money } from '../lib/paymentReport.js'

const props = defineProps({ platform:Boolean, summary:{ type:Array, required:true }, loading:Boolean, available:Boolean })
const rows = computed(() => props.available && !props.loading ? props.summary : [])
const state = computed(() => props.loading ? 'Updating totals…' : !props.available ? 'Totals unavailable.' : !rows.value.length ? 'No payments match these filters.' : '')
const metrics = computed(() => [
  { key:'collected_sales', title:'Total Sales', icon:Banknote, tone:'sales',
    tip:'Customer payments collected in the selected period, after recorded refunds. Each payment counts once. Unpaid balances are excluded.' },
  { key:'platform_fees', title:'Bookboll Fees', icon:ReceiptText, tone:'fees',
    tip:'All assessed Bookboll fees on these records, including booking and membership commissions, deposits kept as fees, event fees, offline system fees and retained refund fees.' },
  { key:props.platform ? 'bank_charges' : 'provider_bank_charges', title:'Bank Charges', icon:Landmark, tone:'bank',
    tip:'Stripe online payment gateway fees '+(props.platform ? 'across the selected payments' : 'charged to your business')+', including recorded processing and conversion fees. Each fee uses its recorded checkout-currency equivalent.' },
  { key:props.platform ? 'sales_net_revenue' : 'provider_sales_net_revenue', title:'Your Revenue', icon:Wallet, tone:'revenue',
    tip:'Total Sales minus Bookboll Fees minus Bank Charges. '+(props.platform ? 'Net sales across the businesses in this view.' : 'Includes online and directly collected sales for your business.')+' Wallet payouts are tracked separately.' },
].map(metric => ({ ...metric, rows: rankedRows(metric.key) })))
function rankedRows(key) {
  return [...rows.value].sort((a, b) => {
    if ((a[key] == null) !== (b[key] == null)) return a[key] == null ? 1 : -1
    return Number(b[key] ?? 0) - Number(a[key] ?? 0) || a.currency.localeCompare(b.currency)
  })
}
function qualification(row, metric) {
  const incomplete = props.platform ? row.bank_charges_incomplete : row.provider_bank_charges_incomplete
  if (metric.tone === 'bank' && incomplete) return row[metric.key] == null ? 'Awaiting fee evidence' : 'Confirmed fees only'
  if (metric.tone === 'revenue' && (incomplete || row.owned_unallocated > 0)) return 'Provisional'
  if (metric.tone === 'fees' && row.owned_unallocated > 0) return 'Known fees only'
  return ''
}
</script>

<template>
  <section class="pt-overview" aria-label="Payment analytics" :aria-busy="loading">
    <p v-if="state" class="pt-state" role="status">{{ state }}</p>
    <div class="pt-metrics">
      <article v-for="metric in metrics" :key="metric.key" class="pt-metric" :class="'pt-'+metric.tone">
        <div class="pt-heading">
          <span class="pt-icon"><component :is="metric.icon" :size="17" aria-hidden="true"/></span>
          <h2>{{ metric.title }}</h2>
          <InfoTip :label="'About '+metric.title" :text="metric.tip" :width="290"/>
        </div>
        <div v-for="row in metric.rows" :key="row.currency" class="pt-amount">
          <strong>{{ row[metric.key] == null ? row.currency+' · —' : money(row[metric.key],row.currency).replaceAll('\u00a0',' ') }}</strong>
          <small v-if="qualification(row,metric)">{{ qualification(row,metric) }}</small>
        </div>
        <strong v-if="!rows.length" class="pt-empty">—</strong>
      </article>
    </div>
  </section>
</template>

<style scoped>
.pt-overview { container-type:inline-size; min-width:0; }
.pt-state { margin:0 0 10px; font-size:13px; }
.pt-metrics { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:12px; }
.pt-metric { min-width:0; padding:16px; border:1px solid var(--border); background:var(--surface); border-radius:12px; }
.pt-heading { display:flex; gap:8px; align-items:center; margin-bottom:14px; }
.pt-heading h2 { margin:0; font-size:14px; line-height:1.25; font-weight:650; color:var(--text); }
.pt-heading :deep(.infotip) { margin-inline-start:auto; min-width:24px; min-height:28px; }
.pt-icon { flex:none; display:grid; place-items:center; width:30px; height:30px; border-radius:8px; background:var(--info-bg); color:var(--info-ink); }
.pt-fees .pt-icon { background:var(--purple-bg); color:var(--purple-ink); }
.pt-bank .pt-icon { background:var(--warning-bg); color:var(--warning-ink); }
.pt-revenue { border-color:var(--positive-border); background:linear-gradient(135deg,var(--positive-bg),var(--surface) 80%); }
.pt-revenue .pt-icon { background:var(--positive-bg); color:var(--positive-ink); }
.pt-amount { display:grid; gap:3px; padding-block:5px; }
.pt-amount + .pt-amount { border-top:1px solid var(--border); }
.pt-amount strong,.pt-empty { font-size:clamp(16px,1.9cqi,25px); line-height:1.22; font-variant-numeric:tabular-nums; overflow-wrap:anywhere; }
.pt-amount small { font-size:12px; color:var(--text-secondary); }
@container(max-width:850px) { .pt-metrics { grid-template-columns:repeat(2,minmax(0,1fr)); } }
@container(max-width:480px) { .pt-metrics { gap:8px; } .pt-metric { padding:11px; } .pt-heading { gap:4px; margin-bottom:7px; } .pt-heading h2 { font-size:13px; } .pt-icon { display:none; } }
@container(max-width:300px) { .pt-metrics { grid-template-columns:1fr; } }
</style>
