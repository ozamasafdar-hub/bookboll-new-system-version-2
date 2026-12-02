<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
const route=useRoute(),router=useRouter()
import { Search, Download, SlidersHorizontal, RefreshCw, ArrowUpDown, ChevronRight } from 'lucide-vue-next'
import { fetchPaymentsDashboard, fetchPaymentBulkSelection } from '../lib/payments.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP } from '../lib/permissions.js'
import { usePremium } from '../lib/premium.js'
import { downloadCSV } from '../lib/useExport.js'
import { pushToast } from '../lib/toast.js'
import PaymentLedgerEntry from '../components/PaymentLedgerEntry.vue'
import PaymentBulkDialog from '../components/PaymentBulkDialog.vue'
import { entryAllocations, selectionState, updateSelection } from '../lib/paymentBulk.js'
import { paymentCategories, channelOptions, methodOptions, statusOptions, paymentSources, allocationTypes, salesOrigins, paymentPurpose, paymentTitle, labelFor, money, periodDates, filterError, queryFilters, legacyPaymentRows, listingsForVenues, keepAvailableListings } from '../lib/paymentReport.js'
import MultiSelect from '../components/MultiSelect.vue'
import PaymentDetails from '../components/PaymentDetails.vue'
import PaymentReleaseChecks from '../components/PaymentReleaseChecks.vue'
import BookingDetailModal from '../components/BookingDetailModal.vue'
import './payments.css'
import './payment-bulk.css'
import { paymentCards, paymentBreakdown } from '../lib/paymentMetrics.js'
import ExternalBusinessTotals from '../components/ExternalBusinessTotals.vue'

const { currentUser, can } = useCurrentUser()
const { requirePremium } = usePremium()
const perspective = ref('')
const platform = computed(() => perspective.value ? perspective.value === 'platform' : ['super_admin', 'admin', 'country_admin', 'platform_staff'].includes(currentUser.value?.role))
const canRefund = computed(() => ['super_admin','admin'].includes(currentUser.value?.role) && platform.value && !currentUser.value?.owner_user_id)
const bulkAllowed=ref(false), selection=ref(new Map()), bulkAction=ref('')
const selectingAll=ref(false), allFiltered=ref(false)
let selectionRequest=0
const canBulk=computed(() => bulkAllowed.value && currentUser.value?.role === 'super_admin' && platform.value && !currentUser.value?.owner_user_id)
const pageSelection=computed(() => selectionState({bookings:[{allocations:rows.value.flatMap(entryAllocations)}]},selection.value))
function selectEntries(entries,checked) {
  if (!canBulk.value || loading.value || selectingAll.value) return
  selection.value=updateSelection(selection.value,entries,checked); allFiltered.value=false
}
function clearSelection() { ++selectionRequest; selectingAll.value=false; allFiltered.value=false; selection.value=new Map() }
async function selectAllFiltered() {
  if (!canBulk.value || loading.value || selectingAll.value || invalid.value || error.value) return
  const request=++selectionRequest; selectingAll.value=true
  try {
    const result=await fetchPaymentBulkSelection(query())
    if (request !== selectionRequest) return
    if (!result.success) throw new Error(result.message)
    selection.value=new Map(result.data.rows.map(row => [String(row.id),row])); allFiltered.value=true
  } catch(e) { if (request === selectionRequest) pushToast(e.message,'error') }
  finally { if (request === selectionRequest) selectingAll.value=false }
}
function bulkSaved(data) { bulkAction.value=''; clearSelection(); pushToast(data.partial ? 'Stopped. Refreshing payments to show any saved batches.' : `Payment changes saved · ${data.audit_ids.length} audit ${data.audit_ids.length === 1 ? 'record' : 'records'}` ,data.partial ? 'info' : 'success'); load(true) }
const refundRequested = ref(false)
function closeDetails(options={}){selected.value=null;if(route.query.payment&&!options.navigating){const q={...route.query};delete q.payment;router.replace({query:q})}}
function openDetails(p, refund = false) { refundRequested.value = refund; selected.value = p }
const defaults = () => ({ search:'', booking_id:'', currency:[], status:[], method:[], allocation_type:[], sales_origin:[], source:[], location_id:[], listing_id:[], program_id:[], business_id:[], from_date:'', to_date:'', amount_min:'', amount_max:'', scope:'all' })
const filters = reactive(defaults())
const period = ref('all'), advanced = ref(false), page = ref(1), perPage = ref(25), total = ref(0), sort = ref('date'), sortDir = ref('desc')
const allocationTotal = ref(0)
const rows = ref([]), summary = ref([]), options = ref({ currencies:[], venues:[], listings:[], programs:[], businesses:[] }), ready = ref(null), reviewCount = ref(0)
const listingOptions = computed(() => listingsForVenues(options.value.listings, filters.location_id).map(listing => ({
  ...listing, label: `${listing.label}${listing.venue_name ? ' · ' + listing.venue_name : ''}`,
})))
watch(() => filters.location_id, () => {
  const next = keepAvailableListings(filters.listing_id, listingOptions.value)
  if (next.length !== filters.listing_id.length) filters.listing_id = next
}, { deep:true })
const feeSplitCount = ref(0), feeSplitStatuses = ref({})
const feeSplitStatusText = computed(() => Object.entries(feeSplitStatuses.value).map(([status,count]) => `${Number(count).toLocaleString()} ${labelFor(statusOptions,status).toLowerCase()}`).join(' · '))
const loading = ref(false), error = ref(''), exporting = ref(false), selected = ref(null), bookingId = ref(null), collectId = ref(null)
const invalid = computed(() => filterError(filters))
const lastPage = computed(() => Math.max(1, Math.ceil(total.value / perPage.value)))
const currencies = computed(() => (options.value.currencies || []).map(value => ({ value, label:value })))
const programOptions = computed(() => listingsForVenues(options.value.programs, filters.location_id).map(program => ({
  ...program, label: [program.label, program.venue_name].filter(Boolean).join(' · '),
})))
watch(() => filters.location_id, () => {
  filters.program_id = keepAvailableListings(filters.program_id, programOptions.value)
}, { deep:true })
const advancedCount = computed(() => ['status','method','allocation_type','sales_origin','location_id','listing_id','program_id','business_id','amount_min','amount_max'].filter(key => Array.isArray(filters[key]) ? filters[key].length : filters[key] !== '').length)
let timer, requestId = 0
const query = () => ({ ...queryFilters(filters), report_version:2, presentation:'payments', sort:sort.value, sort_dir:sortDir.value })
async function load(refresh = false) {
  if (refresh === true) clearSelection()
  clearTimeout(timer)
  const id = ++requestId
  if (invalid.value) { loading.value = false; return }
  loading.value = true; error.value = ''
  try {
    const result = await fetchPaymentsDashboard({ ...query(), page:page.value, records_per_page:perPage.value, group_by:'stripe', ...(refresh === true ? { refresh:1 } : {}) })
    if (id !== requestId) return
    if (!result.success) throw new Error(result.message || 'Could not load payments.')
    const data = result.data || {}
    ready.value = data.report_version === 2
    perspective.value = data.perspective || ''
    bulkAllowed.value = data.can_bulk_edit === true
    if (!bulkAllowed.value) clearSelection()
    rows.value = ready.value ? data.payments.data : legacyPaymentRows(data)
    total.value = Number(data.payments?.total ?? rows.value.length)
    allocationTotal.value = Number(data.payments?.allocation_total ?? total.value)
    summary.value = ready.value ? data.summary || [] : []
    reviewCount.value = ready.value ? data.review_count || 0 : 0
    feeSplitCount.value = ready.value ? data.fee_split_count || 0 : 0
    feeSplitStatuses.value = data.fee_split_statuses || {}
    options.value = { currencies:[], venues:[], listings:[], programs:[], businesses:[], ...data.filter_options }
  } catch (e) {
    if (id !== requestId) return
    error.value = e.message || 'Could not load payments. Please try again.'
    rows.value = []; summary.value = []; total.value = 0
  } finally { if (id === requestId) loading.value = false }
}
watch(filters, () => { clearSelection(); ++requestId; clearTimeout(timer); page.value = 1; loading.value = true; timer = setTimeout(load, 250) }, { deep:true, flush:'sync' })
function setPeriod() { if (period.value !== 'custom') [filters.from_date, filters.to_date] = periodDates(period.value) }
function reset() {
 if(route.query.booking||route.query.search||route.query.source){const q={...route.query};delete q.booking;delete q.ref;delete q.search;delete q.source;router.replace({query:q})} period.value = 'all'; Object.assign(filters, defaults()) }
function setPurpose(values) {
  filters.source = values
  const q = { ...route.query }
  if (values.length) q.source = values.join(',')
  else delete q.source
  router.replace({ query: q })
}
watch(() => route.query.source, value => {
  const values = String(value || '').split(',').filter(key => paymentSources.some(option => option.value === key))
  if (values.join(',') !== filters.source.join(',')) filters.source = values
}, { immediate:true })
function goTo(next) { page.value = next; load() }
function changeSort(key) { sortDir.value = sort.value === key && sortDir.value === 'desc' ? 'asc' : 'desc'; sort.value = key; page.value = 1; load() }
function amounts(key) {
  if (!ready.value || error.value || invalid.value || loading.value) return ['—']
  return summary.value.length ? summary.value.map(s => money(s[key], s.currency)) : ['No recorded amount']
}
const cards = computed(() => paymentCards(platform.value))
const breakdown = computed(() => paymentBreakdown(platform.value))
const canCollect = p => p.can_collect && can(CAP.ACCEPT_PAYMENTS) && p.recipient_kind === (platform.value ? 'bookboll' : 'provider')
function viewBooking(p, collect = false) { collectId.value = collect ? String(p.source_payment_id || p.id) : null; bookingId.value = String(p.booking_id) }
async function exportRows() {
  if (!can(CAP.EXPORT_PAYMENTS) || (!platform.value && !requirePremium('exports'))) return
  exporting.value = true
  const snapshot = { ...query(), group_by:'allocation' }, collected = [], ids = new Set()
  try {
    let expected
    for (let n = 1; ; n++) {
      const response = await fetchPaymentsDashboard({ ...snapshot, page:n, records_per_page:250 })
      if (!response.success || response.data?.report_version !== 2) throw new Error('The updated payment report is required to export records.')
      const data = response.data.payments
      if (expected !== undefined && expected !== data.total) throw new Error('Payments changed during export. Please try again.')
      expected = data.total
      for (const row of data.data) {
        if (ids.has(row.id)) throw new Error('Payments changed during export. Please try again.')
        ids.add(row.id); collected.push(row)
      }
      if (collected.length >= expected) break
      if (!data.data.length) throw new Error('The export was incomplete. Please try again.')
    }
    if (!collected.length) { pushToast('No matching payments to export.', 'info'); return }
    // Spreadsheet formulas must not execute when customer-supplied names are opened in Excel.
    const safe = value => /^[=+\-@\t\r]/.test(String(value ?? '')) ? "'" + value : value
    const allocationColumns = [['display_reference','Payment reference'],['id','Allocation record'],['source_payment_id','Original payment record'],['allocation_id','Saved internal allocation'],['checkout_reference','Checkout'],['checkout_payment_reference','Checkout payment'],['payment_id','Original allocation reference'],['booking_ref','Booking'],['payment_date','Payment date'],['customer_name','Customer'],['venue_name','Venue'],['recipient_label','Recipient'],['category','Allocation'],['channel','Sales channel'],['created_by_name','Booking created by'],['method','Method'],['currency','Currency'],['amount','Amount'],['status','Status'],['fee_rate','Recorded percentage %'],['fee_type','Fee rule'],['fee_source','Fee source'],['review_reason','Review note']]
    const columns = platform.value ? allocationColumns : [['display_reference','Payment reference'],['payment_id','Internal payment reference'],['payment_date','Payment date'],['customer_name','Customer'],['venue_name','Venue'],['title','Payment'],['method','Method'],['currency','Currency'],['amount','Customer payment'],['fee_amount','Bookboll fee'],['processing_amount','Confirmed gateway fee'],['processing_pending','Gateway fees awaiting confirmation'],['net_amount','Your net earnings'],['pending_amount','Your amount to collect'],['status','Status']]
    columns.splice(1, 0, ['purpose_label','Payment for'], ['listing_name','Listing'], ['membership_name','Membership'], ['member_id','Member ID'], ['context_label','Payment description'])
    const exportData = collected.map(row => ({ ...row, purpose_label: paymentPurpose(row), context_label: paymentTitle(row) }))
    downloadCSV(exportData, columns.map(([key,label]) => ({ label, fn:r => safe(r[key]) })), platform.value ? 'payment_allocations' : 'your_payments')
  } catch (e) { pushToast(e.message, 'error') }
  finally { exporting.value = false }
}
function applyRecordRoute() {
 bookingId.value=null;collectId.value=null;selected.value=null
 filters.booking_id=/^\d+$/.test(String(route.query.booking||''))?String(route.query.booking):''
 if (route.query.search) filters.search=String(route.query.search)
 if (/^\d+$/.test(String(route.query.payment||''))) openDetails({id:String(route.query.payment),original:true})
}
watch(()=>[route.query.payment,route.query.search,route.query.booking],applyRecordRoute)
onMounted(()=>{applyRecordRoute();load()})
onBeforeUnmount(() => { ++requestId; clearTimeout(timer) })
</script>

<template>
  <div class="page payments-page">
    <header class="page-header">
      <div><h1>Payments</h1><p>{{ platform ? 'Bookboll earnings, venue collections and provider sales.' : 'Your payments, net earnings and amounts still to collect.' }}</p></div>
      <div class="pay-actions"><button class="btn" :disabled="loading" @click="load(true)"><RefreshCw :size="15" /> Refresh</button><button v-if="can(CAP.EXPORT_PAYMENTS)" class="btn" :disabled="exporting || !ready || loading || !!invalid" @click="exportRows"><Download :size="15" /> {{ exporting ? 'Exporting…' : 'Export CSV' }}</button></div>
    </header>

    <PaymentReleaseChecks v-if="canRefund && route.query.diagnostics==='payments'" />

    <section class="pay-period" aria-label="Payment reporting period">
      <label>Period<select v-model="period" @change="setPeriod"><option value="all">All time</option><option value="today">Today</option><option value="7">Last 7 days</option><option value="30">Last 30 days</option><option value="month">This month</option><option value="last_month">Last month</option><option value="custom">Custom dates</option></select></label>
      <template v-if="period === 'custom'"><label>From<input v-model="filters.from_date" type="date" /></label><label>To<input v-model="filters.to_date" type="date" :min="filters.from_date || undefined" /></label></template>
      <div class="pay-filter"><span>Currency</span><MultiSelect v-model="filters.currency" :options="currencies" placeholder="All currencies" /></div>
      <p>Totals follow all selected filters.<br />Paid: payment date. Unpaid: recorded date.</p>
    </section>
    <p v-if="invalid" class="pay-notice pay-error" role="alert">{{ invalid }}</p>
    <p v-if="error" class="pay-notice pay-error" role="alert">{{ error }} <button class="pay-link" @click="load">Try again</button></p>
    <p v-if="ready === false && !error" class="pay-notice">Payment records are available. Earnings totals will appear after the updated payment report is deployed; the existing totals do not reliably separate fees from provider money.</p>
    <p v-if="ready && reviewCount && !loading && !error" class="pay-notice">{{ reviewCount.toLocaleString() }} payment records need a financial review. They are excluded from earnings until resolved. <button class="pay-link" @click="filters.scope = 'review'">Review records</button></p>
    <p v-if="platform && ready && feeSplitCount && !loading && !error" class="pay-notice"><b>{{ feeSplitCount.toLocaleString() }} Bookboll records have a missing historical fee split.</b> Ownership is confirmed; paid amounts already count once in Bookboll received. The old records do not say how much was platform fee versus venue revenue. {{ feeSplitStatusText }}. Cancelled amounts do not count as received or pending. <button class="pay-link" @click="filters.scope = 'fee_split'">View missing splits</button></p>

    <details class="pay-summary-disclosure" :open="!platform"><summary>{{platform?'Payment totals & breakdowns':'Your earnings for this period'}} <ChevronRight :size="16"/></summary>
    <section class="pay-summary" :class="{ 'pay-summary-platform':platform }" aria-label="Payment totals" :aria-busy="loading">
      <article v-for="[key,title,description] in cards" :key="key" class="pay-stat"><h2>{{ title }}</h2><strong v-for="amount in amounts(key)" :key="amount">{{ amount }}</strong><p>{{ description }}</p><router-link v-if="!platform&&key==='provider_received_online'" class="pay-link" to="/payment-setup">Open online wallet ↗</router-link></article>
    </section>

    <div class="pay-breakdown">
      <details class="pay-panel pay-collapsible"><summary class="pay-panel-heading"><h2>{{ platform ? 'Where Bookboll’s money came from' : 'Where your money came from' }}</h2><span>Paid only <ChevronRight :size="16" /></span></summary>
        <dl><div v-for="[key,title] in breakdown" :key="key"><dt>{{ title }}</dt><dd><span v-for="amount in amounts(key)" :key="amount">{{ amount }}</span></dd></div></dl>
      </details>
      <details class="pay-panel pay-context pay-collapsible"><summary class="pay-panel-heading"><h2>{{ platform ? 'External businesses' : 'How payments are split' }}</h2><ChevronRight :size="16" /></summary>
        <template v-if="platform"><ExternalBusinessTotals :amounts="amounts" /><hr /><h3>Own bookings awaiting payment</h3><dl><div><dt>Platform fee to collect</dt><dd><span v-for="amount in amounts('owned_platform_pending')" :key="amount">{{ amount }}</span></dd></div><div><dt>Venue share to collect</dt><dd><span v-for="amount in amounts('owned_venue_pending')" :key="amount">{{ amount }}</span></dd></div><div><dt>Pending · split needs review</dt><dd><span v-for="amount in amounts('owned_unallocated_pending')" :key="amount">{{ amount }}</span></dd></div></dl></template>
        <template v-else><h2>Your money, clearly separated</h2><h3>Deposit + arrival</h3><p>The online deposit is Bookboll’s fee. Collect the remaining balance from your customer at the venue.</p><hr /><h3>Full online payment</h3><p>Your online wallet shows your net earnings after Bookboll and Stripe fees, the 14-day hold and bank payouts.</p><hr /><h3>Bookings added by your staff</h3><p>Offline booking fees follow your saved fee agreement and are charged to your online wallet. Cancellation does not reverse these fees.</p></template>
      </details>
    </div>

    </details>

    <section class="pay-ledger" aria-labelledby="ledger-heading" :aria-busy="loading">
      <div class="pay-ledger-heading"><div><h2 id="ledger-heading">Payment records</h2><p>{{ ready ? 'Open a payment to see its fees and the booking or membership it belongs to.' : 'Existing records · allocation verification pending' }}</p></div><span>{{ total.toLocaleString() }} {{ total === 1 ? 'payment' : 'payments' }}</span></div>
      <div class="pay-tools"><div class="pay-search"><Search :size="17" /><input v-model="filters.search" type="search" maxlength="150" aria-label="Search payments" placeholder="Search a payment, booking, membership or customer…" /></div><div v-if="ready" class="pay-purpose-filter"><MultiSelect :model-value="filters.source" @update:model-value="setPurpose" :options="paymentSources" placeholder="All payment purposes" /></div><button class="btn" :aria-expanded="advanced" aria-controls="payment-filters" @click="advanced = !advanced"><SlidersHorizontal :size="16" /> Filters{{ advancedCount ? ' (' + advancedCount + ')' : '' }}</button><button class="pay-link" @click="reset">Reset</button></div>
      <p v-if="(filters.source.includes('subscription') || filters.program_id.length) && can(CAP.VIEW_SUBSCRIPTIONS)" class="pay-booking-filter">Offline membership receipts are in the member register. <router-link class="pay-link" :to="{path:'/subscriptions',query:filters.program_id.length===1?{program:filters.program_id[0]}:{}}">Open member collections</router-link></p>
      <p v-if="filters.booking_id" class="pay-booking-filter">Payments for booking {{ route.query.ref || '#'+filters.booking_id }} <button class="pay-link" @click="reset">Show all payments</button></p>
      <div v-if="advanced" id="payment-filters" class="pay-advanced">
        <div class="pay-filter"><span>Status</span><MultiSelect v-model="filters.status" :options="statusOptions" placeholder="All statuses" /></div><div class="pay-filter"><span>Payment method</span><MultiSelect v-model="filters.method" :options="methodOptions" placeholder="All methods" /></div>
        <template v-if="ready">
          <div v-if="platform" class="pay-filter"><span>Bookboll fee or provider share</span><MultiSelect v-model="filters.allocation_type" :options="allocationTypes" placeholder="All fee and share types" /></div>
          <div class="pay-filter"><span>Payment origin</span><MultiSelect v-model="filters.sales_origin" :options="salesOrigins" placeholder="All payment origins" /></div>
          <div class="pay-filter"><span>Membership listing</span><MultiSelect v-model="filters.program_id" :options="programOptions" placeholder="All membership listings" /></div>
          <div v-if="platform" class="pay-filter"><span>Business</span><MultiSelect v-model="filters.business_id" :options="options.businesses" placeholder="All businesses" /></div>
          <div class="pay-filter"><span>Venue</span><MultiSelect v-model="filters.location_id" :options="options.venues" placeholder="All venues" /></div>
          <div class="pay-filter"><span>Venue booking listing</span><MultiSelect v-model="filters.listing_id" :options="listingOptions" placeholder="All listings" /><small v-if="filters.location_id.length">Listings in your selected venues.</small></div>
        </template>
        <div class="pay-amount-range"><label>Minimum amount<input v-model="filters.amount_min" type="number" min="0" step="0.01" placeholder="No minimum" /></label><label>Maximum amount<input v-model="filters.amount_max" type="number" min="0" step="0.01" placeholder="No maximum" /></label></div>
      </div>
      <div v-if="ready" class="pay-scopes" role="group" aria-label="Filter recipient"><button :class="{active:filters.scope === 'all'}" :aria-pressed="filters.scope === 'all'" @click="filters.scope = 'all'">All records</button><button v-if="platform" :class="{active:filters.scope === (platform ? 'bookboll' : 'provider')}" :aria-pressed="filters.scope === (platform ? 'bookboll' : 'provider')" @click="filters.scope = platform ? 'bookboll' : 'provider'">{{ platform ? 'Bookboll’s share' : 'Your share' }}</button><button v-if="platform" :class="{active:filters.scope === 'provider'}" :aria-pressed="filters.scope === 'provider'" @click="filters.scope = 'provider'">Provider’s share</button><button v-if="platform" :class="{active:filters.scope === 'fee_split'}" :aria-pressed="filters.scope === 'fee_split'" @click="filters.scope = 'fee_split'">Historical fee splits</button><button :class="{active:filters.scope === 'review'}" :aria-pressed="filters.scope === 'review'" @click="filters.scope = 'review'">Needs review</button></div>
      <div v-if="canBulk && selection.size" class="pay-bulk-bar"><div><b>{{ allFiltered ? 'All filtered transactions selected · ' + selection.size.toLocaleString() + ' allocations' : selection.size ? selection.size.toLocaleString() + ' allocations selected' : 'Select payments to make changes' }}</b><small>Superadmin only · selection stays across pages and clears when filters change.</small><button v-if="total && !allFiltered" class="pay-link pay-select-all" :disabled="loading || selectingAll || !!error || !!invalid" @click="selectAllFiltered">{{ selectingAll ? 'Selecting all matches…' : `Select all ${total.toLocaleString()} filtered transactions` }}</button></div><div class="pay-actions"><button class="btn" :disabled="!selection.size || loading || selectingAll" @click="bulkAction='mark_paid'">Mark pending as paid</button><button class="btn" :disabled="!selection.size || loading || selectingAll" @click="bulkAction='reassign'">Change allocation / recipient</button><button v-if="selection.size" class="pay-link" @click="clearSelection">Clear selection</button></div></div>
      <div class="pay-table-wrap"><table class="pay-table"><thead><tr><th v-if="canBulk" class="pay-select-cell"><input type="checkbox" aria-label="Select all payments on this page" :checked="pageSelection.checked" :indeterminate="pageSelection.partial" :disabled="loading || !rows.length || !!error || !!invalid" @change="selectEntries(rows,$event.target.checked)" /></th><th :aria-sort="sort === 'date' ? (sortDir === 'asc' ? 'ascending' : 'descending') : 'none'"><button @click="changeSort('date')">Payment <ArrowUpDown :size="13" /></button></th><th>Customer and listing</th><th>Payment method</th><th class="pay-number" :aria-sort="sort === 'amount' ? (sortDir === 'asc' ? 'ascending' : 'descending') : 'none'"><button @click="changeSort('amount')">{{platform?'Amount':'Customer payment'}} <ArrowUpDown :size="13" /></button></th><th v-if="!platform" class="pay-number">Your net earnings</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody><tr v-if="loading || invalid || error || !rows.length"><td :colspan="!platform || canBulk ? 7 : 6" class="pay-empty">{{ invalid || (loading ? 'Loading payments…' : error ? 'Payments could not be loaded.' : 'No payments match these filters.') }}</td></tr>
          <PaymentLedgerEntry v-for="p in (loading || invalid || error ? [] : rows)" :key="p.id" :payment="p" :provider="!platform" :can-refund="canRefund" :can-collect="canCollect" :selectable="canBulk" :checked="selectionState(p,selection).checked" :partial="selectionState(p,selection).partial" @select="selectEntries([p],$event)" @details="openDetails" @booking="viewBooking" />
        </tbody></table></div>
      <footer class="pay-pagination"><label>Rows<select v-model.number="perPage" @change="goTo(1)"><option :value="25">25</option><option :value="50">50</option><option :value="100">100</option></select></label><div><button class="btn" :disabled="loading || page <= 1" @click="goTo(page-1)">Previous</button><span>Page {{ page }} of {{ lastPage }}</span><button class="btn" :disabled="loading || page >= lastPage" @click="goTo(page+1)">Next</button></div></footer>
    </section>

    <PaymentBulkDialog v-if="bulkAction && canBulk" :rows="[...selection.values()]" :action="bulkAction" @close="bulkAction=''" @saved="bulkSaved" />
    <PaymentDetails v-if="selected && !bookingId" :key="selected.id" :payment="selected" :can-view-members="can(CAP.VIEW_SUBSCRIPTIONS)" :start-refund="refundRequested" :can-refund="canRefund" :can-collect-payment="canCollect" @close="closeDetails" @booking="viewBooking" @changed="load(true)" />
    <BookingDetailModal v-if="bookingId" :booking-id="bookingId" :collect-payment-id="collectId" :return-label="selected?'Back to payment':''" @close="options=>{bookingId=null;collectId=null;if(options?.navigating)selected=null}" @view-booking="bookingId=String($event);collectId=null" @updated="load" />
  </div>
</template>
