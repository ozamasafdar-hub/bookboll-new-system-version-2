<script setup>
import { computed, ref, useId, watch } from 'vue'
import { ArrowUpRight, Banknote, ChartNoAxesCombined, ChevronDown, Landmark, ReceiptText, Wallet } from 'lucide-vue-next'
import InfoTip from './InfoTip.vue'
import { money } from '../lib/paymentReport.js'
import { orderedCurrencies, revenueFigures } from '../lib/serviceAnalytics.js'

const props = defineProps({
  platform:Boolean, summary:{ type:Array, required:true }, loading:Boolean, available:Boolean,
  analyticsLink:Boolean, currency:String,
})
defineEmits(['analytics','update:currency'])
const id = useId()
const expanded = ref('')
const state = computed(() => props.loading ? 'Updating totals…' : !props.available ? 'Totals unavailable.'
  : !props.summary.length ? 'No payments match these filters.' : '')
const rows = computed(() => state.value ? [] : orderedCurrencies(props.summary).map(source => ({
  ...revenueFigures(source,props.platform), currency:source.currency, source,
  incomplete:props.platform ? source.bank_charges_incomplete : source.provider_bank_charges_incomplete,
})))
watch(rows, list => {
  if (!list.some(row => row.currency === expanded.value)) expanded.value = ''
})
const selectable = computed(() => props.currency != null && rows.value.length > 1)
const metrics = computed(() => [
  { key:'sales', title:'Sales', icon:Banknote,
    tip:'Payments collected after refunds. Each payment counts once. Unpaid balances are excluded.' },
  { key:'fees', title:'Bookboll fees', icon:ReceiptText,
    tip:'Commissions on bookings, memberships and events. Customer credit is excluded.' },
  { key:'bank', title:'Bank charges', icon:Landmark,
    tip:'Processing and conversion costs ' + (props.platform ? 'on these payments' : 'paid by your business') + ', including charges retained on fully refunded payments.' },
  { key:'net', title:props.platform ? 'Net revenue' : 'Your revenue', icon:Wallet,
    tip:'Sales less Bookboll fees, bank charges and any host credit. ' + (props.platform ? 'This covers all businesses in this view.' : 'This includes direct payments to your business.') + ' Payouts are tracked separately.' },
])
function note(row, key) {
  if (key === 'bank' && row.bank == null) return 'Awaiting fee evidence'
  if (key === 'bank' && row.incomplete) return 'Confirmed fees only'
  if (key === 'fees' && row.source.owned_unallocated > 0 && row.fees != null) return 'Known fees only'
  if (key === 'net' && row.provisional) return 'Provisional'
  return ''
}
function display(value, currency) {
  // The row heading supplies the currency. Keep the original precision and sign.
  return money(value,currency).replace(currency,'').replaceAll('\u00a0','').trim()
}
function detailGroups(row) {
  const s = row.source
  const groups = [
    { title:'Sales after refunds', lines:[
      ['Venue bookings',s.booking_sales], ['Memberships',s.membership_sales],
      ['Events',s.event_sales], ...(Number(s.other_sales) ? [['Other sales',s.other_sales]] : []),
    ] },
    { title:'Deductions', lines:[
      ['Bookboll fees',row.fees,note(row,'fees')],
      ['Bank charges',row.bank,note(row,'bank')],
      ['Payment gateway',row.bank == null ? null : props.platform ? s.gateway_fees : s.provider_gateway_fees,'',true],
      ['Cancellation charges',row.bank == null ? null : props.platform ? s.cancellation_charges : s.provider_cancellation_charges,'',true],
      ...(Number(row.host) ? [['Host booking credit',row.host]] : []),
    ] },
  ]
  if (s.provider_tax_collected != null) groups.push({ title:'Provider tax included in sales', lines:[
    ['Tax collected',s.provider_tax_collected], ['Tax refunded',s.provider_tax_returned], ['Net tax',s.provider_tax_net],
  ] })
  if (Number(s.system_fees)) groups.push({ title:'Historical offline fees · excluded above', lines:[
    ['Offline fees',s.system_fees], ['Total fees with offline charges',s.platform_fees],
    ['Revenue after offline charges',props.platform ? s.sales_net_revenue : s.provider_sales_net_revenue],
  ] })
  return groups
}
</script>

<template>
  <section class="pt-overview" aria-label="Payment summary" :aria-busy="loading">
    <header class="pt-heading">
      <div>
        <h2>Payment summary</h2>
        <p v-if="!state">{{ selectable ? 'Choose a currency for charts and breakdowns. No conversion.' : 'Sales after refunds in the original payment currency.' }}</p>
      </div>
      <button v-if="analyticsLink" type="button" class="pt-analytics" @click="$emit('analytics')">
        <ChartNoAxesCombined :size="16" aria-hidden="true"/> View analytics <ArrowUpRight :size="14" aria-hidden="true"/>
      </button>
    </header>
    <p v-if="state" class="pt-state" role="status">{{ state }}</p>
    <table v-else class="pt-table" aria-label="Payment totals by currency">
      <thead><tr>
        <th scope="col">Currency</th>
        <th v-for="metric in metrics" :key="metric.key" scope="col" :class="'pt-'+metric.key">
          <span class="pt-label"><component :is="metric.icon" :size="16" aria-hidden="true"/>
            {{ metric.title }}
            <InfoTip :label="'About '+metric.title" :text="metric.tip" :width="285"/>
          </span>
        </th>
        <th scope="col" class="pt-action" aria-label="Breakdown"></th>
      </tr></thead>
      <tbody v-for="row in rows" :key="row.currency">
        <tr class="pt-row" :class="{ 'pt-current':selectable && currency === row.currency }">
          <th scope="row">
            <label v-if="selectable" class="pt-choice">
              <input type="radio" :name="id" :checked="currency === row.currency" :aria-label="'Show charts in '+row.currency"
                @change="$emit('update:currency',row.currency)" />
              {{ row.currency }}
            </label>
            <span v-else>{{ row.currency }}</span>
          </th>
          <td v-for="metric in metrics" :key="metric.key" :class="['pt-'+metric.key,{'pt-negative':row[metric.key]<0}]">
            <bdi>{{ display(row[metric.key],row.currency) }}</bdi>
            <small v-if="note(row,metric.key)">{{ note(row,metric.key) }}</small>
          </td>
          <td class="pt-action">
            <button type="button" :aria-expanded="expanded === row.currency" :aria-controls="id+'-'+row.currency"
              :aria-label="row.currency+' breakdown'" @click="expanded = expanded === row.currency ? '' : row.currency">
              <ChevronDown :size="16" aria-hidden="true"/>
            </button>
          </td>
        </tr>
        <tr v-show="expanded === row.currency" :id="id+'-'+row.currency" class="pt-extra">
          <td colspan="6">
            <div class="pt-groups">
              <section v-for="group in detailGroups(row)" :key="group.title">
                <h3>{{ group.title }}</h3>
                <dl>
                  <div v-for="[title,amount,hint,part] in group.lines" :key="title" :class="{'pt-part':part}">
                    <dt>{{ title }}<small v-if="hint">{{ hint }}</small></dt><dd><bdi>{{ display(amount,row.currency) }}</bdi></dd>
                  </div>
                </dl>
              </section>
            </div>
          </td>
        </tr>
      </tbody>
    </table>
  </section>
</template>

<style scoped>
.pt-overview { container-type:inline-size; min-width:0; background:var(--surface); color:var(--text); border:1px solid var(--border); border-radius:12px; overflow:hidden }
.pt-heading,.pt-label,.pt-analytics,.pt-choice { display:flex; align-items:center; gap:6px }
.pt-heading { padding:16px 20px; justify-content:space-between; flex-wrap:wrap; gap:10px }
.pt-heading h2 { margin:0; font-size:16px; font-weight:650 }
.pt-heading p,.pt-state { margin:4px 0 0; font-size:12px; line-height:1.5; color:var(--text-muted) }
.pt-state { margin:0; padding:18px; text-align:center; border-top:1px solid var(--border) }
.pt-overview button { cursor:pointer; border:0; background:transparent; color:var(--primary-ink); font:inherit; font-size:13px; font-weight:600; border-radius:8px }
.pt-overview button:focus-visible,.pt-choice:has(:focus-visible) { outline:2px solid var(--primary); outline-offset:1px }
.pt-overview .pt-analytics { padding:9px 11px; background:var(--primary-soft) }
.pt-analytics:hover { text-decoration:underline }
.pt-table { width:100%; border-collapse:collapse; font-size:14px; line-height:1.35; font-variant-numeric:tabular-nums }
.pt-table th,.pt-table td { border-top:1px solid var(--border); border-bottom:0; text-align:end; vertical-align:middle; font-weight:550 }
#app .pt-table :is(th,td) { padding:8px 12px }
#app .pt-table tbody th { background:transparent; font-size:14px; color:var(--text) }
#app .pt-table th:first-child { text-align:start; padding-inline-start:20px; font-weight:650 }
#app .pt-table thead th { font-size:12px; color:var(--text-muted); background:var(--bg-subtle); padding-block:7px; font-weight:600 }
.pt-label { justify-content:flex-end; white-space:nowrap }
.pt-label :deep(.infotip) { min-height:24px; min-width:20px }
.pt-sales svg { color:var(--info-ink) }
.pt-fees svg { color:var(--purple-ink) }
.pt-bank svg { color:var(--warning-ink) }
.pt-net svg,.pt-table td.pt-net { color:var(--positive-ink) }
.pt-table td.pt-sales,.pt-table td.pt-net { font-size:clamp(14px,1.55cqi,18px); font-weight:650 }
.pt-table td.pt-negative { color:var(--danger-ink) }
.pt-table small { display:block; margin-top:2px; font-size:11px; font-weight:500; color:var(--text-muted) }
#app .pt-table .pt-row.pt-current { background:color-mix(in srgb,var(--primary-soft) 65%,var(--surface)) }
#app .pt-table .pt-current th { color:var(--primary-ink); box-shadow:inset 3px 0 var(--primary) }
.pt-choice { cursor:pointer; min-height:34px; width:max-content; gap:9px; border-radius:4px }
.pt-choice input { margin:0; width:16px; height:16px; accent-color:var(--primary); cursor:pointer }
.pt-choice:hover { color:var(--primary-ink) }
#app .pt-table .pt-action { width:46px; padding:6px 12px 6px 0 }
.pt-action button { display:grid; place-items:center; width:36px; height:36px; color:var(--text-muted) }
.pt-action button:hover,.pt-action button[aria-expanded=true] { background:var(--primary-soft); color:var(--primary-ink) }
.pt-action button[aria-expanded=true] svg { transform:rotate(180deg) }
#app .pt-extra td { text-align:start; padding:18px 20px; background:var(--bg-subtle) }
.pt-groups { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(230px,100%),1fr)); gap:20px 32px }
.pt-groups h3 { margin:0 0 8px; font-size:13px; font-weight:650 }
.pt-groups dl,.pt-groups dd { margin:0 }
.pt-groups dl>div { display:flex; justify-content:space-between; gap:8px; padding-block:3px; font-size:12px }
.pt-groups dt { color:var(--text-secondary); font-weight:450 }
.pt-groups dd { text-align:end; font-weight:600 }
.pt-groups .pt-part { padding-inline-start:12px; border-inline-start:2px solid var(--border); color:var(--text-muted) }
.pt-part dd { font-weight:450 }
@container(max-width:830px) {
  .pt-label>svg { display:none }
  #app .pt-table :is(th,td) { padding-inline:7px }
  #app .pt-table th:first-child { padding-inline-start:14px }
  .pt-heading,#app .pt-extra td { padding:14px }
}
@container(max-width:660px) {
  .pt-bank,.pt-fees { display:none }
  .pt-table { font-size:13px }
  .pt-choice { min-height:36px; gap:5px }
  #app .pt-table .pt-action { padding-inline:0 4px; width:40px }
  .pt-overview .pt-analytics { padding:8px; font-size:12px }
  .pt-heading { display:grid; grid-template-columns:1fr auto; gap:4px 8px }
  .pt-heading>div { display:contents }
  .pt-heading p { grid-column:1/-1; grid-row:2; margin:0 }
}
@container(max-width:460px) {
  .pt-label { gap:2px }
  .pt-table { --pt-action-width:36px }
  .pt-table .pt-choice input { width:14px; height:14px }
  #app .pt-table :is(th,td) { padding-inline:3px; overflow-wrap:anywhere }
  #app .pt-table th:first-child { padding-inline-start:10px; width:21% }
  .pt-table td.pt-sales,.pt-table td.pt-net { font-size:clamp(11px,3.55cqi,14px) }
  #app .pt-table thead th,.pt-table small { font-size:11px }
  #app .pt-table tbody th { font-size:12px }
  #app .pt-table th:first-child { white-space:nowrap }
  #app .pt-table .pt-action button { width:32px; margin-inline:auto; outline-offset:-2px }
  .pt-label { white-space:normal; line-height:1.2 }
  #app .pt-table .pt-action { width:var(--pt-action-width); padding-inline:0 }
  #app .pt-extra td { padding:14px }
  .pt-overview .pt-analytics svg:first-child { display:none }
  .pt-heading h2 { font-size:15px }
}
@container(max-width:330px) {
  .pt-heading { display:flex; padding:12px 10px }
  .pt-heading p { order:1 }
  #app .pt-table thead th:first-child { font-size:10px }
  .pt-table { --pt-action-width:34px }
  .pt-label { gap:0 }
  .pt-label :deep(.infotip) { min-width:16px }
  .pt-choice { gap:3px; font-size:11px }
  #app .pt-table th:first-child { padding-inline-start:6px }
}
</style>
