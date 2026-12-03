<script setup>
import { computed } from 'vue'
import { ArrowDown, ArrowUpRight, ChevronDown, Clock3 } from 'lucide-vue-next'
import { bookbollReceiptGroups, externalBusinessMetrics, paymentBreakdown, paymentCards } from '../lib/paymentMetrics.js'
import { money } from '../lib/paymentReport.js'

const props = defineProps({
  platform: Boolean,
  summary: { type: Array, required: true },
  loading: Boolean,
  available: Boolean,
})
const primaryKey = computed(() => props.platform ? 'bookboll_received' : 'provider_received')
const metrics = computed(() => {
  const all = paymentCards(props.platform)
  return [all.find(([key]) => key === primaryKey.value), ...all.filter(([key]) => key !== primaryKey.value)]
})
const ownedPending = [
  ['owned_platform_pending','Platform fee to collect'],
  ['owned_venue_pending','Venue share to collect'],
  ['owned_unallocated_pending','Pending amount with an unknown fee split'],
]
const providerMethods = [
  { title:'Deposit and payment on arrival', description:'Bookboll keeps the online deposit as its fee. Your business collects the remaining balance from the customer.' },
  { title:'Full online payment', description:'Your online wallet receives your share after Bookboll and Stripe fees. Each payment has a 14-day hold before it can be included in a monthly payout.' },
  { title:'Staff-created bookings', description:'Your business collects the payment directly. The agreed offline booking fee is charged to your online wallet and remains due after cancellation.' },
]
const panels = computed(() => props.platform ? [
  { title:'Bookboll receipts and costs', note:'Paid payments', groups:bookbollReceiptGroups },
  { title:'Business sales and unpaid bookings', groups:[
    { title:'External businesses', rows:[
      ['provider_received','Received by external businesses','Paid business revenue after Bookboll fees, including staff-created bookings.'],
      ...externalBusinessMetrics,
    ]},
    { title:'Bookboll venues awaiting payment', rows:ownedPending },
  ]},
] : [
  { title:'Where your earnings came from', note:'Paid payments', groups:[{rows:paymentBreakdown(false)}] },
  { title:'How payments are split', groups:providerMethods },
])
const recorded = computed(() => props.available && !props.loading ? props.summary : [])
const state = computed(() => props.loading ? 'Updating totals…' : !props.available ? 'Totals unavailable.' : !props.summary.length ? 'No recorded amounts match these filters.' : '')
const pendingCosts = computed(() => recorded.value.filter(row => Number(row.processing_costs_pending) > 0))
function hasAmount(row, key) {
  return row[key] != null && row[key] !== '' && Number.isFinite(Number(row[key]))
}
function amount(row, key) {
  if (!hasAmount(row,key)) return (row.currency || 'Currency unknown') + ' · Not recorded'
  return money(row[key], row.currency).replaceAll('\u00a0', ' ')
}
function jumpToRecords(event) {
  if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return
  const heading = document.getElementById('ledger-heading')
  if (!heading) return
  event.preventDefault()
  heading.focus({preventScroll:true})
  heading.scrollIntoView({block:'start'})
}
</script>

<template>
  <section class="pt-overview" aria-labelledby="payment-totals-title" :aria-busy="loading">
    <header class="pt-header">
      <h2 id="payment-totals-title">Payment totals &amp; breakdowns</h2>
      <a class="pt-link" href="#ledger-heading" @click="jumpToRecords">Payment records <ArrowDown :size="14" aria-hidden="true" /></a>
    </header>
    <p v-if="state" role="status" class="pt-state">{{ state }}</p>
    <div class="pt-metrics" :class="{ 'pt-provider':!platform }">
      <article v-for="[key,title,description] in metrics" :key="key" class="pt-metric" :class="{ 'pt-primary':key === primaryKey }">
        <h3>{{ title }}</h3>
        <div class="pt-amounts">
          <b v-for="(row,i) in recorded" :key="row.currency || i" :class="{ 'pt-long':amount(row,key).length > 16, 'pt-unrecorded':!hasAmount(row,key) }">{{ amount(row,key) }}</b>
          <b v-if="!recorded.length">—</b>
        </div>
        <p>{{ description }}</p>
        <RouterLink v-if="key === 'provider_received_online'" class="pt-link" to="/payment-setup">Open online wallet <ArrowUpRight :size="13" aria-hidden="true" /></RouterLink>
      </article>
    </div>
    <p v-if="pendingCosts.length" class="pt-pending">
      <Clock3 :size="15" aria-hidden="true" />
      <span>Totals include confirmed Stripe fees. Fee records awaiting confirmation<span v-for="(row,i) in pendingCosts" :key="row.currency || i">{{ i ? ', ' : ' — ' }}{{ row.currency || 'Currency unknown' }} ({{ row.processing_costs_pending }})</span>.</span>
    </p>
    <div class="pt-panels">
      <details v-for="panel in panels" :key="panel.title" class="pt-panel" :open="!platform">
        <summary>
          <h3>{{ panel.title }}</h3><span v-if="panel.note">{{ panel.note }}</span>
          <ChevronDown :size="16" aria-hidden="true" />
        </summary>
        <div class="pt-panel-content">
          <section v-for="group in panel.groups" :key="group.title || panel.title" class="pt-group">
            <h4 v-if="group.title">{{ group.title }}</h4>
            <p v-if="group.description">{{ group.description }}</p>
            <dl v-if="group.rows">
              <div v-for="[key,title,description] in group.rows" :key="key" class="pt-row">
                <dt>{{ title }}<small v-if="description">{{ description }}</small></dt>
                <dd><span v-for="(row,i) in recorded" :key="row.currency || i" :class="{'pt-unrecorded':!hasAmount(row,key)}">{{ amount(row,key) }}</span><span v-if="!recorded.length">—</span></dd>
              </div>
            </dl>
          </section>
        </div>
      </details>
    </div>
  </section>
</template>

<style scoped>
.pt-overview { min-width:0; width:100%; container-type:inline-size; color:var(--text); }
.pt-header { display:flex; align-items:baseline; justify-content:space-between; gap:8px 16px; flex-wrap:wrap; margin:0 0 10px; }
.pt-header h2 { margin:0; font-size:17px; font-weight:700; }
.pt-link { display:inline-flex; align-items:center; gap:4px; width:fit-content; color:var(--primary-ink,var(--primary)); text-decoration:underline; text-underline-offset:3px; font-size:12px; font-weight:600; }
.pt-link:hover { text-decoration-thickness:2px; }
.pt-state { margin:0 0 10px; font-size:13px; }
.pt-metrics { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:1px; padding:1px; border-radius:10px; overflow:hidden; background:var(--pay-border,var(--border)); }
.pt-metrics.pt-provider { grid-template-columns:repeat(4,minmax(0,1fr)); }
.pt-metric { min-width:0; background:var(--pay-surface,var(--surface)); padding:13px 16px; }
.pt-metric.pt-primary { box-shadow:inset 3px 0 var(--primary); background:var(--primary-soft,#edf3ff); }
.pt-metric h3 { margin:0; font-size:12px; font-weight:650; color:var(--text-secondary,var(--text)); }
.pt-amounts { display:grid; align-content:start; gap:2px; margin:5px 0; font-size:clamp(17px,2.2cqi,25px); font-variant-numeric:tabular-nums; line-height:1.22; }
.pt-amounts b { font-weight:650; letter-spacing:-.035em; overflow-wrap:anywhere; }
.pt-primary .pt-amounts b { font-weight:750; }
.pt-amounts .pt-long { font-size:.83em; }
.pt-amounts b.pt-unrecorded,.pt-row .pt-unrecorded { font-size:12px; font-weight:500; letter-spacing:normal; color:var(--text-muted,var(--muted)); line-height:1.5; }
.pt-overview .pt-pending { display:flex; align-items:baseline; gap:6px; margin:8px 0 0; }
.pt-pending svg { align-self:flex-start; flex-shrink:0; }
.pt-overview p,.pt-row small { font-size:12px; line-height:1.45; color:var(--text-muted,var(--muted)); }
.pt-metric p { margin:6px 0 0; max-width:60ch; }
.pt-metric .pt-link { margin-top:7px; }
.pt-panels { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); align-items:start; gap:12px; margin-top:12px; }
.pt-panel { min-width:0; background:var(--pay-surface,var(--surface)); border:1px solid var(--pay-border,var(--border)); border-radius:10px; }
.pt-panel summary { display:flex; align-items:center; gap:8px; padding:11px 14px; cursor:pointer; list-style:none; }
.pt-panel summary::-webkit-details-marker { display:none; }
.pt-panel summary h3 { flex:1; margin:0; font-size:14px; line-height:1.4; font-weight:650; }
.pt-panel summary span { color:var(--text-muted,var(--muted)); font-size:11px; }
.pt-panel summary svg { flex-shrink:0; transform:rotate(-90deg); }
.pt-panel[open] summary svg { transform:none; }
.pt-panel-content { border-top:1px solid var(--pay-border,var(--border)); padding:0 14px; }
.pt-group { padding:9px 0; }
.pt-group + .pt-group { border-top:1px solid var(--pay-border,var(--border)); }
.pt-group h4 { margin:0 0 3px; font-size:12px; font-weight:700; }
.pt-group p { margin:0; }
.pt-group dl { margin:0; }
.pt-row { display:grid; grid-template-columns:minmax(0,1fr) fit-content(62%); align-items:baseline; gap:12px; padding:4px 0; font-size:12px; line-height:1.45; }
.pt-row dt { overflow-wrap:anywhere; }
.pt-row small { display:block; font-size:11px; margin:2px 0 0; }
.pt-row dd { display:grid; gap:2px; margin:0; text-align:end; font-variant-numeric:tabular-nums; font-weight:650; overflow-wrap:anywhere; }
.pt-overview :is(a,summary):focus-visible { outline:2px solid var(--primary); outline-offset:2px; border-radius:3px; }
:global(.payments-page #ledger-heading) { scroll-margin-block-start:85px; }
@container(max-width:760px) {
  .pt-metrics,.pt-metrics.pt-provider { grid-template-columns:repeat(2,minmax(0,1fr)); }
  .pt-panels { grid-template-columns:1fr; gap:8px; }
}
@container(max-width:430px) {
  .pt-metrics,.pt-metrics.pt-provider { grid-template-columns:1fr; }
  .pt-metric { display:grid; grid-template-columns:minmax(0,1fr) fit-content(65%); column-gap:10px; align-items:baseline; padding:9px 12px; }
  .pt-amounts { margin:0; text-align:end; }
  .pt-metric p { grid-column:1/-1; margin-top:3px; font-size:11px; }
  .pt-metric .pt-link { grid-column:1/-1; margin-top:4px; }
  .pt-row { gap:8px; }
}
</style>
