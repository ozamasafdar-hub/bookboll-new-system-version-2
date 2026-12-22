<script setup>
import ReportDrawer from '../components/ReportDrawer.vue'
import { reportFilters } from '../lib/reportExport.js'
import AdminAppDownloadButton from '../components/AdminAppDownloadButton.vue'
import { ref, onMounted, onBeforeUnmount, computed, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import BookingOutcomes from '../components/BookingOutcomes.vue'
import CustomerServices from '../components/CustomerServices.vue'
import BookingComparison from '../components/BookingComparison.vue'
import BookingActivitySummary from '../components/BookingActivitySummary.vue'
import BookingActivityCharts from '../components/BookingActivityCharts.vue'
import { periods, periodDates, purposes, dateError, statusLabel, activityChannelLabel, bookingPaymentLabel, bookingReservationLabel, bookingDeadlineLabel } from '../lib/bookingActivity.js'
import { money } from '../lib/paymentReport.js'
import { bookingRefLabel } from '../lib/bookingRef.js'
import {
  fetchBookingsDashboard, cancelDashboardBooking, firstError,
} from '../lib/bookings.js'
import { pushToast } from '../lib/toast.js'
import { Search, Plus, Download, Eye, Pencil, X, TriangleAlert as AlertTriangle, SlidersHorizontal, ChevronUp, ChevronDown, ChevronsUpDown, ChevronLeft, ChevronRight, FileDown, ListFilter as Filter, RotateCcw, BookOpen, Loader, History, CalendarDays, CircleCheck, CircleX, CircleDashed, Clock3, Undo2, Ban, CircleMinus, CircleDot } from 'lucide-vue-next'
import EmptyState from '../components/EmptyState.vue'
import { openCustomer } from '../lib/customerModal.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { useJurisdiction } from '../lib/jurisdiction.js'
import { usePremium } from '../lib/premium.js'
import { CAP } from '../lib/permissions.js'
import { kindOptions, channelOptions, matchKind, matchChannel, kindLabel, channelLabel } from '../lib/bookingMeta.js'
import BookingDetailModal from '../components/BookingDetailModal.vue'
import NewBookingDrawer from '../components/NewBookingDrawer.vue'
import BookingFilterPanel from '../components/BookingFilterPanel.vue'
import OperationsBanner from '../components/OperationsBanner.vue'
import { appliedRules, bookingRanges, operators, paymentTone, readRules, ruleError } from '../lib/bookingFilters.js'
import FilterBar from '../components/FilterBar.vue'
import { idIn } from '../lib/geoFilter.js'
import PaginationBar from '../components/PaginationBar.vue'
import { fmt12, fmtRange12 } from '../lib/slots.js'

const { role, can, isSuperAdmin, isCountryAdmin, currentOwnerUserId, scopeLocations, scopeListings, assignedListingIds } = useCurrentUser()
const props=defineProps({customerAnalytics:Boolean,analytics:{type:Boolean,default:false},initialDates:Object})
const route=useRoute(), router=useRouter()
const activity=ref(null), loadError=ref(''), period=ref('all'), dateBasis=ref('booking')
const activityError = ref('')
const filterPurpose=ref([]), filterBusiness=ref([]), businessOptions=ref([])
const rules=ref([]), filterGroups=ref({}), invalidLink=ref(false)
const filterTab=ref(props.analytics ? 'booking' : 'dates'), recordPeriod=ref('all')
const fieldFilters=computed(() => {
  const applied=appliedRules(rules.value)
  return applied.length ? JSON.stringify(applied) : ''
})
const invalidDates=computed(()=>invalidLink.value ? 'Invalid report filter. Clear filters to continue.' : ruleError(rules.value) || dateError(filterDateFrom.value,filterDateTo.value) || dateError(filterCreatedFrom.value,filterCreatedTo.value))
function setPeriod() { if(period.value !== 'custom') [filterDateFrom.value,filterDateTo.value]=periodDates(period.value) }
function openRecords() {
  const params=queryParams(), query={}
  for(const [key,value] of Object.entries(params)) if(value && !['page','per_page','with_activity','activity_summary','analytics_only','with_directory_count'].includes(key)) query[key]=Array.isArray(value) ? value.join(',') : value
  router.push({path:'/bookings',query})
}
const canExport = computed(() => can(CAP.EXPORT_BOOKINGS))
const { isPremium, requirePremium } = usePremium()   // exports are a Premium feature for providers
const isPlatformAdmin = computed(() => isSuperAdmin.value || isCountryAdmin.value || role.value === 'platform_staff')

// Locations the current user may see. Platform roles: null for super admin (no
// restriction), the jurisdiction's venues for country_admin / platform_staff.
// Providers: locations they own, narrowed to the user's assigned scope
// (Managers/Staff may be pinned to specific venues).
const ownedLocationIds = computed(() => {
  if (isPlatformAdmin.value) return allowedLocationIds.value
  const owned = locations.value.filter(l => l.owner_user_id === currentOwnerUserId.value)
  return new Set(scopeLocations(owned).map(l => l.id))
})
// Scoped option lists for the filter dropdowns
// The API already applies business, jurisdiction and listing access, including ownerless businesses.
const scopedLocations = computed(() => locations.value.filter(v=>!filterBusiness.value.length || filterBusiness.value.includes(v.operator_type === 'bookboll' ? 'bookboll' : String(v.business_id))))
const scopedListings = computed(() => listings.value)
// Visible listing ids — used to scope bookings when the user is pinned to listings.
const scopedListingIdSet = computed(() => new Set(scopedListings.value.map(l => l.id)))

// ── Master data ───────────────────────────────────────────────────────────────
const bookings  = ref([])
const listings  = ref([])
const locations = ref([])
const countries = ref([])
const cities    = ref([])
const loading   = ref(true)
// Server-driven pagination: the page holds one page of rows plus the totals the
// server reports, instead of every row and a client-side slice.
const page      = ref(1)
const perPage   = ref(25)
const total     = ref(0)
const lastPage  = ref(1)
// Currencies present across the caller's WHOLE scope, not just this page — a
// per-page list would change as you page through.
const currencyOpts = ref([])
// Country / city ids present across the caller's whole scope (server-provided), so
// the geo dropdowns stay stable while paging instead of shrinking to one page.
const countryOpts  = ref([])
const cityOpts     = ref([])

// Platform jurisdiction (country_admin / platform_staff only see their countries' venues)
const { allowedLocationIds, scopeCountries, scopeCities } = useJurisdiction({ locations, cities })
// Filter dropdown options honour the jurisdiction too (a country admin's
// filters must not advertise other countries).
const jCountries = computed(() => scopeCountries(countries.value))
const jCities = computed(() => scopeCities(cities.value))
// Geo options offered in the FilterBar derive from the bookings THIS viewer can
// see — a single-country provider gets just their country, not the whole platform
// list. Falls back to the jurisdiction lists while data loads.
const fbCountries = computed(() => {
  const used = new Set([...countryOpts.value,...locations.value.map(l=>l.country_id)].filter(Boolean).map(String))
  const rows = jCountries.value.filter(c => used.has(String(c.id)))
  return rows
})
const fbCities = computed(() => {
  const used = new Set(cityOpts.value.map(String))
  const rows = jCities.value.filter(c => used.has(String(c.id)))
  return rows.length ? rows : jCities.value
})

// ── Search & filters ──────────────────────────────────────────────────────────
const search          = ref('')
const customerFilter = ref(/^\d+$/.test(String(route.query.customer_id||'')) ? String(route.query.customer_id) : '')
watch(()=>route.query.customer_id,id=>{ resetFilters({keepCustomer:true});customerFilter.value=/^\d+$/.test(String(id||''))?String(id):''; viewingId.value=null })
function clearCustomer(){customerFilter.value='';const q={...route.query};delete q.customer_id;delete q.customer;router.replace({query:q})}
const showFilters     = ref(false)
const filterStatus    = ref([])
const filterPayment   = ref([])
const filterKind      = ref([])   // venue booking vs event/game seat (this table excludes membership blocks)
const filterChannel   = ref([])   // marketplace / provider site / admin manual
const filterListing   = ref([])
const filterVenue     = ref([])
const filterCountry   = ref([])
const filterCity      = ref([])
const filterDateFrom  = ref(props.initialDates?.from || '')
const filterDateTo    = ref(props.initialDates?.to || '')
const filterCreatedFrom = ref('')
const filterCreatedTo   = ref('')

// Listing options cascade with the Venue picks (and stale picks are pruned) so a
// contradictory venue+listing pair can never silently return zero rows.
const cascadedListingOptions = computed(() => scopedListings.value
  .filter(l=>scopedLocations.value.some(v=>v.id===l.location_id))
  .filter(l => !filterVenue.value.length || filterVenue.value.includes(String(l.location_id)))
  .map(l => ({ value: String(l.id), label: l.name })))
const comparisonVenues = computed(() => scopedLocations.value.filter(v =>
  (!filterCountry.value.length || filterCountry.value.includes(v.country_id)) &&
  (!filterCity.value.length || filterCity.value.includes(v.city_id)) &&
  (!filterVenue.value.length || filterVenue.value.includes(v.id)) &&
  (!filterListing.value.length || scopedListings.value.some(l => l.location_id === v.id && filterListing.value.includes(l.id)))
))
const comparisonListings = computed(() => {
  const venueIds = new Set(comparisonVenues.value.map(v => v.id))
  return scopedListings.value.filter(l => venueIds.has(l.location_id) && (!filterListing.value.length || filterListing.value.includes(l.id)))
})
watch(filterVenue, () => {
  if (!locations.value.length) return // Keep deep-linked filters until lookup options arrive.
  if (!filterListing.value.length) return
  const ok = new Set(cascadedListingOptions.value.map(o => o.value))
  filterListing.value = filterListing.value.filter(id => ok.has(id))
})
watch(filterBusiness,()=>{
  if (!locations.value.length) return
  const allowed=new Set(scopedLocations.value.map(v=>String(v.id)))
  filterVenue.value=filterVenue.value.filter(id=>allowed.has(id))
  filterListing.value=filterListing.value.filter(id=>listings.value.some(l=>String(l.id)===String(id) && allowed.has(String(l.location_id))))
})

// Currency + payment-method filters (currency only shown to multi-currency viewers)
const filterMethod   = ref([])
const filterCurrency = ref([])
// The server resolves currency from the venue (override → city → country) and puts
// it on the row, so the page no longer needs the venue/city/country lists to show it.
const currencyOf = (b) => b?.currency || ''
const currencyOptions = computed(() => currencyOpts.value)
// These are the values bookings.payment_method actually stores. The list inherited
// from the Supabase build used a different vocabulary ('online', 'cash', 'card'…),
// so every option in this filter matched zero rows — it looked like a working filter
// that simply never found anything.
const METHOD_OPTIONS = [
  { value: 'online_payment',               label: 'Online' },
  { value: 'deposit_remaining_on_arrival', label: 'Deposit, rest on arrival' },
  { value: 'cash_on_arrival',              label: 'Cash on arrival' },
  { value: 'paid_cash',                    label: 'Paid — cash' },
  { value: 'paid_credit_card',             label: 'Paid — card' },
  { value: 'paid_cheque',                  label: 'Paid — cheque' },
  { value: 'paid_wire_transfer',           label: 'Paid — wire transfer' },
  { value: 'payment_skipped',              label: 'Skipped' },
]

// ── Sorting ───────────────────────────────────────────────────────────────────
const sortCol = ref('created_at')
const sortDir = ref('desc')
const recordView = ref('latest')
function selectRecordView(view) {
  recordView.value = view
  sortCol.value = view === 'upcoming' ? 'booking_date' : 'created_at'
  sortDir.value = view === 'upcoming' ? 'asc' : 'desc'
}

function toggleSort(col) {
  if (sortCol.value === col) {
    sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc'
  } else {
    sortCol.value = col
    sortDir.value = 'asc'
  }
  page.value = 1
}

// ── Pagination ────────────────────────────────────────────────────────────────
// (page/perPage are wired up after `filtered` is defined below)

// ── Modals ────────────────────────────────────────────────────────────────────
const showNewBooking = ref(false)
const viewingId      = ref(/^\d+$/.test(String(route.query.booking||''))?String(route.query.booking):null)
watch(()=>route.query.booking,id=>{if(/^\d+$/.test(String(id||'')))viewingId.value=String(id)})
const editingId      = ref(null)

// ── Export modal ──────────────────────────────────────────────────────────────
const showExportModal = ref(false)

// ── Cancel flow ───────────────────────────────────────────────────────────────
const cancelTarget      = ref(null)
const showCancelChoice  = ref(false)
const showCancelConfirm = ref(false)
const cancellingAll     = ref(false)
const cancelling        = ref(false)

// ── Load ──────────────────────────────────────────────────────────────────────
// Filtering, sorting and paging happen on the SERVER. The page sends its filter
// state and receives one page of rows, already carrying the customer/listing/venue
// names, currency and geography it displays — so no lookup list is needed to render
// a row, which is what used to make the 15k customer payload necessary.
function queryParams() {
  return {
    with_activity:1,
    field_filters:fieldFilters.value,
    activity_summary:props.analytics ? undefined : 1,
    with_directory_count:props.customerAnalytics ? 1 : undefined,
    analytics_only:props.analytics ? 1 : undefined,
    purpose:filterPurpose.value,
    business_id:filterBusiness.value,
    date_basis:dateBasis.value,
    record_view:recordView.value,
    page: page.value,
    per_page: perPage.value,
    search: search.value.trim(),
    customer_id: customerFilter.value || undefined,
    status: filterStatus.value,
    payment_status: filterPayment.value,
    payment_method: filterMethod.value,
    currency: filterCurrency.value,
    kind: filterKind.value,
    channel: filterChannel.value,
    listing_id: filterListing.value,
    venue_id: filterVenue.value,
    country_id: filterCountry.value,
    city_id: filterCity.value,
    date_from: filterDateFrom.value,
    date_to: filterDateTo.value,
    created_from: filterCreatedFrom.value,
    created_to: filterCreatedTo.value,
    sort: sortCol.value,
    sort_dir: sortDir.value,
  }
}

// The detail modal reports changes it makes (payment collected, edit saved).
// Patch the row at once so the list never shows a stale status, and keep the
// list-only fields the row carries that the modal's booking does not.
let detailDirty = false
function onBookingUpdated(fresh) {
  if (!fresh?.id) return
  detailDirty = true
  const i = bookings.value.findIndex(b => String(b.id) === String(fresh.id))
  if (i !== -1) bookings.value[i] = { ...bookings.value[i], ...fresh }
}
// On close, reload only if something changed — an active status filter may
// no longer match the booking, and the server knows that better than we do.
function closeView(options = {}) {
  viewingId.value = null
  if(route.query.booking&&!options.navigating){const q={...route.query};delete q.booking;router.replace({query:q})}
  if (detailDirty) { detailDirty = false; load() }
}

let loadSeq = 0, loadAbort
async function load() {
  loadAbort?.abort()
  loadAbort = new AbortController()
  clearTimeout(searchTimer)
  if(invalidDates.value) { ++loadSeq; loading.value=false; activity.value=null; bookings.value=[]; return }
  loading.value = true
  loadError.value=''
  activityError.value=''
  // Filters change fast (typing, clicking chips); only the newest response may win,
  // or a slow earlier request can overwrite a newer one.
  const seq = ++loadSeq
  const res = await fetchBookingsDashboard(queryParams(), {signal:loadAbort.signal})
  if (seq !== loadSeq) return
  if (!res.success) {
    loadError.value=firstError(res,'Could not load bookings.')
    activity.value=null; bookings.value=[]; total.value=0
    loading.value = false
    return
  }
  const d = res.data || {}
  filterGroups.value = d.filter_groups || {}
  activity.value=d.activity
  activityError.value = res.activityError || ''
  businessOptions.value=d.business_options || []
  bookings.value  = d.bookings || []
  total.value     = d.pagination?.total ?? bookings.value.length
  lastPage.value  = d.pagination?.last_page ?? 1
  listings.value  = d.listings || []
  locations.value = d.locations || []
  countries.value = d.countries || []
  cities.value    = d.cities || []
  currencyOpts.value = d.currency_options || []
  countryOpts.value  = d.country_options || []
  cityOpts.value     = d.city_options || []
  loading.value   = false
}

// Country/city lookup for a booking via its location
// The server resolves these from the booking's venue and puts them on the row.
function countryOfBooking(bk) { return bk?.country_id || null }
function cityOfBooking(bk)    { return bk?.city_id || null }

onMounted(()=>{
  if(route.query.record_view==='upcoming') selectRecordView('upcoming')
  const parsed = readRules(route.query.field_filters)
  invalidLink.value = parsed === null
  rules.value = parsed || []
  for(const [key,target] of Object.entries(selections)) if(route.query[key]) target.value=String(route.query[key]).split(',').filter(Boolean)
  for(const [key,target] of Object.entries({search,date_from:filterDateFrom,date_to:filterDateTo,created_from:filterCreatedFrom,created_to:filterCreatedTo,date_basis:dateBasis})) if(route.query[key]) target.value=String(route.query[key])
  if (!props.analytics && dateBasis.value === 'created') {
    const dates = bookingRanges(filterDateFrom.value,filterDateTo.value,filterCreatedFrom.value,filterCreatedTo.value,dateBasis.value)
    ;[filterDateFrom.value,filterDateTo.value,filterCreatedFrom.value,filterCreatedTo.value] = dates
    dateBasis.value = 'booking'
  }
  if(filterDateFrom.value || filterDateTo.value) period.value='custom'
  if(filterCreatedFrom.value || filterCreatedTo.value) recordPeriod.value='custom'
  load()
})
onBeforeUnmount(()=>{ ++loadSeq; loadAbort?.abort(); clearTimeout(searchTimer) })

// ── Lookups ───────────────────────────────────────────────────────────────────
// Names ride on the row itself now (the server joins them), so these take the
// booking rather than an id — no lookup list required to render a cell.
const customerName = (b) => b?.customer_name || 'Walk-in / customer not recorded'
const listingName  = (b) => b?.listing_name  || '—'
const locationName = (b) => b?.location_name || '—'

// With server-side filtering an empty table can mean "nothing matched" or "nothing
// exists"; only the filter state can tell them apart.
const isFiltering = computed(() => activeFilterCount.value > 0 || search.value.trim() !== '')

const selections = {
  status:filterStatus, payment_status:filterPayment, payment_method:filterMethod, currency:filterCurrency,
  kind:filterKind, channel:filterChannel, listing_id:filterListing, venue_id:filterVenue,
  country_id:filterCountry, city_id:filterCity, purpose:filterPurpose, business_id:filterBusiness,
}
const field = (key, name, options, placeholder) => ({ key, name, value:selections[key].value, options, placeholder })
const byId = rows => rows.map(row => ({value:String(row.id), label:row.name}))
const options = values => Object.entries(values).map(([value,label]) => ({value,label}))
const citiesInScope = computed(() => fbCities.value.filter(city => !filterCountry.value.length || filterCountry.value.includes(String(city.country_id))))
const sections = computed(() => ({
  booking: {name:'Booking', fields:[
    field('purpose','Record type',purposes,'Bookings and slot blocks'),
    field('status','Booking status',options({confirmed:'Confirmed / completed',completed:'Completed',cancelled:'Cancelled',no_show:'No show',pending:'Pending'}),'All statuses'),
    field('kind','Booking type',kindOptions(['venue','event']),'All types'),
    field('channel','Booked via',channelOptions(['marketplace','provider_site','manual','auto','unknown']),'All channels'),
  ]},
  venue: {name:'Location', fields:[
    field('country_id','Country',byId(fbCountries.value),'All countries'),
    field('city_id','City',byId(citiesInScope.value),'All cities'),
    ...(isPlatformAdmin.value ? [field('business_id','Business',businessOptions.value,'All businesses')] : []),
    field('venue_id','Venue',byId(scopedLocations.value),'All venues'),
    field('listing_id','Listing',cascadedListingOptions.value,'All listings'),
  ]},
  payment: {name:'Payment', fields:[
    field('payment_status','Booking payment status',options({paid:'Paid',pending:'Pending',unpaid:'Unpaid',deposit_paid:'Deposit paid',skipped:'Skipped',refunded:'Refunded',cancelled:'Cancelled'}),'All payment statuses'),
    field('payment_method','Booking payment method',METHOD_OPTIONS,'All methods'),
    field('currency','Currency',currencyOptions.value,'All currencies'),
  ]},
}))
function setSelection(key, value) {
  selections[key].value = value
  if (key === 'country_id' && value.length) {
    const allowed = new Set(citiesInScope.value.map(city => String(city.id)))
    filterCity.value = filterCity.value.filter(id => allowed.has(id))
  }
}

const activeChips = computed(() => {
  const chips = []
  function range(name, start, end, preset) {
    if (!start.value && !end.value) return
    const label = start.value === end.value ? start.value : start.value && end.value ? [start.value,end.value].join(' – ') : start.value ? 'From ' + start.value : 'Until ' + end.value
    chips.push({name,label,clear:() => { start.value = end.value = ''; preset.value = 'all' }})
  }
  range(dateBasis.value === 'created' ? 'Date booked' : 'Booking date', filterDateFrom, filterDateTo, period)
  range('Record date', filterCreatedFrom, filterCreatedTo, recordPeriod)
  for (const {fields} of Object.values(sections.value)) {
    for (const {key,name,options,value} of fields) {
      if (!value.length) continue
      const label = value.map(id => options.find(o => String(o.value) === String(id))?.label || id).join(', ')
      chips.push({name,label,clear:() => setSelection(key,[])})
    }
  }
  const labels = Object.assign({}, ...Object.values(filterGroups.value))
  rules.value.forEach(({field,op,value},index) => {
    if (!String(value).trim()) return
    chips.push({name:labels[field] || field,label:operators(field)[op] + ' ' + value,
      clear:() => { rules.value = rules.value.filter((_,i) => i !== index) }})
  })
  if (invalidLink.value) chips.push({name:'Invalid filter',label:'Remove',clear:() => { invalidLink.value = false }})
  return chips
})
const activeFilterCount = computed(() => activeChips.value.length)

function resetFilters(options={}) {
  if(customerFilter.value && !options.keepCustomer) clearCustomer()
  filterStatus.value = []; filterPayment.value = []; filterKind.value = []; filterChannel.value = []
  filterMethod.value = []; filterCurrency.value = []
  filterListing.value = []; filterVenue.value = []
  filterCountry.value = []; filterCity.value = []
  filterDateFrom.value = filterDateTo.value = ''
  filterCreatedFrom.value = filterCreatedTo.value = ''
  rules.value = []
  invalidLink.value = false
  recordPeriod.value = 'all'
  search.value = ''
  selectRecordView('latest')
  filterPurpose.value=[]; filterBusiness.value=[]; period.value='all'; dateBasis.value='booking'
}

// ── Jurisdiction-scoped base (no user filters) ────────────────────────────────
// The set of bookings this user is allowed to see AT ALL. `filtered` narrows this
// further with the UI filters; "Export All" must export THIS, never raw bookings.
// Row scoping (provider ownership, jurisdiction, venue and listing pins) is applied
// by the server, so the page no longer re-filters what it was given.

const filtered = computed(() => bookings.value)
const paginated = filtered

// ── Pagination (server-driven) ────────────────────────────────────────────────
const totalPages = computed(() => Math.max(1, lastPage.value))
const visiblePages = computed(() => {
  const t = totalPages.value
  const c = page.value
  const out = []
  const from = Math.max(1, Math.min(c - 2, t - 4))
  const to = Math.min(t, from + 4)
  for (let i = from; i <= to; i++) out.push(i)
  return out
})
function goPage(p) {
  const next = Math.min(Math.max(1, p), totalPages.value)
  if (next === page.value) return
  page.value = next
  load()
}

// Any filter or sort change restarts at page 1 and refetches. Search is debounced
// so typing does not fire a request per keystroke.
let searchTimer = null
watch([
  search,customerFilter,filterPurpose,filterBusiness,dateBasis,fieldFilters,invalidLink,
  filterStatus, filterPayment, filterKind, filterChannel, filterMethod, filterCurrency,
  filterListing, filterVenue, filterCountry, filterCity,
  filterDateFrom, filterDateTo, filterCreatedFrom, filterCreatedTo,
  sortCol, sortDir, perPage, recordView,
], () => { ++loadSeq; loading.value=true; page.value=1; clearTimeout(searchTimer); searchTimer=setTimeout(load,250) },{deep:true,flush:'sync'})
watch(currentOwnerUserId,()=>{ resetFilters(); load() })

// ── Formatters ────────────────────────────────────────────────────────────────
function fmtDateTime(iso) {
  if (!iso) return '—'
  const d = new Date(iso)
  return d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' })
    + ' ' + fmt12(d)
}

// ── Status helpers ────────────────────────────────────────────────────────────
const stateIcons = {
  paid:CircleCheck, completed:CircleCheck, confirmed:CircleCheck, pending:Clock3, refund:Undo2,
  partial:CircleDashed, cancelled:CircleX, no_show:Ban, neutral:CircleMinus,
}
function bookingState(b) {
  return bookingReservationLabel(b) === 'Awaiting payment' ? 'pending' : b.booking_status
}
function ariaSort(key) {
  return sortCol.value === key ? (sortDir.value === 'asc' ? 'ascending' : 'descending') : 'none'
}
function sortIcon(key) {
  return sortCol.value !== key ? ChevronsUpDown : sortDir.value === 'asc' ? ChevronUp : ChevronDown
}

// ── Edit shortcut ─────────────────────────────────────────────────────────────
function openEdit(e, booking) {
  e.stopPropagation()
  editingId.value = booking.id
}

// ── Cancel flow ───────────────────────────────────────────────────────────────
function promptCancel(e, booking) {
  e.stopPropagation()
  cancelTarget.value = booking
  if (booking.origin === 'class_program') {
    showCancelChoice.value = true
  } else {
    showCancelConfirm.value = true
  }
}

function chooseCancelThis()  { showCancelChoice.value = false; cancellingAll.value = false; doCancel() }
function chooseCancelAll()   { showCancelChoice.value = false; showCancelConfirm.value = true; cancellingAll.value = true }

function abortCancel() {
  showCancelChoice.value = showCancelConfirm.value = false
  cancelTarget.value = null; cancellingAll.value = false
}

async function doCancel() {
  if (!cancelTarget.value) return
  cancelling.value = true
  const b = cancelTarget.value
  const res = cancellingAll.value && b.program_id
    ? await cancelDashboardBooking({ booking_id: b.id, program_id: b.program_id, booking_date: b.booking_date, cancel_all: true })
    : await cancelDashboardBooking({ booking_id: b.id })
  if (!res.success) {
    cancelling.value = false
    pushToast(firstError(res, 'Could not cancel booking.'), 'error')
    return
  }
  cancelling.value = false; showCancelConfirm.value = false
  cancelTarget.value = null; cancellingAll.value = false
  load()
}

const report = ref(null)
function openExport() {
  if (!canExport.value || !requirePremium('exports')) return
  report.value = {
    filters: reportFilters(queryParams()),
    rows: paginated.value.map(b=>({ id: b.id, label: bookingRefLabel(b), detail: b.booking_date }))
  }
  showExportModal.value = true
}
</script>

<template>
  <ReportDrawer v-if="showExportModal && canExport" path="/admin/bookings/export" title="Export bookings" v-bind="report" @close="showExportModal = false" />
  <div :class="['booking-workspace',{'page':!analytics}]">
    <OperationsBanner v-if="!analytics" kind="bookings" title="Bookings" summary="Find reservations and track payments.">
      <template #actions>
        <AdminAppDownloadButton />
        <button v-if="canExport" class="btn btn-primary report-trigger" :disabled="loading || !!invalidDates || !!loadError" @click="openExport"><Download :size="16" />Export<span v-if="!isPremium" class="prem-lock">Premium</span></button>
        <button v-if="can(CAP.MANAGE_BOOKINGS)" class="btn btn-primary" @click="showNewBooking = true"><Plus :size="16" />New Booking</button>
      </template>
    </OperationsBanner>

    <p v-if="customerFilter" class="bk-customer-filter">Bookings for {{route.query.customer || 'this customer'}} <button class="btn btn-sm" @click="clearCustomer">Show all customers</button></p>
    <section v-if="analytics" class="bk-period" aria-label="Booking report filters">
      <label>Period<select v-model="period" aria-label="Booking period" @change="setPeriod"><option v-for="[value,label] in periods" :key="value" :value="value">{{ label }}</option></select></label>
      <label>Date basis<select v-model="dateBasis" aria-label="Booking date basis"><option value="booking">{{ customerAnalytics ? 'Service date' : 'Reservation date' }}</option><option value="created">{{ customerAnalytics ? 'Date created' : 'Date booked' }}</option></select></label>
      <template v-if="period === 'custom'"><label>From<input type="date" v-model="filterDateFrom" aria-label="Booking date from" /></label><label>To<input type="date" v-model="filterDateTo" :min="filterDateFrom || undefined" aria-label="Booking date to" /></label></template>
      <div class="bk-period-actions"><button class="btn btn-secondary" :disabled="loading" @click="load"><RotateCcw :size="14" /> Refresh</button><router-link v-if="customerAnalytics" class="btn btn-primary" to="/customers">View customers</router-link><button v-else-if="analytics" class="btn btn-primary" @click="openRecords">View bookings</button></div>
      <p v-if="customerAnalytics">Service date uses the reservation, membership start or event date.</p>
      <p v-else>Every total follows your filters.<br />One record per reserved slot.</p>
    </section>
    <p v-if="activityError && !loading && !invalidDates" class="bk-error" role="alert">{{ activityError }} <button class="btn" @click="load">Try again</button></p>
    <BookingActivitySummary :analytics="analytics" v-else-if="!customerAnalytics" :data="activity" :busy="loading || !!loadError || !!invalidDates" />
    <template v-if="customerAnalytics">
      <CustomerServices v-if="activity && !loading && !invalidDates && !loadError" :data="activity" />
      <div class="booking-focus"><h2>Venue booking customers</h2><p>Dates, locations and businesses apply to all services. Search and booking filters only affect venue bookings.</p></div>
    </template>
    <FilterBar v-model:search="search" :extra-count="activeFilterCount"
      search-placeholder="Search bookings or customers…" @clear="resetFilters">
      <template v-if="!analytics" #actions>
        <button class="btn btn-secondary bk-refresh" aria-label="Refresh bookings" :disabled="loading" @click="load">
          <RotateCcw :size="15" /><span>Refresh</span>
        </button>
      </template>
      <template #active>
        <button v-for="(chip,index) in activeChips" :key="index" type="button" class="lf-active-chip bk-chip"
          :aria-label="'Remove '+chip.name+' '+chip.label" :title="chip.name + ' · ' + chip.label" @click="chip.clear()">
          <span class="lf-active-group">{{ chip.name }}</span><span>{{ chip.label }}</span><X :size="13" aria-hidden="true" />
        </button>
      </template>
      <template #default>
        <BookingFilterPanel v-model:tab="filterTab" v-model:rules="rules" :sections="sections"
          v-model:from="filterDateFrom" v-model:to="filterDateTo" v-model:created-from="filterCreatedFrom" v-model:created-to="filterCreatedTo"
          v-model:period="period" v-model:record-period="recordPeriod" :analytics="analytics"
          :groups="filterGroups" :error="invalidDates" @change="setSelection" />
      </template>
    </FilterBar>
    <div class="bk-quick" aria-label="Quick booking filters">
      <button :class="{on:!filterPurpose.length && !filterChannel.length && !filterPayment.length}" @click="filterPurpose=[]; filterChannel=[]; filterPayment=[]">All records</button>
      <button :class="{on:filterPurpose.includes('booking')}" @click="filterPurpose=['booking']">Customer bookings</button>
      <button :class="{on:filterChannel.includes('manual')}" @click="filterChannel=['manual']">Added by staff</button>
      <button :class="{on:filterPurpose.includes('provider_slot_block')}" @click="filterPurpose=['provider_slot_block']">Slot blocks</button>
      <button :class="{on:filterPayment.includes('pending')}" @click="filterPayment=['pending','deposit_paid']">Payment outstanding</button>
    </div>

    <p v-if="invalidDates || loadError" class="bk-error" role="alert">{{ invalidDates || loadError }} <button v-if="loadError" class="btn" @click="load">Try again</button></p>
    <template v-if="analytics">
      <p v-if="loading" class="bk-report-state" role="status">{{ customerAnalytics ? 'Loading customer activity…' : 'Loading booking activity…' }}</p>
      <template v-else-if="activity && !invalidDates && !loadError">
        <BookingOutcomes v-if="!customerAnalytics" :data="activity" />
        <BookingComparison :data="activity" :customers="customerAnalytics" :listings="comparisonListings" :venues="comparisonVenues" :search="search" @listing="filterListing=[$event]" @venue="filterVenue=[$event]" />
        <BookingActivityCharts v-if="!customerAnalytics" :data="activity" :locations="locations" :date-basis="dateBasis" @venue="filterVenue=[$event]" @records="openRecords" />
      </template>
    </template>

    <div v-else-if="!invalidDates && !loadError" class="card bk-records" style="padding: 0;">
      <div class="bk-records-head"><div><h2>Booking records</h2><p>{{ loading ? 'Loading…' : `${total.toLocaleString()} matching ${total === 1 ? 'record' : 'records'}` }} · Classes and attendance are in the membership calendar.</p>
        <div class="bk-record-view" role="group" aria-label="Booking view">
          <button :aria-pressed="recordView==='latest'" @click="selectRecordView('latest')"><History :size="15"/>Latest added</button>
          <button :aria-pressed="recordView==='upcoming'" @click="selectRecordView('upcoming')"><CalendarDays :size="15"/>Upcoming</button>
        </div>
      </div><router-link to="/dashboard">Activity analytics</router-link></div>

      <!-- ── Table ──────────────────────────────────────────────────────────── -->
      <div class="table-wrap">
        <table class="bk-table">

          <thead><tr>
            <th>Booking</th>
            <th :aria-sort="ariaSort('created_at')"><button class="bk-sort" @click="toggleSort('created_at')">Record date <component :is="sortIcon('created_at')" :size="14" /></button></th>
            <th :aria-sort="ariaSort('booking_date')"><button class="bk-sort" @click="toggleSort('booking_date')">Booking date <component :is="sortIcon('booking_date')" :size="14" /></button></th>
            <th>Venue / listing</th>
            <th :aria-sort="ariaSort('total')"><button class="bk-sort" @click="toggleSort('total')">Amount <component :is="sortIcon('total')" :size="14" /></button></th>
            <th>Status</th><th><span class="sr-only">Details</span></th>
          </tr></thead>
          <tbody>
            <tr v-if="loading"><td colspan="7" class="empty"><Loader :size="18" class="spin"/> Loading bookings…</td></tr>
            <tr v-else-if="!paginated.length"><td colspan="7"><EmptyState :icon="BookOpen" :title="isFiltering?'No matching bookings':'No bookings yet'" :message="isFiltering?'Try another search or clear the filters.':'Bookings will appear here once created.'"/></td></tr>
            <tr v-for="b in (loading?[]:paginated)" :key="b.id" class="bk-statement-row">
              <td class="bs-booking"><button class="bk-ref" @click="viewingId=b.id">{{bookingRefLabel(b)}}</button><div class="bk-customer-name">{{customerName(b)}}</div><small class="cell-sub">{{activityChannelLabel(b.report_channel)}}</small><small v-if="b.record_purpose==='provider_slot_block'" class="cell-sub">Schedule block</small></td>
              <td class="bs-created" :title="b.created_zone">
                <span class="bk-date-label"><History :size="13" />Record date</span>
                <time v-if="b.created_date" :datetime="b.created_date" class="bk-reservation-date">{{ b.created_date }}</time>
                <span v-else>{{ fmtDateTime(b.created_at) }}</span>
                <small v-if="b.created_time" class="cell-sub">{{ fmt12(b.created_time) }}</small>
              </td>
              <td class="bs-date"><span class="bk-date-label"><CalendarDays :size="13" />Booking date</span><div class="bk-reservation-date">{{b.booking_date}}</div><small class="cell-sub">{{fmtRange12(b.start_time,b.end_time)}}</small></td>
              <td class="bs-listing"><div class="bk-listing">{{listingName(b)}}</div><small class="cell-sub">{{locationName(b)}}</small></td>
              <td class="bs-amount"><div class="bk-amount">{{b.record_purpose==='provider_slot_block'||b.fulfillment_only?'—':money(b.total,currencyOf(b))}}</div>
                <small v-if="b.fulfillment_only" class="cell-sub">Previous operator’s contract</small>
                <span v-else class="bk-state" :data-tone="paymentTone(bookingPaymentLabel(b))">
                  <component :is="stateIcons[paymentTone(bookingPaymentLabel(b))]" :size="13" />{{ bookingPaymentLabel(b) }}
                </span>
              </td>
              <td class="bs-status"><span class="bk-state" :data-tone="bookingState(b)">
                <component :is="stateIcons[bookingState(b)] || CircleDot" :size="13" />{{ bookingReservationLabel(b) }}
              </span><small v-if="b.payment_deadline" class="bk-payment-deadline">{{bookingDeadlineLabel(b.payment_deadline)}}</small></td>
              <td class="bs-details"><button class="bk-view-details" :aria-label="'View details for '+bookingRefLabel(b)" @click="viewingId=b.id">View details</button><details v-if="can(CAP.MANAGE_BOOKINGS)&&b.booking_status!=='cancelled'" class="bs-more"><summary>More <ChevronDown :size="12"/></summary><div><button @click="openEdit($event,b)">Edit booking</button><button @click="promptCancel($event,b)">Cancel booking</button></div></details></td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- ── Pagination bar ─────────────────────────────────────────────────── -->
      <PaginationBar
        :page="page" :perPage="perPage" :totalPages="totalPages"
        :total="total" :visiblePages="visiblePages"
        @update:perPage="perPage = $event"
        @goTo="goPage"
      />
    </div>

    <!-- ── Drawers & modals ───────────────────────────────────────────────── -->
    <NewBookingDrawer
      :open="showNewBooking"
      @close="showNewBooking = false"
      @saved="(ids) => { showNewBooking = false; load(); viewingId = String(Array.isArray(ids) ? ids[0] : ids) }"
    />

    <BookingDetailModal
      :bookingId="viewingId"
      @close="closeView"
      @updated="onBookingUpdated"
      @viewBooking="viewingId = $event"
    />

    <BookingDetailModal
      v-if="editingId"
      :bookingId="editingId"
      :startInEdit="true"
      @close="editingId = null; load()"
      @updated="onBookingUpdated"
      @viewBooking="editingId = $event"
    />

    <!-- Export modal -->
    <Teleport to="body">

    </Teleport>

    <!-- Cancel step 1: this session or all future? -->
    <Teleport to="body">
      <div v-if="showCancelChoice" class="bk-modal-backdrop" @click.self="abortCancel">
        <div class="bk-modal" v-dialog="abortCancel">
          <div class="bk-modal-icon warn"><AlertTriangle :size="22" /></div>
          <div class="bk-modal-title">Cancel Booking</div>
          <div class="bk-modal-body">
            This booking is part of a membership program. Would you like to cancel only this session, or cancel all future bookings for this program from today onward?
          </div>
          <div class="bk-modal-actions">
            <button class="bk-btn-ghost" @click="abortCancel">Keep</button>
            <button class="bk-btn-secondary" @click="chooseCancelThis">This session only</button>
            <button class="bk-btn-danger" @click="chooseCancelAll">All future bookings</button>
          </div>
        </div>
      </div>
    </Teleport>

    <!-- Cancel step 2: are you sure? -->
    <Teleport to="body">
      <div v-if="showCancelConfirm" class="bk-modal-backdrop" @click.self="abortCancel">
        <div class="bk-modal" v-dialog="abortCancel">
          <div class="bk-modal-icon danger"><AlertTriangle :size="22" /></div>
          <div class="bk-modal-title">Are you sure?</div>
          <div v-if="cancellingAll" class="bk-modal-body">
            All upcoming bookings for this program from <strong>{{ cancelTarget?.booking_date }}</strong> onward will be marked as <strong>cancelled</strong>.
            <br /><br />
            You can re-block slots for future dates from the <strong>Membership Programs</strong> page.
          </div>
          <div v-else class="bk-modal-body">
            This booking for <strong>{{ listingName(cancelTarget) }}</strong> on <strong>{{ cancelTarget?.booking_date }}</strong> will be marked as <strong>cancelled</strong>.
          </div>
          <div class="bk-modal-actions">
            <button class="bk-btn-ghost" @click="abortCancel">Go back</button>
            <button class="bk-btn-danger" :disabled="cancelling" @click="doCancel">
              {{ cancelling ? 'Cancelling…' : cancellingAll ? 'Yes, cancel all future bookings' : 'Yes, cancel booking' }}
            </button>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>

<style scoped>
.booking-focus{margin:24px 0 12px}
.booking-focus h2{font-size:16px}
.booking-focus p{margin:6px 0;color:var(--text-muted);font-size:12px}
.bk-payment-deadline{display:block;color:#94600c;font-size:11px;line-height:1.5;margin-top:6px;max-width:160px}
.bk-record-view{display:inline-flex;gap:4px;padding:4px;margin-top:14px;border:1px solid var(--border);border-radius:10px;background:var(--bg)}
.bk-record-view button{display:flex;align-items:center;gap:7px;min-height:38px;padding:8px 12px;border:1px solid transparent;border-radius:7px;background:transparent;color:var(--text-muted);font:inherit;font-size:12px;cursor:pointer}
.bk-record-view button[aria-pressed=true]{color:var(--primary);background:var(--surface);border-color:color-mix(in srgb,var(--primary) 25%,var(--border));font-weight:600}
@media(max-width:550px){.bk-records-head{flex-wrap:wrap}.bk-record-view{display:flex}.bk-record-view button{flex:1;justify-content:center}}

.bk-quick{display:flex;gap:7px;flex-wrap:wrap;margin:0 0 18px}.bk-quick button{border:1px solid var(--border);background:var(--surface);color:var(--muted);padding:8px 12px;border-radius:7px;font-size:12px;cursor:pointer}.bk-quick button.on{border-color:var(--primary);color:var(--primary);background:color-mix(in srgb,var(--primary) 8%,var(--surface))}
.bk-period{display:flex;align-items:end;flex-wrap:wrap;gap:14px;padding:20px;border:1px solid var(--border);border-radius:12px;background:var(--surface)}
.bk-period label{display:grid;gap:7px;font-size:12px;font-weight:600}.bk-period select,.bk-period input{min-height:38px;padding:8px 12px;background:var(--surface);color:var(--text);border:1px solid var(--border);border-radius:7px;font:inherit}.bk-period p{margin:0 0 2px auto;text-align:right;font-size:11px;line-height:1.6;color:var(--muted)}.bk-period-actions{display:flex;gap:10px}.bk-error{padding:16px;background:var(--surface);border:1px solid #d65b62;border-radius:8px}.bk-report-state{padding:35px;text-align:center;color:var(--muted)}.bk-records-head{display:flex;align-items:center;justify-content:space-between;padding:20px;border-bottom:1px solid var(--border)}.bk-records-head h2{margin:0 0 5px;font-size:16px}.bk-records-head p{margin:0;font-size:12px;color:var(--muted)}.bk-records-head a,.bk-ref{font-size:12px;color:var(--primary);background:none;border:0;cursor:pointer;text-align:left;padding:0}.bk-ref{font-weight:650;text-decoration:underline;text-underline-offset:3px}.bk-records small.cell-sub{display:block;max-width:190px;line-height:1.5;margin-top:5px}.bk-channel{font-size:12px;font-weight:600}.bk-amount{white-space:nowrap;font-weight:650;font-variant-numeric:tabular-nums}.bk-block{color:var(--muted)}.booking-workspace :focus-visible{outline:2px solid var(--primary);outline-offset:3px}.bk-records .row-clickable:hover{background:color-mix(in srgb,var(--primary) 5%,var(--surface))}.bk-records .badge{font-size:11px;white-space:nowrap}.bk-records .table-wrap table{min-width:940px}
@media(max-width:800px){.bk-period p{text-align:left;margin-left:0}.bk-period{padding:16px}.bk-period-actions{flex-wrap:wrap}.bk-records-head{gap:14px;align-items:start}.bk-records-head a{flex-shrink:0}}
/* ── Table ────────────────────────────────────────────────────────────────── */
.bk-table{width:100%;min-width:940px;table-layout:fixed}.bk-table th,.bk-table td{padding:16px 14px;vertical-align:top;white-space:normal;overflow-wrap:anywhere}.bk-table th{font-size:11px}.bk-sort{display:flex;align-items:center;gap:5px;background:none;border:0;padding:0;color:inherit;font:inherit;font-weight:600;text-align:left;cursor:pointer}.bk-sort.secondary{margin-top:6px;font-weight:400}.bk-sort:hover{color:var(--text)}.bk-sort:focus-visible{outline:2px solid var(--primary);outline-offset:3px}.bk-table .bk-ref{font-size:11px;color:var(--primary-ink);overflow-wrap:anywhere}.bk-table .cell-sub{display:block;font-size:11px;line-height:1.5;margin-top:5px}.bk-listing{font-size:12px;margin-top:8px;line-height:1.5}.bk-reservation-date{white-space:nowrap;font-weight:600;font-size:12px}.bk-table .bk-amount{font-size:13px;white-space:nowrap;margin-bottom:8px}.bk-table .bk-cust-link{font-size:12px;font-weight:600}.bk-table .row-actions{margin-top:10px}.bk-table .badge{max-width:100%;font-size:10px}.bk-table .bk-channel{font-size:12px}
.th-sort { cursor: pointer; user-select: none; white-space: nowrap; }
.th-sort:hover { background: var(--surface-hover, #f8fafc); }
.sort-icon { display: inline-flex; align-items: center; margin-left: 4px; color: var(--text-light, #94a3b8); vertical-align: middle; }
.cell-sub { font-size: 12px; color: var(--text-muted); margin-top: 1px; }
.record-date { font-size: 12.5px; color: var(--text-muted, #64748b); white-space: nowrap; }

/* ── Pagination ───────────────────────────────────────────────────────────── */
.bk-pagination {
  display: flex; align-items: center; gap: 16px; flex-wrap: wrap;
  padding: 12px 18px; border-top: 1px solid var(--border, #f1f5f9);
}
.bk-per-page {
  display: flex; align-items: center; gap: 7px;
  font-size: 13px; color: var(--text-muted, #64748b);
}
.bk-per-page select {
  padding: 5px 26px 5px 9px; border: 1px solid var(--border, #e2e8f0); border-radius: 7px;
  font-size: 13px; color: var(--text, #0f172a); background: var(--surface, #ffffff); appearance: none; cursor: pointer;
}
.bk-page-info { font-size: 13px; color: var(--text-muted, #64748b); white-space: nowrap; }
.bk-page-nav  { display: flex; align-items: center; gap: 2px; margin-left: auto; }
.bk-page-btn  {
  min-width: 30px; height: 30px; display: flex; align-items: center; justify-content: center;
  border: 1px solid var(--border, #e2e8f0); border-radius: 7px; background: var(--surface, #ffffff);
  font-size: 13px; color: var(--text-secondary, #475569); cursor: pointer; transition: all .15s; padding: 0 6px;
}
.bk-page-btn:hover:not(:disabled):not(.active) { background: var(--bg, #f1f5f9); }
.bk-page-btn.active { background: #0f172a; color: #fff; border-color: #0f172a; font-weight: 600; }
.bk-page-btn:disabled { opacity: .35; cursor: not-allowed; }
.bk-page-ellipsis { font-size: 13px; color: var(--text-light, #94a3b8); padding: 0 4px; }

/* ── Export modal extras ──────────────────────────────────────────────────── */
.export-modal { max-width: 380px; }
.export-options { display: flex; flex-direction: column; gap: 8px; width: 100%; margin-top: 4px; }
.export-option-btn {
  padding: 12px 16px; border: 1.5px solid var(--border, #e2e8f0); border-radius: 10px;
  background: var(--surface, #ffffff); cursor: pointer; text-align: left; transition: all .15s;
}
.export-option-btn:hover { border-color: #3b82f6; background: var(--info-bg, #eff6ff); }
.export-opt-title { font-size: 13.5px; font-weight: 600; color: var(--text, #0f172a); }
.export-opt-sub   { font-size: 12px; color: var(--text-light, #94a3b8); margin-top: 2px; }

/* ── Cancel / confirm modals ──────────────────────────────────────────────── */
.bk-modal-backdrop {
  position: fixed; inset: 0; background: rgba(15,23,42,.45);
  display: flex; align-items: center; justify-content: center;
  z-index: 9999; padding: 20px;
}
.bk-modal {
  background: var(--surface, #ffffff); border-radius: 14px; padding: 28px 28px 22px;
  max-width: 420px; width: 100%;
  box-shadow: 0 20px 60px rgba(0,0,0,.18);
  display: flex; flex-direction: column; align-items: center; gap: 10px;
  animation: bkModalIn .18s cubic-bezier(.22,1,.36,1);
}
@keyframes bkModalIn { from { opacity:0; transform: scale(.95) translateY(8px); } }
.bk-modal-icon {
  width: 48px; height: 48px; border-radius: 50%;
  display: flex; align-items: center; justify-content: center; flex-shrink: 0;
}
.bk-modal-icon.warn   { background: var(--warning-bg, #fef3c7); color: var(--warning-ink, #d97706); }
.bk-modal-icon.danger { background: var(--danger-bg, #fee2e2); color: var(--danger-ink, #dc2626); }
.bk-modal-title  { font-size: 17px; font-weight: 700; color: var(--text, #0f172a); text-align: center; }
.bk-modal-body   { font-size: 13.5px; color: var(--text-secondary, #475569); text-align: center; line-height: 1.6; }
.bk-modal-body strong { color: var(--text, #0f172a); }
.bk-modal-actions { display: flex; flex-wrap: wrap; gap: 8px; justify-content: center; margin-top: 8px; width: 100%; }
.bk-btn-ghost {
  padding: 9px 18px; border-radius: 8px; border: 1px solid var(--border, #e2e8f0);
  background: var(--surface-hover, #f8fafc); color: var(--text-muted, #64748b); font-size: 13.5px; font-weight: 500; cursor: pointer;
  transition: background .15s;
}
.bk-btn-ghost:hover { background: var(--bg, #f1f5f9); }
.bk-btn-secondary {
  padding: 9px 18px; border-radius: 8px; border: 1px solid #3b82f6;
  background: var(--info-bg, #eff6ff); color: var(--info-ink, #1d4ed8); font-size: 13.5px; font-weight: 600; cursor: pointer;
  transition: background .15s;
}
.bk-btn-secondary:hover { background: var(--info-bg, #dbeafe); }
.bk-btn-danger {
  padding: 9px 18px; border-radius: 8px; border: none;
  background: #dc2626; color: #fff; font-size: 13.5px; font-weight: 600; cursor: pointer;
  transition: background .15s;
}
.bk-btn-danger:hover:not(:disabled) { background: #b91c1c; }
.bk-btn-danger:disabled { opacity: .6; cursor: not-allowed; }

/* ── Misc ─────────────────────────────────────────────────────────────────── */
.mono { font-family: 'SF Mono', Monaco, monospace; font-size: 13px; color: var(--text-muted); }
.bk-cust-link { background: none; border: none; padding: 0; font: inherit; font-weight: 500; color: var(--primary-ink, #0f766e); cursor: pointer; text-align: left; }
.bk-cust-link:hover { text-decoration: underline; }
.row-clickable { cursor: pointer; }
.row-clickable:hover td { background: var(--surface-hover, #f8fafc); }
.row-actions { display: flex; gap: 4px; }
.btn-icon { padding: 6px; border-radius: 6px; color: var(--text-muted); transition: all 0.15s; background: none; border: none; cursor: pointer; }
.btn-icon:hover { background: var(--bg); color: var(--text); }
.btn-icon.danger:hover { background: var(--danger-bg, #fee2e2); color: var(--error); }
.btn-icon:disabled { opacity: .3; cursor: not-allowed; }
.badge-program { background: var(--warning-bg, #fef3c7); color: var(--warning-ink, #92400e); font-weight: 600; }
.badge-game { background: var(--purple-bg, #ede9fe); color: var(--purple-ink, #6d28d9); font-weight: 600; }
.badge-site { background: var(--primary-soft, #ccfbf1); color: var(--primary-ink, #0f766e); font-weight: 600; }
.program-block-label { font-weight: 600; color: var(--warning-ink, #92400e); font-size: 13px; }
.muted-text { color: var(--text-muted); font-size: 13px; }

/* ── Phone (≤600px) ───────────────────────────────────────────────────────── */
@media (max-width: 600px) {
  /* Teleported modals become bottom sheets */
  .bk-modal-backdrop { padding: 0; align-items: flex-end; }
  .bk-modal {
    max-width: 100%;
    width: 100%;
    border-radius: 16px 16px 0 0;
    padding: 22px 18px 18px;
    max-height: 92vh;
    overflow-y: auto;
  }
  .export-modal { max-width: 100%; }
  .bk-modal-actions { flex-direction: column-reverse; flex-wrap: nowrap; }
  .bk-modal-actions > button { width: 100%; min-height: 44px; }

  /* 44px tap targets for modal footer + export option buttons */
  .bk-btn-ghost, .bk-btn-secondary, .bk-btn-danger {
    min-height: 44px;
    padding: 11px 18px;
  }
  .export-option-btn { min-height: 44px; }
}

.bk-table{table-layout:auto;min-width:780px}.bk-table th,.bk-table td{padding:16px 12px}.bk-table .bk-listing{margin-top:0;max-width:250px}.bk-customer-name{font-size:13px;margin-top:8px;font-weight:550}.bk-view-details,.bk-edit-link{border:0;background:none;color:var(--primary);font-size:12px;cursor:pointer;padding:5px 0;white-space:nowrap}.bk-view-details{font-weight:600}.bk-edit-link{display:block;color:var(--text-muted);margin-top:6px}.bk-table .bk-ref{text-decoration:none;font-size:12px}.bk-statement-row:hover{background:var(--bg)}.bk-records .table-wrap table{min-width:780px}.sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0)}
.bs-more{font-size:11px;margin-top:8px}.bs-more summary{display:flex;gap:4px;align-items:center;cursor:pointer;color:var(--text-muted);list-style:none}.bs-more summary::-webkit-details-marker{display:none}.bs-more>div{display:flex;flex-direction:column;gap:7px;margin-top:10px}.bs-more button{border:0;padding:0;background:none;text-align:left;color:var(--primary);font:inherit;cursor:pointer}.bs-more button:last-child{color:var(--danger-ink)}
.bk-customer-filter{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;padding:12px 16px;border:1px solid var(--border);border-radius:8px;background:var(--primary-soft);font-size:13px}.bk-customer-filter button{border:0;background:none;color:var(--primary);cursor:pointer;text-decoration:underline}

.bk-chip { max-width:100%; min-width:0; }
.bk-chip span { overflow:hidden; text-overflow:ellipsis; white-space:nowrap; min-width:0; }
.bk-chip .lf-active-group { flex-shrink:0; max-width:min(195px,42vw); opacity:0.86; }
.bk-date-label { display:none; }
.bk-sort { white-space:nowrap; }
.bk-table th:is([aria-sort=descending],[aria-sort=ascending]) { color:var(--primary-ink); }
.bk-table .bs-created { font-variant-numeric:tabular-nums; }
.bk-table .bs-date .cell-sub { white-space:nowrap; }
.bk-state {
  display:inline-flex; align-items:center; gap:5px; padding:4px 8px;
  font-size:11px; line-height:1.35; font-weight:650; border-radius:7px;
  color:var(--text-muted); background:var(--bg); white-space:nowrap;
}
.bk-state svg { flex-shrink:0; }
.bk-state[data-tone=confirmed] { color:var(--primary-ink); background:var(--primary-soft); }
.bk-state:is([data-tone=paid],[data-tone=completed]) { color:var(--positive-ink); background:var(--positive-bg); }
.bk-state:is([data-tone=cancelled],[data-tone=no_show]) { color:var(--danger-ink); background:var(--danger-bg); }
.bk-state:is([data-tone=pending],[data-tone=partial]) { color:var(--warning-ink); background:var(--warning-bg); }
.bk-state[data-tone=refund] { color:var(--purple-ink); background:var(--purple-bg); }
.bk-records { container:records / inline-size; }
.bk-table .bs-booking { min-width:146px; }
.bk-table .bs-listing { min-width:140px; }
@container records (max-width:960px) {
  .bk-records-head { flex-wrap:wrap; padding:16px; }
  .bk-records .table-wrap table { display:block; min-width:0; }
  .bk-table :is(thead,tbody) { display:block; }
  .bk-table thead tr { display:flex; flex-wrap:wrap; padding:0 8px; gap:2px; background:var(--bg); border-bottom:1px solid var(--border); }
  #app .app .bk-table thead th { border:0; padding:0; background:transparent; }
  .bk-table th:not([aria-sort]) { position:absolute; width:1px; height:1px; overflow:hidden; clip:rect(0,0,0,0); }
  .bk-sort { min-height:44px; padding:0 8px; }
  .bk-date-label { display:flex; align-items:center; gap:5px; font-size:11px; color:var(--text-muted); margin-bottom:5px; }
  .bk-table tr.bk-statement-row {
    display:grid; gap:15px; padding:18px 16px; border-bottom:1px solid var(--border);
    grid-template-columns:minmax(0,1.5fr) minmax(120px,1fr) minmax(0,1fr) 158px;
    grid-template-areas:'booking created date amount' 'listing listing status details';
  }
  #app .app .bk-table .bk-statement-row td { padding:0; border:0; min-width:0; }
  .bk-table .bs-listing,.bk-table .bs-status { align-self:center; }
  .bs-booking { grid-area:booking; }
  .bs-created { grid-area:created; }
  .bs-date { grid-area:date; }
  .bs-listing { grid-area:listing; }
  .bk-table .bs-listing :is(.bk-listing,small.cell-sub) { max-width:none; }
  .bs-amount { grid-area:amount; text-align:end; }
  .bs-status { grid-area:status; text-align:end; }
  .bs-details { grid-area:details; display:flex; gap:12px; align-items:baseline; justify-content:flex-end; }
  .bk-table .bs-more { margin-top:0; }
  .bk-table .bk-view-details,.bs-more summary { min-height:44px; display:inline-flex; align-items:center; justify-content:center; }
  .bk-table .bs-date .cell-sub,.bk-state { white-space:normal; overflow-wrap:normal; }
}
@container records (max-width:635px) {
  .bk-table tr.bk-statement-row {
    grid-template-columns:repeat(2,minmax(0,1fr));
    grid-template-areas:'booking amount' 'listing status' 'created date' 'details details';
  }
  .bk-table .bs-details { justify-content:space-between; border-top:1px solid var(--border); }
}
@container records (max-width:465px) {
  .bk-table tr.bk-statement-row {
    grid-template-areas:'booking booking' 'listing listing' 'created date' 'amount status' 'details details';
    gap:12px; padding:16px 14px 8px;
  }
  .bk-table .bs-amount { text-align:start; }
  .bk-table .bs-status { align-self:start; }
  .bk-table .bk-amount { white-space:normal; }
  .bk-table thead tr { justify-content:space-between; }
  .bk-sort { padding:0 3px; gap:2px; }
}
@container records (max-width:315px) {
  .bk-table thead tr { padding:0 3px; gap:0; }
  .bk-sort { padding:0 1px; font-size:10px; gap:1px; }
  .bk-sort svg { width:11px; }
}
@media (max-width:700px) {
  .bk-refresh span { display:none; }
  .bk-quick button { min-height:40px; }
}
</style>
