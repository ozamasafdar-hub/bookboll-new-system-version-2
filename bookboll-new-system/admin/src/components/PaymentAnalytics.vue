<script setup>
import { computed, onMounted, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import DonutChart from './viz/DonutChart.vue'
import ServiceRevenue from './ServiceRevenue.vue'
import { currentFeeOptions, reportCurrency, venuePerformance } from '../lib/serviceAnalytics.js'
import PaymentStatusBreakdown from './PaymentStatusBreakdown.vue'
import PaymentOutcomeCharts from './PaymentOutcomeCharts.vue'
import FeeTypeBreakdown from './FeeTypeBreakdown.vue'
import FeeAnalyticsOverview from './FeeAnalyticsOverview.vue'
import { paymentRegisterLocation, paymentViewScope, readPaymentView, writePaymentView } from '../lib/paymentViewHistory.js'
import { supportSession } from '../lib/businessSupport.js'
import { RefreshCw, ChevronRight, ArrowUpRight, Banknote, Wallet } from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { paymentBreakdown, metricValue } from '../lib/paymentMetrics.js'
import { channelOptions, methodOptions, money, periodDates, filterError, queryFilters, labelFor } from '../lib/paymentReport.js'
import PaymentFilterControls from './PaymentFilterControls.vue'
import PaymentTotalsOverview from './PaymentTotalsOverview.vue'
import { paymentFilterDefaults as defaults, appliedCriteria, filterChoices, reconcileFilterChoices, selectQuickView } from '../lib/paymentFilterControls.js'
import MultiSelect from './MultiSelect.vue'
import TrendChart from './viz/TrendChart.vue'
import HBarChart from './viz/HBarChart.vue'
import ExternalBusinessTotals from './ExternalBusinessTotals.vue'
import '../pages/payments.css'

const props = defineProps({ feeRegister:Boolean, initialDates:Object })
const router = useRouter(), route = useRoute()
const tab = props.feeRegister ? 'fees' : 'payments'
const filters = reactive(defaults()), period = ref(props.initialDates ? 'custom' : 'all')
if (props.initialDates) {
  filters.from_date = props.initialDates.from
  filters.to_date = props.initialDates.to
}
const data = ref(null), loading = ref(true), error = ref(''), chartCurrency = ref(''), trendMetric = ref('')
const options = computed(() => data.value?.filter_options || { currencies:[], venues:[], listings:[], programs:[], businesses:[] })
const { currentUser } = useCurrentUser()
const platform = computed(() => data.value?.perspective ? data.value.perspective === 'platform' : ['super_admin','admin','country_admin','platform_staff','platform_viewer','data_room'].includes(currentUser.value?.role))
const summary = computed(() => data.value?.summary || [])
const analytics = computed(() => data.value?.analytics || { timeline:[], channels:[], methods:[], venues:[] })
const breakdown = computed(() => platform.value ? [
  ['commission_fees','Bookboll fees'], ['owned_online','Own venues · online'], ['owned_onsite','Own venues · on site'],
  ['owned_unallocated','Own venues · split unavailable'], ['bookboll_processing_fees','Processing costs paid by Bookboll'],
] : paymentBreakdown(false))
const invalid = computed(() => filterError(filters))
const usable = computed(() => !!data.value && !loading.value && !error.value && !invalid.value)
const currencyOptions = computed(() => options.value.currencies.map(value => ({ value, label:value })))
const selectedSummary = computed(() => summary.value.find(row => row.currency === chartCurrency.value))
const choices = computed(() => {
  const list = filterChoices(filters, options.value, platform.value, props.feeRegister)
  for (const key of ['fee_kind','allocation_type','method']) list[key] = currentFeeOptions(list[key])
  const names = {booking_platform_fee:'Booking commission',membership_platform_fee:'Membership commission',online_collection_fee:'Online collection fee',event_fee:'Event fee'}
  list.fee_kind = list.fee_kind.map(type => ({ ...type, label:names[type.value] || type.label }))
  return list
})
const canReset = computed(() => !!(filters.booking_id || filters.from_date || filters.to_date || appliedCriteria(filters, choices.value).length))
function changeFilter(key, value) {
  filters[key] = value
  reconcileFilterChoices(filters, options.value, platform.value, key)
}
function removeFilter({ key, value }) {
  changeFilter(key, key === 'scope' ? 'all' : Array.isArray(filters[key]) ? filters[key].filter(item => item !== value) : '')
}
const metricOptions = computed(() => platform.value ? [
  ['collected_sales','Collected sales'],['bookboll_received','Bookboll received'],['platform_fees','Platform fees'],['processing_fees','Stripe processing costs'],['bookboll_processing_fees','Processing costs covered by Bookboll'],['bookboll_net_received','Bookboll after processing costs'],['owned_venue_received','Own venue revenue'],['total_sales','Total sales · GMV'],['provider_received','External businesses received'],['owned_pending','Own bookings to collect'],
] : [['collected_sales','Collected sales'],['provider_received','Your net earnings'],['total_sales','Total sales · GMV'],['provider_pending','Still to collect'],['platform_fees','Bookboll fees'],['provider_processing_fees','Your Stripe processing costs']])
const receivedKey = computed(() => platform.value ? 'bookboll_received' : 'provider_received')
const pendingKey = computed(() => platform.value ? 'owned_pending' : 'provider_pending')
const trendTitle = computed(() => metricOptions.value.find(([key]) => key === trendMetric.value)?.[1] || '')
const trendPoints = computed(() => analytics.value.timeline.map(row => ({label:row.key,value:metricValue(row.summary,chartCurrency.value,trendMetric.value)})))
const methodBars = computed(() => analytics.value.methods.map(row => ({label:labelFor(methodOptions,row.key),value:metricValue(row.summary,chartCurrency.value,receivedKey.value)})).filter(row => row.value).sort((a,b) => b.value-a.value))
const venues = computed(() => [...analytics.value.venues].filter(row => row.summary.some(s => s.currency === chartCurrency.value)).sort((a,b) => value(b,'total_sales')-value(a,'total_sales')))
const performance = computed(() => venuePerformance(analytics.value.venues, chartCurrency.value, platform.value))
const channels = computed(() => analytics.value.channels.filter(row => row.summary.some(s => s.currency === chartCurrency.value)))
function value(row,key) { return metricValue(row.summary,chartCurrency.value,key) }
function amount(row,key) { return money(value(row,key),chartCurrency.value) }
function amounts(key) {
  return [usable.value && selectedSummary.value ? money(selectedSummary.value[key],chartCurrency.value) : '—']
}
let timer, requestId = 0
async function load(refresh = false) {
  clearTimeout(timer)
  const request = ++requestId
  if (invalid.value) { loading.value=false; return }
  loading.value=true; error.value=''
  const result = await apiFetch('/admin/payments/analytics', {query:{...queryFilters(filters),report_version:2,presentation:props.feeRegister ? 'fees' : platform.value ? 'receipts' : 'payments', ...(refresh === true ? {refresh:1} : {})}})
  if (request !== requestId) return
  loading.value=false
  if (!result.success || !result.data?.analytics) { error.value=result.message || 'Could not load payment analytics.'; return }
  data.value=result.data
  chartCurrency.value = reportCurrency(summary.value,chartCurrency.value,filters.currency)
  rememberReport()
  if (!metricOptions.value.some(([key]) => key === trendMetric.value)) trendMetric.value='collected_sales'
}
function rememberReport() {
  if (route.path !== '/dashboard' || route.query.tab !== tab) return
  writePaymentView(paymentViewScope(currentUser.value,supportSession()), route.fullPath, {
    filters, period:period.value, chartCurrency:chartCurrency.value, analyticsTab:tab,
  }, window.history)
}
watch(chartCurrency, rememberReport)
function openRegister(review = false) {
  const scope = paymentViewScope(currentUser.value, supportSession())
  const selected = {...filters}
  if (review === true) selectQuickView(selected,'review')
  router.push(paymentRegisterLocation(scope, props.feeRegister ? '/bookboll-fees' : '/payments', {
    filters:selected, period:period.value, chartCurrency:chartCurrency.value,
  }))
}
function setPeriod() { if (period.value !== 'custom') [filters.from_date,filters.to_date]=periodDates(period.value) }
function reset() { period.value='all'; Object.assign(filters,defaults()) }
watch(filters, () => { ++requestId; loading.value=true; clearTimeout(timer); timer=setTimeout(load,250) }, {deep:true,flush:'sync'})
onMounted(() => {
  const saved=readPaymentView(paymentViewScope(currentUser.value,supportSession()),route.fullPath,window.history)
  if (saved?.analyticsTab === tab) {
    Object.assign(filters,defaults(),saved.filters)
    for (const key of ['fee_kind','allocation_type','method']) {
      filters[key] = currentFeeOptions(filters[key].map(value => ({value}))).map(item => item.value)
    }
    period.value=saved.period || 'all'
    chartCurrency.value=saved.chartCurrency || ''
    setPeriod()
  }
  load()
})
onBeforeUnmount(() => { ++requestId; clearTimeout(timer) })
</script>

<template>
  <div class="payments-page payment-analytics">
    <div class="pa-heading"><div><h2>{{ feeRegister ? 'Bookboll fees' : 'Payments & revenue' }}</h2><p v-if="!feeRegister">Includes online and staff-recorded payments.</p></div><div class="pay-actions"><button class="btn" :disabled="loading" @click="load(true)"><RefreshCw :size="15" /> Refresh</button><button class="btn btn-primary" :disabled="!usable" @click="openRegister">{{ feeRegister ? 'View fee transactions' : 'View payment records' }} <ArrowUpRight :size="15" /></button></div></div>
    <section class="pay-period" aria-label="Payment analytics filters">
      <label>Period<select v-model="period" aria-label="Payment analytics period" @change="setPeriod"><option value="all">All time</option><option value="today">Today</option><option value="7">Last 7 days</option><option value="30">Last 30 days</option><option value="month">This month</option><option value="last_month">Last month</option><option value="year">This year</option><option value="last_year">Last year</option><option value="custom">Custom dates</option></select></label>
      <template v-if="period === 'custom'"><label>From<input v-model="filters.from_date" type="date" aria-label="Payment analytics start date" /></label><label>To<input v-model="filters.to_date" type="date" :min="filters.from_date || undefined" aria-label="Payment analytics end date" /></label></template>
      <div class="pay-filter"><span>Currencies to include</span><MultiSelect v-model="filters.currency" :options="currencyOptions" placeholder="All currencies" /></div>

    </section>
    <div class="pa-controls">
      <PaymentFilterControls :fee-register="feeRegister" :filters="filters" :choices="choices" :platform="platform" :ready="data?.report_version === 2" :can-reset="canReset"
        @change="changeFilter" @remove="removeFilter" @quick="key => selectQuickView(filters,key,feeRegister)" @reset="reset" />
    </div>
    <p v-if="invalid || error" class="pay-notice pay-error" role="alert">{{ invalid || error }} <button v-if="error" class="pay-link" @click="load">Try again</button></p>
    <p v-if="!feeRegister && usable && data.review_count" class="pay-notice">{{ data.review_count.toLocaleString() }} unresolved allocations are excluded from totals and charts. <button type="button" class="pay-link" @click="openRegister(true)">Review in Payment records</button></p>
    <p v-if="!feeRegister && usable && data.fee_split_count" class="pay-notice">{{ data.fee_split_count.toLocaleString() }} own-venue allocations need a fee split. Confirmed receipts count once. Fee and venue amounts may be incomplete.</p>
    <template v-if="usable && !feeRegister && summary.length">
      <PaymentTotalsOverview v-model:currency="chartCurrency" :platform="platform" :summary="summary" :available="usable" />
      <PaymentStatusBreakdown :report="data.customer_payment_outcomes?.[chartCurrency] || {}" :currency="chartCurrency" />
      <div class="venue-shares" v-if="performance.sales.rows.length">
        <DonutChart title="Sales by venue" :icon="Banknote" :currency="chartCurrency" :slices="performance.sales.rows" />
        <DonutChart title="Net revenue by venue" :icon="Wallet" :currency="chartCurrency" :slices="performance.revenue.rows" :provisional="performance.revenue.provisional" />
      </div>
      <ServiceRevenue :currency="chartCurrency" :groups="analytics.purposes || []" :summary="summary" :platform="platform" />
    </template>
    <p v-if="loading" class="pa-state" role="status">{{ feeRegister ? 'Loading fee analytics…' : 'Loading payment analytics…' }}</p>
    <FeeTypeBreakdown v-if="usable && !feeRegister" :types="choices.fee_kind" :groups="analytics.fee_types || []" :currency="chartCurrency" />
    <FeeAnalyticsOverview v-if="usable && feeRegister" :aud="data.platform_fees_aud" v-model:currency="chartCurrency" :summary="summary" :analytics="analytics" :types="choices.fee_kind" :can-reset="canReset" @reset="reset" />
    <template v-else-if="usable">
      <p v-if="!summary.length" class="pa-state">No classified payment records match these filters.</p>
      <template v-else>
        <div class="pa-chart-toolbar"><h3>Payment activity · {{ chartCurrency }}</h3></div>
        <PaymentOutcomeCharts :analytics="analytics" :currency="chartCurrency" />
        <div class="pa-grid">
          <section class="pay-panel"><div class="pa-panel-head"><div><h3>{{ trendTitle }}</h3><p>{{ analytics.grain === 'month' ? 'Monthly' : 'Daily' }} · {{ chartCurrency }}</p></div><label class="pa-metric-label">Show<select v-model="trendMetric" aria-label="Payment trend metric"><option v-for="[key,title] in metricOptions" :key="key" :value="key">{{ title }}</option></select></label></div><TrendChart :points="trendPoints" color="#0d9488" :prefix="chartCurrency + ' '" :value-formatter="v => money(v,chartCurrency)" :height="210" /><p v-if="analytics.undated_allocations" class="pa-note">{{ analytics.undated_allocations }} undated allocations are included in totals but cannot appear on the timeline.</p></section>
          <section class="pay-panel"><h3>{{ platform ? 'Bookboll received' : 'Your business received' }} by method</h3><p>Paid amounts allocated to {{ platform ? "Bookboll" : "your business" }}.</p><HBarChart :rows="methodBars" color="#4c8dff" :value-formatter="v => money(v,chartCurrency)" /></section>
        </div>
        <section class="pay-panel pa-table-panel"><h3>Sales by channel</h3><p>Includes paid and pending sales. Gateway costs are shown separately.</p><div class="pay-table-wrap"><table class="pay-table"><thead><tr><th>Channel</th><th>Total sales</th><th>{{ platform ? 'Bookboll received' : 'Your business received' }}</th><th>{{ platform ? 'Platform fees' : 'Bookboll fees' }}</th><th>{{ platform ? 'External businesses received' : 'Still to collect' }}</th></tr></thead><tbody><tr v-for="row in channels" :key="row.key"><td>{{ labelFor(channelOptions,row.key) }}</td><td>{{ amount(row,'total_sales') }}</td><td>{{ amount(row,receivedKey) }}</td><td>{{ amount(row,'platform_fees') }}</td><td>{{ amount(row,platform ? 'provider_received' : 'provider_pending') }}</td></tr></tbody></table></div></section>
        <div class="pay-breakdown">
          <details class="pay-panel pay-collapsible"><summary class="pay-panel-heading"><h2>{{ platform ? 'Where Bookboll’s money came from' : 'Where your money came from' }}</h2><span>Paid only <ChevronRight :size="16" /></span></summary><dl><div v-for="[key,title] in breakdown" :key="key"><dt>{{ title }}</dt><dd><span v-for="text in amounts(key)" :key="text">{{ text }}</span></dd></div></dl></details>
          <details v-if="platform" class="pay-panel pay-collapsible"><summary class="pay-panel-heading"><h2>External businesses</h2><ChevronRight :size="16" /></summary><ExternalBusinessTotals :amounts="amounts" /></details>
          <section v-else class="pay-panel"><h3>Sales &amp; staff bookings</h3><dl><div><dt>Total sales · paid + pending</dt><dd><span v-for="text in amounts('total_sales')" :key="text">{{ text }}</span></dd></div><div><dt>Collected from staff-added bookings<small>Direct payments recorded by staff</small></dt><dd><span v-for="text in amounts('provider_manual')" :key="text">{{ text }}</span></dd></div></dl></section>
        </div>
        <section class="pay-panel pa-table-panel"><h3>Venue payment details</h3><p>{{ chartCurrency }} · Total sales include paid and pending payments.</p><div class="pay-table-wrap"><table class="pay-table"><thead><tr><th>Venue</th><th>Total sales</th><th>{{ platform ? 'Bookboll received' : 'Your business received' }}</th><th>{{ platform ? 'Platform fees' : 'Bookboll fees' }}</th><th v-if="platform">Own venue revenue</th><th>{{ platform ? 'Own bookings to collect' : 'Still to collect' }}</th><th v-if="platform">External businesses received</th></tr></thead><tbody><tr v-for="row in venues" :key="row.key"><td>{{ row.label }}</td><td>{{ amount(row,'total_sales') }}</td><td>{{ amount(row,receivedKey) }}</td><td>{{ amount(row,'platform_fees') }}</td><td v-if="platform">{{ amount(row,'owned_venue_received') }}</td><td>{{ amount(row,pendingKey) }}</td><td v-if="platform">{{ amount(row,'provider_received') }}</td></tr></tbody></table></div></section>
      </template>
    </template>
  </div>
</template>

<style scoped>
.venue-shares { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:18px; }
@media(max-width:850px) { .venue-shares { grid-template-columns:minmax(0,1fr); } }
.pa-controls{background:var(--surface);border:1px solid var(--border);border-radius:12px;min-width:0}.payment-analytics{min-width:0}.payment-analytics .pay-stat h2{font-size:12px}.payment-analytics .pay-panel-heading h2{font-size:14px}
.payment-analytics{display:grid;grid-template-columns:minmax(0,1fr);gap:20px}.pa-heading,.pa-chart-toolbar,.pa-panel-head{display:flex;justify-content:space-between;gap:20px;align-items:center}.payment-analytics h2{font-size:18px;margin:0}.payment-analytics h3{font-size:15px;margin:0 0 6px}.payment-analytics p{color:var(--muted);font-size:12px;line-height:1.6;margin:6px 0 14px}.pa-heading .pay-actions{flex-shrink:0}.payment-analytics .pay-period,.payment-analytics .pay-summary,.payment-analytics .pay-breakdown,.payment-analytics .pay-notice{margin:0}.pa-chart-toolbar label,.pa-metric-label{display:grid;gap:5px;font-size:11px;font-weight:600}.pa-chart-toolbar select,.pa-metric-label select{padding:8px;border:1px solid var(--border);background:var(--surface);color:var(--text);border-radius:7px;font:inherit;max-width:240px}.pa-grid{display:grid;grid-template-columns:minmax(0,1.45fr) minmax(0,1fr);gap:18px}.pa-grid .pay-panel{min-width:0}.pa-filters{border:1px solid var(--border);border-radius:10px;background:var(--surface)}.pa-state{padding:24px;text-align:center}.pa-table-panel .pay-table{min-width:680px}.pa-table-panel td:not(:first-child){white-space:nowrap;font-variant-numeric:tabular-nums}.pa-table-panel .pay-table td:nth-child(4){min-width:130px}small{display:block;color:var(--muted);margin-top:5px;font-size:11px}.pa-note{font-size:11px!important}@media(max-width:1000px){.pa-grid{grid-template-columns:1fr}.pa-heading{align-items:flex-start}}@media(max-width:600px){.pa-heading,.pa-chart-toolbar,.pa-panel-head{flex-direction:column;align-items:stretch}.pa-heading .pay-actions{flex-wrap:wrap}.pa-metric-label select{max-width:100%}}
</style>
