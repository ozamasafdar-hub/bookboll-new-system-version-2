<script setup>
import { computed, defineAsyncComponent, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter, onBeforeRouteLeave } from 'vue-router'
const route=useRoute(),router=useRouter()
const props = defineProps({ feeRegister:Boolean })
const registerPath = computed(() => props.feeRegister ? '/bookboll-fees' : '/payments')
import { Search, Download, SlidersHorizontal, RefreshCw, ArrowUpDown } from 'lucide-vue-next'
import { fetchPaymentsDashboard, fetchPaymentBulkSelection } from '../lib/payments.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP } from '../lib/permissions.js'
import { usePremium } from '../lib/premium.js'
import { downloadCSV } from '../lib/useExport.js'
import { pushToast } from '../lib/toast.js'
import PaymentLedgerEntry from '../components/PaymentLedgerEntry.vue'
const PaymentBulkDialog = defineAsyncComponent(() => import('../components/PaymentBulkDialog.vue'))
import { entryAllocations, selectionState, updateSelection } from '../lib/paymentBulk.js'
import { statusOptions, methodOptions, paymentSources, paymentPurpose, paymentTitle, labelFor, money, periodDates, filterError, queryFilters, legacyPaymentRows } from '../lib/paymentReport.js'
import MultiSelect from '../components/MultiSelect.vue'
import PaymentFilterControls from '../components/PaymentFilterControls.vue'
import { paymentFilterDefaults as defaults, appliedCriteria, filterChoices, reconcileFilterChoices, restoreRegisterFilters, selectQuickView, feeMethod, feeStatuses } from '../lib/paymentFilterControls.js'
const OfflineReceiptDetails = defineAsyncComponent(() => import('../components/OfflineReceiptDetails.vue'))
const PaymentDetails = defineAsyncComponent(() => import('../components/PaymentDetails.vue'))
const PaymentReleaseChecks = defineAsyncComponent(() => import('../components/PaymentReleaseChecks.vue'))
const BookingDetailModal = defineAsyncComponent(() => import('../components/BookingDetailModal.vue'))
import './payments.css'
import './payment-bulk.css'
import PaymentTotalsOverview from '../components/PaymentTotalsOverview.vue'
import { paymentViewScope, paymentEntryId, readPaymentView, writePaymentView, paymentRegisterLocation } from '../lib/paymentViewHistory.js'
import { supportSession } from '../lib/businessSupport.js'


const { currentUser, can } = useCurrentUser()
const { requirePremium } = usePremium()
const perspective = ref('')
const platform = computed(() => perspective.value ? perspective.value === 'platform' : ['super_admin', 'admin', 'country_admin', 'platform_staff','platform_viewer','data_room'].includes(currentUser.value?.role))
const canRefund = computed(() => can(CAP.REFUND_CREDIT))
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
function closeDetails(options={}){selected.value=null;if(route.query.payment&&!options.navigating){const q={...route.query};delete q.payment;delete q.share;router.replace({query:q})}}
function closeOfflineReceipt() {
  const query = {...route.query}
  delete query.member
  delete query.memberReceipt
  router.replace({query})
}
function openDetails(p, refund = false) {
  if (p.member_receipt_id) {
    const query = props.feeRegister ? {} : {...route.query}
    delete query.payment
    delete query.share
    router.push({path:'/payments',query:{...query,member:String(p.member_id),memberReceipt:String(p.member_receipt_id)}})
    return
  }
  if (props.feeRegister) {
    const linked = p.source_receipt_ids
    const id = linked?.length === 1 ? linked[0] : (p.source_payment_id || p.id)
    router.push({path:'/payments', query:{payment:String(id)}})
    return
  }
  refundRequested.value = refund
  selected.value = p
}

const filters = reactive(defaults())
const period = ref('all'), page = ref(1), perPage = ref(25), total = ref(0), sort = ref('date'), sortDir = ref('desc')
const allocationTotal = ref(0)
const rows = ref([]), summary = ref([]), options = ref({ currencies:[], venues:[], listings:[], programs:[], businesses:[] }), ready = ref(null), reviewCount = ref(0)
const feeSplitCount = ref(0), feeSplitStatuses = ref({})
const feeSplitStatusText = computed(() => Object.entries(feeSplitStatuses.value).map(([status,count]) => `${Number(count).toLocaleString()} ${labelFor(statusOptions,status).toLowerCase()}`).join(' · '))
const loading = ref(false), error = ref(''), exporting = ref(false), selected = ref(null), bookingId = ref(null), collectId = ref(null)
const invalid = computed(() => filterError(filters))
const lastPage = computed(() => Math.max(1, Math.ceil(total.value / perPage.value)))
const currencies = computed(() => (options.value.currencies || []).map(value => ({ value, label:value })))
const choices = computed(() => filterChoices(filters, options.value, platform.value, props.feeRegister))
const canResetFilters = computed(() => !!(filters.booking_id || filters.from_date || filters.to_date || appliedCriteria(filters, choices.value).length))
function changeFilter(key, value) {
  if (key === 'source') { setPurpose(value); return }
  filters[key] = value
  reconcileFilterChoices(filters, options.value, platform.value, key)
}
function removeFilter({ key, value }) {
  if (key === 'search' && route.query.search) {
    const next = { ...route.query }; delete next.search; router.replace({ query: next })
  }
  changeFilter(key, key === 'scope' ? 'all' : Array.isArray(filters[key]) ? filters[key].filter(item => item !== value) : '')
}
function applyQuickView(key) {
  selectQuickView(filters, key, props.feeRegister)
}
let timer, requestId = 0, mounted = false, restoring = false, entryId = null
function openAnalytics() {
  const destination = paymentRegisterLocation(historyScope.value, '/dashboard', {
    filters:JSON.parse(JSON.stringify(filters)), period:period.value, analyticsTab:'payments',
  })
  router.push({...destination,query:{tab:'payments'}})
}
const historyScope = computed(() => paymentViewScope(currentUser.value,supportSession()))
const query = () => ({ ...queryFilters(filters), report_version:2, presentation:props.feeRegister ? 'fees' : platform.value ? 'receipts' : 'payments', sort:sort.value, sort_dir:sortDir.value })
let reportAbort
async function load(refresh = false) {
  reportAbort?.abort()
  reportAbort = new AbortController()
  if (refresh === true) clearSelection()
  clearTimeout(timer)
  const id = ++requestId
  if (invalid.value) { loading.value = false; return }
  loading.value = true; error.value = ''
  try {
    const result = await fetchPaymentsDashboard({ ...query(), page:page.value, records_per_page:perPage.value, group_by:'stripe', ...(refresh === true ? { refresh:1 } : {}) }, {signal:reportAbort.signal})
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
    error.value = !e.message || e.message === 'Server Error' ? 'The payment report could not be loaded.' : e.message
    ready.value = null
    rows.value = []; summary.value = []; total.value = 0
  } finally { if (id === requestId) loading.value = false }
}
watch(filters, () => {
  if (restoring || !mounted) return
  clearSelection(); ++requestId; clearTimeout(timer); page.value = 1; loading.value = true; timer = setTimeout(load, 250)
}, { deep:true, flush:'sync' })
function setPeriod() { if (period.value !== 'custom') [filters.from_date, filters.to_date] = periodDates(period.value) }
function reset() {
 if(route.query.booking||route.query.search||route.query.source||route.query.collection){const q={...route.query};delete q.booking;delete q.ref;delete q.search;delete q.source;delete q.collection;router.replace({query:q})} period.value = 'all'; Object.assign(filters, defaults()) }
function setPurpose(values) {
  filters.source = values
  reconcileFilterChoices(filters, options.value, platform.value, 'source')
  const q = { ...route.query }
  if (values.length) q.source = values.join(',')
  else delete q.source
  router.replace({ query: q })
}
function applyRoutePurpose(value) {
  const values = String(value || '').split(',').filter(key => key === 'mixed' || paymentSources.some(option => option.value === key))
  if (values.join(',') !== filters.source.join(',')) {
    filters.source = values
    if (ready.value) reconcileFilterChoices(filters, options.value, platform.value, 'source')
  }
}
function goTo(next) { page.value = next; load() }
function changeSort(key) { sortDir.value = sort.value === key && sortDir.value === 'desc' ? 'asc' : 'desc'; sort.value = key; page.value = 1; load() }
const canCollect = p => p.can_collect && can(CAP.ACCEPT_PAYMENTS) && p.recipient_kind === (platform.value ? 'bookboll' : 'provider')
function viewBooking(p, collect = false) { collectId.value = collect ? String(p.source_payment_id || p.id) : null; bookingId.value = String(p.booking_id) }
async function exportRows(detail = 'payments') {
  if (!can(CAP.EXPORT_PAYMENTS) || (!platform.value && !requirePremium('exports'))) return
  exporting.value = true
  const exportAllocations = platform.value && (props.feeRegister || detail === 'allocations')
  const snapshot = { ...query(), group_by:exportAllocations ? 'allocation' : 'stripe' }, collected = [], ids = new Set()
  try {
    let expected
    for (let n = 1; ; n++) {
      const response = await fetchPaymentsDashboard({ ...snapshot, reward_export:1, page:n, records_per_page:250 })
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
    const safe = value => typeof value === 'string' && /^[=+\-@\t\r]/.test(value) ? "'" + value : value
    const allocationColumns = [['display_reference','Payment reference'],['id','Allocation record'],['source_payment_id','Original payment record'],['allocation_id','Saved internal allocation'],['checkout_reference','Checkout'],['checkout_payment_reference','Checkout payment'],['payment_id','Original allocation reference'],['booking_ref','Booking'],['payment_date','Payment date'],['customer_name','Customer'],['venue_name','Venue'],['recipient_label','Recipient'],['category','Allocation'],['channel','Sales channel'],['created_by_name','Booking created by'],['method','Method'],['currency','Currency'],['amount','Amount'],['status','Status'],['fee_rate','Recorded percentage %'],['fee_type','Fee rule'],['fee_source','Fee source'],['review_reason','Review note']]
    const statementColumns = [['display_reference','Payment reference'],['payment_date','Payment date'],['customer_name','Customer'],['venue_name','Venue'],['method','Payment method'],['currency','Currency'],['amount','Amount'],['bookboll_net_amount','Bookboll net earnings'],['bookboll_pending_amount','Bookboll pending earnings'],['status','Status'],['allocation_detail','Matching allocations'],['booking_refs','Bookings'],['partial','Part of payment']]
    const columns = exportAllocations ? allocationColumns : platform.value ? statementColumns : [['display_reference','Payment reference'],['payment_id','Internal payment reference'],['payment_date','Payment date'],['customer_name','Customer'],['venue_name','Venue'],['title','Payment'],['method','Method'],['currency','Currency'],['amount','Customer payment'],['fee_amount','Bookboll fee'],['processing_amount','Confirmed gateway fee'],['processing_pending','Gateway fees awaiting confirmation'],['net_amount','Your net earnings'],['pending_amount','Your amount to collect'],['status','Status']]
    columns.splice(1, 0, ['purpose_label','Payment for'], ['origin_label','Payment origin'], ['collection_label','Collection'], ['refund_origin_label','Refund origin'], ['listing_name','Listing'], ['membership_name','Membership'], ['member_id','Member ID'], ['context_label','Payment description'])
    const saleFields = {reference:'Discounted sale reference', original:'Original price', promo:'Promotion',discount:'Provider rewards',added_tax:'Added tax',net:'Discounted total',credit:'Wallet contribution',card:'Card contribution',offline:'Offline contribution',returned:'Returned on sale'}
    columns.push(...Object.entries(saleFields).map(([key,label])=>['sale_'+key,label+' (per sale)']))
    if (!props.feeRegister) columns.push(['tax_base','Excluding tax'],['tax_collected','Provider tax collected'],['tax_returned','Provider tax refunded'],['tax_net','Net provider tax'])
    const exportData = collected.map(row => {
      const parts = row.allocations?.length ? row.allocations : entryAllocations(row)
      const labels = (key, options) => [...new Set(parts.map(p => p[key]).filter(Boolean))].map(value => labelFor(options, value)).join(' / ')
      const sales = [...new Map([row,row.anchor,...parts,...(row.bookings||[]).flatMap(b=>b.allocations||[])]
        .flatMap(p=>p?.sale_contributions||[]).map(s=>[s.reference,s])).values()]
      const contributions = Object.fromEntries(Object.keys(saleFields).map(key=>['sale_'+key,sales.map(s=>key==='reference'?s.reference:s.currency+' '+((s[key] || 0)/s.factor).toFixed(Math.log10(s.factor))).join(' / ')]))
      const taxes = [...new Map([row,row.anchor,...parts,...(row.bookings||[]).flatMap(b=>b.allocations||[])]
        .filter(p=>p?.tax && ['paid','refunded'].includes(p.status)).map(p=>[p.source_payment_id ?? p.id,p.tax])).values()]
      const totalTax = fn => taxes.length ? (taxes.reduce((sum,t)=>sum+fn(t),0)/taxes[0].factor).toFixed(Math.log10(taxes[0].factor)) : ''
      return { ...row, ...contributions, tax_base: totalTax(t=>t.net_minor), tax_collected: totalTax(t=>t.tax_minor),
        tax_returned: totalTax(t=>t.returned_minor), tax_net: totalTax(t=>t.tax_minor-t.returned_minor), method:row.fee_method === feeMethod.value ? feeMethod.label : labelFor(methodOptions,row.method),
        status:row.fee_status ? labelFor([...statusOptions,...feeStatuses],row.fee_status) : row.status, purpose_label: paymentPurpose(row), context_label: paymentTitle(row),
        collection_label: labels('collection_kind', choices.value.collection_kind), origin_label: labels('sales_origin', choices.value.sales_origin),
        refund_origin_label: labels('refund_for', choices.value.refund_for),
        allocation_detail: parts.map(r => [paymentTitle(r), money(r.amount, r.currency)].join(' · ')).join(' / '),
        booking_refs: row.bookings?.map(b => b.reference).filter(Boolean).join(' / ') || row.booking_ref,
      }
    })
    downloadCSV(exportData, columns.map(([key,label]) => ({ label, fn:r => safe(r[key]) })), props.feeRegister ? 'bookboll_fees' : exportAllocations ? 'payment_allocations' : platform.value ? 'payments' : 'your_payments')
  } catch (e) { pushToast(e.message, 'error') }
  finally { exporting.value = false }
}
const offlineReceipt = computed(() => !props.feeRegister && /^\d+$/.test(String(route.query.member || '')) && /^\d+$/.test(String(route.query.memberReceipt || '')))
function applyDetailLink() {
  bookingId.value=null; collectId.value=null; selected.value=null
  if (/^\d+$/.test(String(route.query.payment || ''))) openDetails({id:String(route.query.payment),original:true,providerShare:route.query.share==='provider'})
}
function applyDeepFilters(previous) {
  if (!previous || route.query.booking !== previous.booking) {
    filters.booking_id = /^\d+$/.test(String(route.query.booking || '')) ? String(route.query.booking) : ''
  }
  if (!previous || route.query.search !== previous.search) filters.search = String(route.query.search || '').slice(0,150)
  if (!previous || route.query.source !== previous.source) applyRoutePurpose(route.query.source)
  if (!props.feeRegister && (!previous || route.query.collection !== previous.collection)) filters.collection_kind = route.query.collection === 'direct' ? ['direct'] : []
}
function rememberView() {
  if (!mounted || restoring || route.path !== registerPath.value) return
  entryId = writePaymentView(historyScope.value, route.fullPath, {
    filters, period:period.value, sort:sort.value, sortDir:sortDir.value, perPage:perPage.value,
  }, window.history)
}
function enterView() {
  restoring = true
  clearSelection(); clearTimeout(timer); ++requestId
  const saved = readPaymentView(historyScope.value, route.fullPath, window.history)
  const clean = defaults()
  if (saved) {
    for (const key of Object.keys(clean)) {
      const value = saved.filters?.[key]
      if (Array.isArray(clean[key]) ? Array.isArray(value) : typeof value === 'string') clean[key] = value
    }
  }
  restoreRegisterFilters(clean, props.feeRegister)
  Object.assign(filters,clean)
  period.value = saved?.period || 'all'
  if (saved && period.value !== 'custom') [filters.from_date, filters.to_date] = periodDates(period.value)
  if (!saved) applyDeepFilters()
  perPage.value = [25,50,100].includes(saved?.perPage) ? saved.perPage : 25
  sort.value = saved?.sort === 'amount' ? 'amount' : 'date'
  sortDir.value = saved?.sortDir === 'asc' ? 'asc' : 'desc'
  page.value = 1
  applyDetailLink()
  restoring = false
  rememberView(); load()
}
watch([filters, period, sort, sortDir, perPage], rememberView, {deep:true})
watch(() => route.query, (next, previous) => {
  if (!mounted || route.path !== registerPath.value) return
  if (paymentEntryId(window.history) !== entryId) { enterView(); return }
  applyDeepFilters(previous)
  if (next.payment !== previous.payment || next.share !== previous.share) applyDetailLink()
  rememberView()
})
watch(historyScope, () => {
  if (!mounted || route.path !== registerPath.value) return
  perspective.value=''; ready.value=null; rows.value=[]; summary.value=[]; options.value={}
  enterView()
}, {flush:'sync'})
onMounted(() => { mounted=true; enterView() })
onBeforeRouteLeave(() => { rememberView() })
onBeforeUnmount(() => { mounted=false; ++requestId; reportAbort?.abort(); clearTimeout(timer) })
</script>

<template>
  <div class="page payments-page">
    <header class="page-header">
      <div><h1>{{ feeRegister ? 'Bookboll fees' : 'Transactions' }}</h1><p>{{ feeRegister ? 'Platform fees earned on bookings and memberships, including offline collections.' : platform ? 'Customer payments across Bookboll and provider businesses.' : 'Your payments, net earnings and amounts still to collect.' }}</p></div>
      <div class="pay-actions"><button class="btn" :disabled="loading" @click="load(true)"><RefreshCw :size="15" /> Refresh</button><button v-if="can(CAP.EXPORT_PAYMENTS)" class="btn" :disabled="exporting || !ready || loading || !!invalid" @click="exportRows()"><Download :size="15" /> {{ exporting ? 'Exporting…' : 'Export CSV' }}</button><button v-if="platform && !feeRegister && can(CAP.EXPORT_PAYMENTS)" class="btn" :disabled="exporting || !ready || loading || !!invalid" @click="exportRows('allocations')">Export allocations</button></div>
    </header>

    <OfflineReceiptDetails v-if="offlineReceipt" :member-id="String(route.query.member)" :receipt-id="String(route.query.memberReceipt)"  :can-review="platform && ['admin','super_admin'].includes(currentUser?.role) && !supportSession()" @saved="load(true)" @close="closeOfflineReceipt"/>
    <PaymentReleaseChecks v-if="canRefund && platform && route.query.diagnostics==='payments'" />

    <section class="pay-period" aria-label="Payment reporting period">
      <label>Reporting period<select v-model="period" @change="setPeriod"><option value="all">All time</option><option value="today">Today</option><option value="7">Last 7 days</option><option value="30">Last 30 days</option><option value="month">This month</option><option value="last_month">Last month</option><option value="year">This year</option><option value="last_year">Last year</option><option value="custom">Custom dates</option></select></label>
      <div class="pay-filter"><span>Currency</span><MultiSelect v-model="filters.currency" :options="currencies" placeholder="All currencies" /></div>
      <template v-if="period === 'custom'"><label>From<input v-model="filters.from_date" type="date" /></label><label>To<input v-model="filters.to_date" type="date" :min="filters.from_date || undefined" /></label></template>

    </section>
    <p v-if="invalid" class="pay-notice pay-error" role="alert">{{ invalid }}</p>
    <p v-if="error" class="pay-notice pay-error" role="alert">{{ error }} <button class="pay-link" @click="load">Try again</button></p>
    <p v-if="ready === false && !error" class="pay-notice">Payment records are available. Earnings totals will appear after the updated payment report is deployed; the existing totals do not reliably separate fees from provider money.</p>
    <p v-if="ready && reviewCount && !loading && !error" class="pay-notice">{{ reviewCount.toLocaleString() }} payment records need a financial review. They are excluded from earnings until resolved. <button class="pay-link" @click="changeFilter('scope','review')">Review records</button></p>
    <p v-if="platform && ready && feeSplitCount && !loading && !error" class="pay-notice"><b>{{ feeSplitCount.toLocaleString() }} Bookboll records have a missing historical fee split.</b> Total Sales includes the collected amount. Bookboll Fees and Your Revenue are provisional until the split is verified. {{ feeSplitStatusText }}. Cancelled amounts do not count as received or pending. <button class="pay-link" @click="changeFilter('scope','fee_split')">View missing splits</button></p>

    <PaymentTotalsOverview v-if="!feeRegister" :platform="platform" :summary="summary" :loading="loading" :available="ready === true && !error && !invalid" analytics-link @analytics="openAnalytics" />

    <section class="pay-ledger" aria-labelledby="ledger-heading" :aria-busy="loading">
      <div class="pay-ledger-heading"><div><h2 id="ledger-heading" tabindex="-1">{{ feeRegister ? 'Fee transactions' : 'Payment records' }}</h2></div><span v-if="!loading && !invalid && !error && ready !== null">{{ total.toLocaleString() }} {{ feeRegister ? (total === 1 ? 'fee' : 'fees') : (total === 1 ? 'payment' : 'payments') }}</span></div>
      <PaymentFilterControls :fee-register="feeRegister" :filters="filters" :choices="choices" :platform="platform" :ready="!!ready" :can-reset="canResetFilters"
        @change="changeFilter" @remove="removeFilter" @quick="applyQuickView" @reset="reset" />
      <p v-if="filters.booking_id" class="pay-booking-filter">Payments for booking {{ route.query.ref || '#'+filters.booking_id }} <button class="pay-link" @click="reset">Show all payments</button></p>
      <div v-if="canBulk && selection.size" class="pay-bulk-bar"><div><b>{{ allFiltered ? 'All filtered transactions selected · ' + selection.size.toLocaleString() + ' allocations' : selection.size ? selection.size.toLocaleString() + ' allocations selected' : 'Select payments to make changes' }}</b><small>Superadmin only · selection stays across pages and clears when filters change.</small><button v-if="total && !allFiltered" class="pay-link pay-select-all" :disabled="loading || selectingAll || !!error || !!invalid" @click="selectAllFiltered">{{ selectingAll ? 'Selecting all matches…' : `Select all ${total.toLocaleString()} filtered transactions` }}</button></div><div class="pay-actions"><button class="btn" :disabled="!selection.size || loading || selectingAll" @click="bulkAction='mark_paid'">Mark pending as paid</button><button class="btn" :disabled="!selection.size || loading || selectingAll" @click="bulkAction='reassign'">Change allocation / recipient</button><button v-if="selection.size" class="pay-link" @click="clearSelection">Clear selection</button></div></div>
      <div class="pay-table-wrap"><table class="pay-table"><thead><tr><th v-if="canBulk" class="pay-select-cell"><input type="checkbox" aria-label="Select all payments on this page" :checked="pageSelection.checked" :indeterminate="pageSelection.partial" :disabled="loading || !rows.length || !!error || !!invalid" @change="selectEntries(rows,$event.target.checked)" /></th><th :aria-sort="sort === 'date' ? (sortDir === 'asc' ? 'ascending' : 'descending') : 'none'"><button @click="changeSort('date')">{{feeRegister?'Fee transaction':'Payment'}} <ArrowUpDown :size="13" /></button></th><th>Customer and listing</th><th>{{feeRegister?'Fee method':'Payment method'}}</th><th class="pay-number" :aria-sort="sort === 'amount' ? (sortDir === 'asc' ? 'ascending' : 'descending') : 'none'"><button @click="changeSort('amount')">{{feeRegister?'Fee amount':'Customer payment'}} <ArrowUpDown :size="13" /></button></th><th v-if="!platform || !feeRegister" class="pay-number">{{platform?'Bookboll net earnings':'Your net earnings'}}</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody><tr v-if="loading || invalid || error || !rows.length"><td :colspan="6 + (canBulk?1:0) + (!platform || !feeRegister?1:0)" class="pay-empty">{{ invalid || (loading ? 'Loading payments…' : error ? 'Payments could not be loaded.' : 'No payments match these filters.') }}</td></tr>
          <PaymentLedgerEntry v-for="p in (loading || invalid || error ? [] : rows)" :key="p.id" :payment="p" :fee-register="feeRegister" :provider="!platform" :can-refund="canRefund" :can-collect="canCollect" :selectable="canBulk" :checked="selectionState(p,selection).checked" :partial="selectionState(p,selection).partial" @select="selectEntries([p],$event)" @details="openDetails" @booking="viewBooking" />
        </tbody></table></div>
      <footer v-if="!error && !invalid" class="pay-pagination"><label>Rows<select v-model.number="perPage" @change="goTo(1)"><option :value="25">25</option><option :value="50">50</option><option :value="100">100</option></select></label><div><button class="btn" :disabled="loading || page <= 1" @click="goTo(page-1)">Previous</button><span>Page {{ page }} of {{ lastPage }}</span><button class="btn" :disabled="loading || page >= lastPage" @click="goTo(page+1)">Next</button></div></footer>
    </section>

    <PaymentBulkDialog v-if="bulkAction && canBulk" :rows="[...selection.values()]" :action="bulkAction" @close="bulkAction=''" @saved="bulkSaved" />
    <PaymentDetails v-if="selected && !bookingId" :key="[selected.id,!!selected.providerShare].join('/')" :payment="selected" :can-view-members="can(CAP.VIEW_SUBSCRIPTIONS)" :start-refund="refundRequested" :can-refund="canRefund" :can-collect-payment="canCollect" @close="closeDetails" @booking="viewBooking" @changed="load(true)" />
    <BookingDetailModal v-if="bookingId" :booking-id="bookingId" :collect-payment-id="collectId" :return-label="selected?'Back to payment':''" @close="options=>{bookingId=null;collectId=null;if(options?.navigating)selected=null}" @view-booking="bookingId=String($event);collectId=null" @updated="load" />
  </div>
</template>

<style scoped>.pay-register-tabs{display:flex;gap:16px;border-bottom:1px solid var(--border);margin-bottom:16px}.pay-register-tabs a{padding:10px 2px;color:var(--text-secondary);font-size:13px;text-decoration:none}.pay-register-tabs a[aria-current]{border-bottom:2px solid var(--primary);color:var(--primary);font-weight:600}</style>
