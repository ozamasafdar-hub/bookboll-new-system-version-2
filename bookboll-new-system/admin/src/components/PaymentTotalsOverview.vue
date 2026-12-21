<script setup>
import { computed } from 'vue'
import { Banknote, Landmark, ReceiptText, Wallet, ChartNoAxesCombined, ArrowUpRight } from 'lucide-vue-next'
import InfoTip from './InfoTip.vue'
import { money } from '../lib/paymentReport.js'

const props = defineProps({ platform:Boolean, summary:{ type:Array, required:true }, loading:Boolean, available:Boolean, analyticsLink:Boolean })
defineEmits(['analytics'])
const rows = computed(() => props.available && !props.loading ? props.summary.map(row => {
  const recordedNet = props.platform ? row.sales_net_revenue : row.provider_sales_net_revenue
  const currentNet = props.platform ? row.current_sales_net : row.current_provider_sales_net
  const historical = Number(row.system_fees || 0)
  return { ...row, recordedNet, historical,
    currentFees: row.commission_fees ?? (row.platform_fees == null ? null : row.platform_fees - historical),
    currentNet: currentNet ?? (recordedNet == null ? null : Number(recordedNet) + historical),
  }
}) : [])
const taxed = computed(() => rows.value.filter(row => row.provider_tax_collected != null))
const history = computed(() => rows.value.filter(row => row.historical))
const state = computed(() => props.loading ? 'Updating totals…' : !props.available ? 'Totals unavailable.' : !rows.value.length ? 'No payments match these filters.' : '')
const metrics = computed(() => [
  { key:'collected_sales', title:'Total Sales', icon:Banknote, tone:'sales',
    parts:[['booking_sales','Bookings'],['membership_sales','Memberships'],['event_sales','Events',true],['other_sales','Other sales',true]],
    tip:'Customer payments collected in the selected period, after recorded refunds. Each payment counts once. Unpaid balances are excluded.' },
  { key:'currentFees', title:'Bookboll Fees', icon:ReceiptText, tone:'fees',
    parts:[['currentFees','Platform fees']],
    tip:'Commissions on bookings, memberships and events. Customer credit is excluded.' },
  { key:props.platform ? 'bank_charges' : 'provider_bank_charges', title:'Bank Charges', icon:Landmark, tone:'bank',
    parts:[[props.platform?'gateway_fees':'provider_gateway_fees','Payment gateway fees'],[props.platform?'cancellation_charges':'provider_cancellation_charges','Cancellation charges']],
    tip:'Stripe online payment gateway fees '+(props.platform ? 'across the selected payments' : 'charged to your business')+', including recorded processing and conversion fees. Cancellation charges are the confirmed processing costs retained on fully refunded payments. Each cost is counted once in its recorded currency.' },
  { key:'currentNet', title:props.platform ? 'Net revenue' : 'Your Revenue', icon:Wallet, tone:'revenue',
    parts:[['collected_sales','Sales'],['currentFees','Bookboll fees',false,true],['event_host_credits','Host booking credit',true,true],[props.platform?'bank_charges':'provider_bank_charges','Bank charges',false,true]],
    tip:'Total Sales minus Bookboll Fees, host booking credit and Bank Charges. '+(props.platform ? 'Net sales across the businesses in this view. Host credit belongs to the customer and cannot be withdrawn.' : 'Includes online and directly collected sales for your business.')+' Wallet payouts are tracked separately.' },
].map(metric => ({ ...metric, rows: rankedRows(metric.key) })))
function rankedRows(key) {
  return [...rows.value].sort((a, b) => {
    if ((a[key] == null) !== (b[key] == null)) return a[key] == null ? 1 : -1
    return Number(b[key] ?? 0) - Number(a[key] ?? 0) || a.currency.localeCompare(b.currency)
  })
}
function parts(row, metric) {
  return metric.parts.filter(([key,,optional]) => !optional || Number(row[key])).map(([key,label,,deduct]) => ({
    key,label,value:row[key] == null || (metric.tone === 'bank' && row[metric.key] == null) ? '—' : (deduct && Number(row[key]) ? '− ' : '') + money(row[key],row.currency).replaceAll('\u00a0',' '),
  }))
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
        <div v-for="row in metric.rows" :key="row.currency" class="pt-currency"><div class="pt-amount">
          <strong>{{ row[metric.key] == null ? row.currency+' · —' : money(row[metric.key],row.currency).replaceAll('\u00a0',' ') }}</strong>
          <small v-if="qualification(row,metric)">{{ qualification(row,metric) }}</small>
        </div><dl class="pt-breakdown"><div v-for="part in parts(row,metric)" :key="part.key"><dt>{{part.label}}</dt><dd>{{part.value}}</dd></div></dl></div>
        <strong v-if="!rows.length" class="pt-empty">—</strong>
        <button v-if="analyticsLink && ['sales','revenue'].includes(metric.tone)" type="button" class="pt-analytics" @click="$emit('analytics')"><ChartNoAxesCombined :size="15"/> View payment analytics <ArrowUpRight :size="14"/></button>
      </article>
    </div>
    <details v-if="taxed.length" class="pt-history pt-tax">
      <summary><ReceiptText :size="16" aria-hidden="true" /> Provider tax by currency</summary>
      <p>Included in sales. Refunds reduce tax on the original payment.</p>
      <dl v-for="row in taxed" :key="row.currency" class="pt-breakdown">
        <div><dt>Tax collected</dt><dd>{{money(row.provider_tax_collected,row.currency)}}</dd></div>
        <div><dt>Tax refunded</dt><dd>{{money(row.provider_tax_returned,row.currency)}}</dd></div>
        <div><dt>Net tax</dt><dd>{{money(row.provider_tax_net,row.currency)}}</dd></div>
      </dl>
    </details>
    <details v-if="history.length" class="pt-history">
      <summary>Historical offline fees · excluded above</summary>
      <p>These charges are included in the original records and exports.</p>
      <dl v-for="row in history" :key="row.currency" class="pt-breakdown">
        <div><dt>Offline fees</dt><dd>{{money(row.historical,row.currency)}}</dd></div>
        <div><dt>Total fees with offline charges</dt><dd>{{money(row.platform_fees,row.currency)}}</dd></div>
        <div><dt>Revenue after offline charges</dt><dd>{{row.recordedNet == null ? '—' : money(row.recordedNet,row.currency)}}</dd></div>
      </dl>
    </details>
  </section>
</template>

<style scoped>
.pt-tax svg{vertical-align:middle;margin-inline:4px;color:var(--primary)}
.pt-history {margin-top:10px;border:1px solid var(--border);background:var(--surface);border-radius:10px;padding:0 14px;color:var(--text);font-size:13px}
.pt-history summary {cursor:pointer;padding:13px 0;font-weight:600}
.pt-history p {margin:0;color:var(--text-secondary)}
.pt-history dl {padding-bottom:12px;max-width:34rem}
.pt-overview { container-type:inline-size; min-width:0; }
.pt-state { margin:0 0 10px; font-size:13px; }
.pt-metrics { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:12px; }
.pt-metric { min-width:0; display:flex; flex-direction:column; padding:16px; border:1px solid var(--border); background:var(--surface); border-radius:12px; }
.pt-heading { display:flex; gap:8px; align-items:center; margin-bottom:14px; }
.pt-heading h2 { margin:0; font-size:14px; line-height:1.25; font-weight:650; color:var(--text); }
.pt-heading :deep(.infotip) { margin-inline-start:auto; min-width:24px; min-height:28px; }
.pt-icon { flex:none; display:grid; place-items:center; width:30px; height:30px; border-radius:8px; background:var(--info-bg); color:var(--info-ink); }
.pt-fees .pt-icon { background:var(--purple-bg); color:var(--purple-ink); }
.pt-bank .pt-icon { background:var(--warning-bg); color:var(--warning-ink); }
.pt-revenue { border-color:var(--positive-border); background:var(--surface); }
.pt-revenue .pt-icon { background:var(--positive-bg); color:var(--positive-ink); }
.pt-amount { display:grid; gap:3px; padding-block:5px; }
.pt-currency + .pt-currency { border-top:1px solid var(--border); padding-top:14px; margin-top:12px; }
.pt-breakdown { border-top:1px solid var(--border); margin:12px 0 6px; padding-top:10px; display:grid; gap:9px; }
.pt-breakdown>div { display:flex; justify-content:space-between; align-items:baseline; gap:8px; font-size:12px; line-height:1.4; }
.pt-breakdown dt { color:var(--text-secondary); }
.pt-breakdown dd { margin:0; font-weight:600; font-variant-numeric:tabular-nums; text-align:right; white-space:nowrap; }
.pt-analytics { display:flex; align-items:center; justify-content:space-between; gap:7px; width:100%; margin-top:auto; padding:14px 0 0; border:0; background:none; color:var(--info-ink); font:inherit; font-size:12px; font-weight:600; text-align:left; cursor:pointer; }
.pt-analytics svg { flex-shrink:0; }
.pt-analytics:hover { text-decoration:underline; }
.pt-analytics:focus-visible { outline:2px solid var(--primary); outline-offset:4px; border-radius:3px; }
.pt-amount strong,.pt-empty { font-size:clamp(16px,1.9cqi,25px); line-height:1.22; font-variant-numeric:tabular-nums; overflow-wrap:anywhere; }
.pt-amount small { font-size:12px; color:var(--text-secondary); }
@container(max-width:850px) { .pt-metrics { grid-template-columns:repeat(2,minmax(0,1fr)); } }
@container(max-width:480px) { .pt-metrics { gap:8px; } .pt-metric { padding:11px; } .pt-heading { gap:4px; margin-bottom:7px; } .pt-heading h2 { font-size:13px; } .pt-icon { display:none; } }
@container(max-width:480px) { .pt-breakdown>div { flex-direction:column; gap:2px; } .pt-analytics>svg:first-child { display:none; } }
@container(max-width:300px) { .pt-metrics { grid-template-columns:1fr; } }
</style>
