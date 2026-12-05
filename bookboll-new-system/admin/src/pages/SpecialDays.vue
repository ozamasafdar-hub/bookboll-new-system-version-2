<script setup>
import { ref, computed, onMounted, watch, nextTick } from 'vue'
import { useRoute } from 'vue-router'
import { askConfirm } from '../lib/confirm.js'
import { pushToast } from '../lib/toast.js'
import { markDirty, clearDirty, confirmDiscardIfDirty } from '../lib/unsavedGuard.js'
import { fmtRange12, toMinutes, endMinutes } from '../lib/slots.js'
import {
  fetchSpecialDaysDashboard,
  createSpecialDays,
  updateSpecialDay,
  deleteSpecialDay,
  clearSpecialDays,
  countSpecialDayConflicts,
  firstError,
} from '../lib/specialDays.js'
import {
  CalendarDays, X, Trash2, Pencil as Edit2,
  ChevronLeft, ChevronRight, Plus, Layers, ListFilter,
  MapPin, AlertTriangle, Info, CalendarX, CalendarClock,
  Users, ArrowUpRight,
} from 'lucide-vue-next'
import { useCurrentUser } from '../lib/currentUser.js'
import MultiSelect from '../components/MultiSelect.vue'
import PickerSelect from '../components/PickerSelect.vue'
import ScheduleBulkEditor from '../components/ScheduleBulkEditor.vue'
import ScheduleDatePicker from '../components/ScheduleDatePicker.vue'
import { calendarMonth, groupCalendarDates, localCalendarDate as fmtDate } from '../lib/calendarDate.js'

const { isSuperAdmin, isCountryAdmin, currentOwnerUserId, isProviderScoped, scopeLocations, can } = useCurrentUser()
const canViewMembershipCalendar = computed(() => can("view_subscriptions") || can("manage_subscriptions"))
const isPlatformAdmin = computed(() => isSuperAdmin.value || isCountryAdmin.value)

// ── data ──────────────────────────────────────────────────────────────────────
const days      = ref([])
const locations = ref([])
const listings  = ref([])
const showModal = ref(false)
const saveError = ref('')
const editing   = ref(null)
const saving    = ref(false)
const form      = ref(defaultForm())

// Calendar state (drives the main page calendar)
const calYear   = ref(new Date().getFullYear())
const calMonth  = ref(new Date().getMonth())
const calendarSelection = ref([]), calendarAnchor = ref('')
const selDates  = ref([])   // ['YYYY-MM-DD', ...]

function defaultForm() {
  return {
    name: '', type: 'holiday', location_id: '', listing_id: '',
    windows: [{ open_time: '09:00', close_time: '23:00' }],
    // OPTIONAL pricing override (custom days only): 'none' = follow the
    // listing's base & dynamic pricing; 'flat' = one price per slot;
    // 'percent' = adjust the listing's resolved price by ±%.
    priceMode: 'none', custom_price: '', pct: '',
  }
}
// The listing picker is limited to the selected venues.
const selLocIds     = ref([])
const selListingIds = ref([])
const selectedVenues = computed(() => editing.value ? [form.value.location_id].filter(Boolean) : selLocIds.value)
const selectedListings = computed(() => editing.value ? [form.value.listing_id].filter(Boolean) : selListingIds.value)
const venueOptions = computed(() => locations.value.map(l => ({ value: l.id, label: l.name })))
const listingOptions = computed(() => {
  const set = new Set(selLocIds.value)
  return listings.value.filter(l => set.has(l.location_id))
    .map(l => ({ value: l.id, label: `${l.name}${selLocIds.value.length !== 1 ? ` — ${locationName(l.location_id)}` : ''}` }))
})
// Deselecting a venue prunes listings that no longer belong to the scope.
watch(selLocIds, () => {
  const set = new Set(selLocIds.value)
  selListingIds.value = selListingIds.value.filter(id => set.has(listings.value.find(l => l.id === id)?.location_id))
}, { deep: true })

const chosenDates = ref([])
const pickerStart = ref('')
const pickingRange = ref(false)
const previewPanel = ref(null)
const changeKinds = [
  {value:'holiday', title:'All-day closure', description:'Pause new bookings'},
  {value:'custom', title:'Custom hours', description:'Set bookable hours'},
]
// ── bulk clear ────────────────────────────────────────────────────────────────
const showClear = ref(false)
const clearing  = ref(false)
const cForm = ref({ location_id: '', listing_id: '', type: 'all', dates: 'upcoming', from: '', to: '' })
function openClear(preset = {}) {
  cForm.value = { location_id: venueFilter.value, listing_id: listingFilter.value, type: kindFilter.value || 'all',
    dates: period.value === 'day' ? 'selected' : period.value === 'month' ? 'range' : period.value,
    from: fmtDate(new Date(calYear.value, calMonth.value, 1)), to: fmtDate(new Date(calYear.value, calMonth.value + 1, 0)), ...preset }
  selDates.value = period.value === 'day' ? [...calendarSelection.value] : []
  showClear.value = true
}
const cListings = computed(() => listings.value.filter(l => l.location_id === cForm.value.location_id))
// Rows the current bulk-clear selection would delete (live preview count).
const clearMatches = computed(() => {
  const f = cForm.value
  return days.value.filter(d => {
    if (f.location_id && d.location_id !== f.location_id) return false
    if (f.listing_id && d.listing_id !== f.listing_id) return false
    if (f.type === 'off' && !d.is_closed) return false
    if (f.type === 'custom' && d.is_closed) return false
    if (f.dates === 'selected' && !selDates.value.includes(d.date)) return false
    if (f.dates === 'upcoming' && d.date < today) return false
    if (f.dates === 'past' && d.date >= today) return false
    if (f.dates === 'range') {
      if (f.from && d.date < f.from) return false
      if (f.to && d.date > f.to) return false
      if (!f.from && !f.to) return false
    }
    return true
  })
})
async function runClear() {
  if (clearing.value) return
  const rows = clearMatches.value
  if (!rows.length) return
  if (!(await askConfirm({
    title: `Clear ${rows.length} special day${rows.length > 1 ? 's' : ''}?`,
    message: 'These changes will be removed. Remaining venue and listing rules will apply on those dates.',
    confirmText: `Clear ${rows.length}`,
  }))) return
  clearing.value = true
  try {
    const ids = rows.map(r => r.id)
    const res = await clearSpecialDays(ids)
    if (!res.success) throw new Error(firstError(res, 'Could not clear special days.'))
    pushToast(`Cleared ${ids.length} special day${ids.length > 1 ? 's' : ''}.`, 'success')
    showClear.value = false
    await load()
  } catch (e) {
    pushToast(e?.message || 'Could not clear special days.', 'error')
  } finally { clearing.value = false }
}

// ── existing-bookings conflict check (shown in the configure modal) ───────────
const conflictCount = ref(0)
let conflictRequest = 0
async function checkConflicts() {
  const request = ++conflictRequest
  conflictCount.value = 0
  if (!showModal.value || !chosenDates.value.length) return
  if (!selectedVenues.value.length) return
  const count = await countSpecialDayConflicts({
    dates: chosenDates.value, locationIds: selectedVenues.value, listingIds: selectedListings.value,
  })
  if (request === conflictRequest) conflictCount.value = count
}
watch([showModal, chosenDates, selectedVenues, selectedListings], checkConflicts, { deep: true })

// ── load ──────────────────────────────────────────────────────────────────────
const loading = ref(true), loadError = ref('')
let loadRequest = 0
async function load() {
  const request = ++loadRequest
  loading.value = true
  const res = await fetchSpecialDaysDashboard()
  if (request !== loadRequest) return
  loading.value = false
  loadError.value = res.success ? '' : res.message || 'Could not load the schedule.'
  if (!res.success) return
  const d = res.data || {}
  let locs = d.locations || []
  if (isProviderScoped.value) {
    locs = scopeLocations(locs)
  } else if (!isPlatformAdmin.value && currentOwnerUserId.value) {
    locs = locs.filter(l => l.owner_user_id === currentOwnerUserId.value)
  }
  locations.value = locs
  const ownedLocIds = new Set(locations.value.map(x => x.id))
  listings.value = (d.listings || []).filter(x => isPlatformAdmin.value || ownedLocIds.has(x.location_id))
  const schedules = new Map()
  for (const row of d.special_days || []) {
    if (!isPlatformAdmin.value && !ownedLocIds.has(row.location_id)) continue
    const id = String(row.id).split('-')[0]
    if (!schedules.has(id)) schedules.set(id, { ...row, id, windows: [] })
    if (row.open_time && row.close_time) schedules.get(id).windows.push({
      open_time: row.open_time.slice(0, 5), close_time: row.close_time.slice(0, 5),
      price: row.window_price, currency: row.window_currency, effectivePrice: row.custom_price,
    })
  }
  for (const day of schedules.values()) day.windows.sort((a,b) => a.open_time.localeCompare(b.open_time))
  days.value = [...schedules.values()]
}
const route = useRoute()
onMounted(async () => {
  await load()
  if (route.query.new === '1' && !loadError.value) {
    const venue = locations.value.find(v => v.id === String(route.query.location_id))
    const listing = listings.value.find(l => l.id === String(route.query.listing_id))
    venueFilter.value = venue?.id || listing?.location_id || ''
    listingFilter.value = listing?.id || ''
    openConfigure('custom')
  }
})
watch(currentOwnerUserId, load)

// ── helpers ──────────────────────────────────────────────────────────────────
const MONTH_NAMES = ['January','February','March','April','May','June','July','August','September','October','November','December']
const DOW_SHORT   = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat']
function parseDateLocal(str) { const [y,m,d] = str.split('-').map(Number); return new Date(y, m-1, d) }
function displayDate(str) { return parseDateLocal(str).toLocaleDateString('en-US', { weekday:'short', month:'short', day:'numeric', year:'numeric' }) }
const today = fmtDate(new Date())

function locationName(id) { return locations.value.find(l => l.id === id)?.name || 'Venue unavailable' }
function listingName(id)  { return id ? (listings.value.find(l => l.id === id)?.name || '—') : null }
const period = ref('month'), focusDate = ref(today)
const agendaHeading = ref(null)
const venueFilter = ref(''), listingFilter = ref(''), kindFilter = ref('')
const visibleListings = computed(() => listings.value.filter(l => !venueFilter.value || l.location_id === venueFilter.value))
const listingOverrideDates = computed(() => new Set(listingFilter.value
  ? days.value.filter(d => d.listing_id === listingFilter.value).map(d => d.date)
  : []))
const filteredDays = computed(() => days.value.filter(d =>
  (!venueFilter.value || d.location_id === venueFilter.value) &&
  (!listingFilter.value || (d.location_id === listings.value.find(l => l.id === listingFilter.value)?.location_id && (!d.listing_id || d.listing_id === listingFilter.value))) &&
  (!kindFilter.value || (d.is_closed ? 'off' : 'custom') === kindFilter.value)))
const dateLimit = ref(10)
const monthKey = computed(() => fmtDate(new Date(calYear.value, calMonth.value, 1)).slice(0,7))
const agendaDates = computed(() => Object.keys(eventsByDate.value).filter(date => {
  if (period.value === 'day') return calendarSelection.value.includes(date)
  if (period.value === 'month') return date.startsWith(monthKey.value)
  return period.value === 'past' ? date < today : date >= today
}).sort((a,b) => period.value === 'past' ? b.localeCompare(a) : a.localeCompare(b)))
const agendaCount = computed(() => agendaDates.value.reduce((total,date) => total + eventsOn(date).length, 0))
watch([period, monthKey, venueFilter, listingFilter, kindFilter], () => { dateLimit.value = 10 })
const selectedRowIds = ref([])
const bulkRows = ref(null)
const visibleRows = computed(() => agendaDates.value.slice(0,dateLimit.value).flatMap(date => eventsOn(date)))
const selectedRows = computed(() => visibleRows.value.filter(row => selectedRowIds.value.includes(row.id)))
const allVisibleSelected = computed(() => visibleRows.value.length > 0 && visibleRows.value.every(row => selectedRowIds.value.includes(row.id)))
function toggleVisible(checked) { selectedRowIds.value = checked ? visibleRows.value.slice(0,500).map(row => row.id) : [] }
function editSelected() {
  bulkRows.value = selectedRows.value.map(row => ({...row, target:listingName(row.listing_id) || locationName(row.location_id), place:row.listing_id ? locationName(row.location_id) : 'Entire venue'}))
}
async function bulkSaved(count) {
  bulkRows.value = null; selectedRowIds.value = []
  pushToast('Updated ' + count + ' schedule changes.', 'success')
  await load()
}
async function deleteSelected() {
  if (clearing.value || !selectedRows.value.length) return
  const ids = selectedRows.value.map(row => row.id)
  if (!(await askConfirm({title:'Delete ' + ids.length + ' selected changes?',message:'Only these selected schedule changes will be removed. Remaining venue and listing rules will apply. Existing bookings are kept.',confirmText:'Delete ' + ids.length + ' changes'}))) return
  clearing.value = true
  try {
    const res = await clearSpecialDays(ids)
    if (!res.success) throw new Error(firstError(res, 'Could not delete the selected changes.'))
    selectedRowIds.value = []
    pushToast('Deleted ' + ids.length + ' schedule changes.', 'success')
    await load()
  } catch(e) { pushToast(e.message, 'error') } finally { clearing.value = false }
}
function changeVenue() { listingFilter.value = '' }
function focusDay(date) {
  const dt = parseDateLocal(date)
  calendarSelection.value = [date]; calendarAnchor.value = date
  focusDate.value = date; calYear.value = dt.getFullYear(); calMonth.value = dt.getMonth(); period.value = 'day'
}
function openCalendarDate(date, event) {
  if (event?.shiftKey && calendarAnchor.value) {
    const from = [calendarAnchor.value,date].sort()[0], through = [calendarAnchor.value,date].sort()[1]
    const dates = new Set(calendarSelection.value)
    for (let d = parseDateLocal(from); fmtDate(d) <= through; d.setDate(d.getDate()+1)) dates.add(fmtDate(d))
    calendarSelection.value = [...dates].sort()
  } else {
    const dates = new Set(period.value === 'day' ? calendarSelection.value : [])
    dates.has(date) ? dates.delete(date) : dates.add(date)
    calendarSelection.value = [...dates].sort()
    calendarAnchor.value = date
  }
  focusDate.value = date
  period.value = calendarSelection.value.length ? 'day' : 'month'
}
function clearCalendarSelection() { calendarSelection.value=[];calendarAnchor.value='';period.value='month' }
function changeMonth(offset) {
  const dt = new Date(calYear.value, calMonth.value + offset, 1)
  calYear.value = dt.getFullYear(); calMonth.value = dt.getMonth()
  if (!calendarSelection.value.length) period.value = 'month'
}

// ── calendar grid ─────────────────────────────────────────────────────────────
const calDays = computed(() => calendarMonth(calYear.value, calMonth.value))
const eventsByDate = computed(() => {
  const map = {}
  for (const d of filteredDays.value) (map[d.date] ||= []).push(d)
  for (const entries of Object.values(map)) entries.sort((a,b) =>
    locationName(a.location_id).localeCompare(locationName(b.location_id)) ||
    (listingName(a.listing_id) || '').localeCompare(listingName(b.listing_id) || '') || a.name.localeCompare(b.name))
  return map
})
watch(visibleRows, rows => {
  const ids = new Set(rows.map(row => row.id))
  selectedRowIds.value = selectedRowIds.value.filter(id => ids.has(id))
})
function eventsOn(date) { return eventsByDate.value[date] || [] }
function countKind(date, closed) { return eventsOn(date).filter(d => d.is_closed === closed).length }


// ── listing selector ───────────────────────────────────────────────────────────
// Both types scope to the whole venue (blank listing) or one listing inside it.
const listingsForLocation = computed(() => listings.value.filter(l => l.location_id === form.value.location_id))

// Custom hours must be a real window.
// (close 12:00 AM = midnight at the END of the day, so it's a valid window end)
const timeInvalid = computed(() => {
  if (form.value.type !== 'custom') return false
  const windows = [...form.value.windows].sort((a,b) => a.open_time.localeCompare(b.open_time))
  return !windows.length || windows.some((w, i) => !w.open_time || !w.close_time ||
    endMinutes(w.close_time) <= toMinutes(w.open_time) || (i && endMinutes(windows[i-1].close_time) > toMinutes(w.open_time)))
})
function addWindow() { form.value.windows.push({ open_time: '', close_time: '' }); markDirty() }
const existingMatches = computed(() => {
  if (editing.value && form.value.location_id === editing.value.location_id &&
      (form.value.listing_id || null) === editing.value.listing_id) return []
  return days.value.filter(d => d.id !== editing.value?.id && chosenDates.value.includes(d.date) &&
    (selectedListings.value.length ? selectedListings.value.includes(d.listing_id)
      : selectedVenues.value.includes(d.location_id) && !d.listing_id))
})
const priceInvalid = computed(() => {
  if (form.value.type !== 'custom') return false
  if (form.value.priceMode === 'flat') return form.value.custom_price === '' ||
    !Number.isFinite(Number(form.value.custom_price)) || Number(form.value.custom_price) < 0
  if (form.value.priceMode === 'percent') {
    const p = Number(form.value.pct)
    return !Number.isFinite(p) || p === 0 || p < -99
  }
  return false
})
const saveProblem = computed(() => {
  if (pickingRange.value) return 'Finish selecting the range or cancel it.'
  if (!chosenDates.value.length) return 'Choose at least one date.'
  if (!selectedVenues.value.length) return 'Choose a venue to continue.'
  if (existingMatches.value.length) return 'A schedule change already exists for this selection.'
  if (timeInvalid.value) return 'Opening windows must have a start and end time and cannot overlap.'
  if (priceInvalid.value) return form.value.priceMode === 'flat' ? 'Enter a price of zero or more.' : 'Enter a non-zero adjustment of −99% or higher.'
  return ''
})
const previewMonths = computed(() => groupCalendarDates(chosenDates.value))
const previewTargets = computed(() => {
  const picked = new Set(selectedListings.value)
  const groups = selectedVenues.value.map(id => ({
    id, name: locationName(id), listings: listings.value.filter(l => l.location_id === id && picked.has(l.id)),
  }))
  return picked.size ? groups.filter(group => group.listings.length) : groups
})
const priceSummary = computed(() => {
  if (form.value.priceMode === 'keep') return 'Saved window prices'
  if (form.value.priceMode === 'none') return 'Usual listing prices'
  if (priceInvalid.value) return 'Price incomplete'
  return form.value.priceMode === 'flat' ? form.value.custom_price + ' per slot in listing currency'
    : (Number(form.value.pct) > 0 ? '+' : '') + form.value.pct + '% on listing prices'
})
const previewWindows = computed(() => [...form.value.windows].filter(w => w.open_time && w.close_time).sort((a,b) => a.open_time.localeCompare(b.open_time)))
const submitLabel = computed(() => editing.value ? 'Save changes' : form.value.type === 'holiday' ? 'Save closure' : 'Save custom hours')
// ── open configure (from page selection) ──────────────────────────────────────
function openConfigure(type = 'holiday', date) {
  const dates = date ? [date] : period.value === 'day' ? calendarSelection.value : []
  const selected = dates[0] || ''
  pickerStart.value = selected || (period.value === 'month' && !today.startsWith(monthKey.value) ? monthKey.value + '-01' : today)
  chosenDates.value = [...dates]
  pickingRange.value = false
  editing.value = null
  const listing = listings.value.find(l => l.id === listingFilter.value)
  const venue = listing?.location_id || venueFilter.value || (locations.value.length === 1 ? locations.value[0].id : '')
  selLocIds.value = venue ? [venue] : []
  selListingIds.value = listing ? [listing.id] : []
  form.value = { ...defaultForm(), type }
  saveError.value = ''
  clearDirty()
  showModal.value = true
}
function openEdit(d) {
  editing.value = d
  const mult = Number(d.price_multiplier)
  form.value = {
    name: d.name,
    type: d.type === 'custom' || (d.open_time && !d.is_closed) ? 'custom' : 'holiday',
    location_id: d.location_id || '',
    listing_id: d.listing_id || '',
    windows: d.windows.length ? d.windows.map(w => ({...w})) : defaultForm().windows,
    priceMode: d.windows.some(w => w.price != null && w.price !== d.day_price) ? 'keep' :
      (d.day_price ?? d.custom_price) != null ? 'flat' : (Number.isFinite(mult) && mult > 0 && mult !== 1 ? 'percent' : 'none'),
    custom_price: d.custom_price != null ? String(d.custom_price) : '',
    pct: Number.isFinite(mult) && mult > 0 && mult !== 1 ? String(Number(((mult - 1) * 100).toFixed(2))) : '',
  }
  const dt = parseDateLocal(d.date)
  calYear.value = dt.getFullYear(); calMonth.value = dt.getMonth()
  chosenDates.value = [d.date]
  pickingRange.value = false
  saveError.value = ''
  clearDirty()
  showModal.value = true
}
async function editExisting() {
  const match = existingMatches.value[0]
  if (match && await confirmDiscardIfDirty()) openEdit(match)
}
function closeModal() { clearDirty(); showModal.value = false; editing.value = null }
async function requestClose() { if (!saving.value && await confirmDiscardIfDirty()) closeModal() }

// ── save ──────────────────────────────────────────────────────────────────────
async function save() {
  if (saving.value) return
  if (saveProblem.value) return
  const dates = [...chosenDates.value]
  saveError.value = ''
  saving.value = true
  try {
    // OPTIONAL pricing override (custom days only): flat price, ±% on the
    // listing's resolved price, or none (listing base & dynamic pricing apply).
    const keepPrices = form.value.type === 'custom' && form.value.priceMode === 'keep'
    const pricing = keepPrices
      ? { custom_price: editing.value.day_price, price_multiplier: Number(editing.value.price_multiplier) || 1 }
      : form.value.type === 'custom' && form.value.priceMode === 'flat'
        ? { custom_price: Number(form.value.custom_price), price_multiplier: 1 }
        : { custom_price: null, price_multiplier: form.value.type === 'custom' && form.value.priceMode === 'percent'
            ? Number((1 + Number(form.value.pct) / 100).toFixed(4)) : 1 }
    const base = {
      name: form.value.name.trim() || (form.value.type === 'holiday' ? 'Closure' : 'Custom hours'),
      type: form.value.type === 'custom' ? 'custom' : 'holiday',
      location_id: form.value.location_id,
      listing_id: form.value.listing_id || null,
      is_closed: form.value.type === 'holiday',
      ...(form.value.type === 'custom' ? { windows: form.value.windows.map(w => ({
        open_time: w.open_time, close_time: w.close_time,
        ...(keepPrices ? {price:w.price, currency:w.currency} : {}),
      })) } : {}),
      ...pricing,
    }
    let res
    if (editing.value) {
      res = await updateSpecialDay(editing.value.id, { ...base, date: dates[0] })
    } else if (selListingIds.value.length) {
      // Listing-specific rows: one per (listing × date); each row carries its
      // listing's own venue so precedence resolves correctly.
      const rows = []
      for (const lid of selListingIds.value) {
        const locId = listings.value.find(l => l.id === lid)?.location_id
        if (!locId) continue
        for (const date of dates) rows.push({ ...base, location_id: locId, listing_id: lid, date })
      }
      res = await createSpecialDays(rows, { createOnly: true })
    } else {
      // Venue-wide rows: one per selected venue and date.
      const rows = []
      for (const locId of selLocIds.value)
        for (const date of dates) rows.push({ ...base, location_id: locId, listing_id: null, date })
      res = await createSpecialDays(rows, { createOnly: true })
    }
    if (!res.success) throw new Error(firstError(res, 'Could not save the special day.'))
    clearDirty()
    pushToast(editing.value ? 'Schedule change updated' : 'Schedule change saved', 'success')
    focusDay(dates[0])
    if (kindFilter.value && (form.value.type === 'holiday' ? 'off' : 'custom') !== kindFilter.value) kindFilter.value = ''
    closeModal()
    await load()
  } catch (e) {
    saveError.value = e?.message || 'Could not save this schedule change.'
  } finally { saving.value = false }
}
async function remove(day) {
  if (!(await askConfirm({
    title: 'Remove this schedule change?',
    message: [day.name, displayDate(day.date), locationName(day.location_id), listingName(day.listing_id) || 'Entire venue'].join(' · '),
    confirmText: 'Remove change',
  }))) return
  const res = await deleteSpecialDay(day.id)
  if (!res.success) { pushToast(firstError(res, 'Could not remove the change.'), 'error'); return }
  pushToast('Schedule change removed', 'success')
  await load()
}

function priceBadge(d) {
  if (d.is_closed) return ''
  if (d.windows.some(w => w.effectivePrice !== d.windows[0]?.effectivePrice)) return 'Prices vary by window'
  if (d.custom_price != null) return `Flat ${Number(d.custom_price)} per slot`
  const m = Number(d.price_multiplier)
  if (Number.isFinite(m) && m > 0 && m !== 1) return `${m > 1 ? '+' : ''}${Math.round((m - 1) * 100)}%`
  return ''
}
</script>

<template>
  <div class="page">
    <div class="page-header">
      <div><h1 class="page-title">Schedule exceptions</h1>
        <p class="page-subtitle">One-off closures, opening hours and prices for venue bookings.</p></div>
      <button class="btn btn-primary" :disabled="loading || !!loadError || !locations.length" @click="openConfigure()"><Plus :size="16"/> Add change</button>
    </div>
    <nav class="schedule-scope" aria-label="Schedule type">
      <span aria-current="page"><CalendarDays :size="16"/>Venue bookings</span>
      <RouterLink v-if="canViewMembershipCalendar" to="/membership-calendar"><Users :size="16"/>Membership classes <ArrowUpRight :size="14"/></RouterLink>
    </nav>
    <div v-if="loading" class="sd-state" role="status">Loading schedule…</div>
    <div v-else-if="loadError" class="sd-state" role="alert">{{loadError}} <button class="btn btn-secondary" @click="load">Try again</button></div>
    <template v-else>
      <div class="schedule-filters">
        <ListFilter :size="18" aria-hidden="true"/>
        <div class="schedule-filter"><span>Venue</span><PickerSelect v-model="venueFilter" aria-label="Filter by venue" searchable :options="[{value:'',label:'All venues'}, ...venueOptions]" @update:model-value="changeVenue"/></div>
        <div class="schedule-filter"><span>Listing</span><PickerSelect v-model="listingFilter" aria-label="Filter by listing" searchable :options="[{value:'',label:'All listings'}, ...visibleListings.map(l=>({value:l.id,label:l.name,sub:locationName(l.location_id)}))]" @update:model-value="listingFilter && (venueFilter = listings.find(l => l.id === listingFilter)?.location_id || '')"/></div>
        <div class="schedule-filter"><span>Change type</span><PickerSelect v-model="kindFilter" aria-label="Filter by change type" searchable :options="[{value:'',label:'All changes'},{value:'off',label:'Closures'},{value:'custom',label:'Custom hours'}]"/></div>
        <button v-if="venueFilter || listingFilter || kindFilter" class="sd-link" @click="venueFilter = listingFilter = kindFilter = ''">Reset filters</button>
      </div>
      <div class="schedule-layout">
        <section class="schedule-calendar" aria-label="Schedule calendar">
          <header><h2>{{ MONTH_NAMES[calMonth] }} {{ calYear }}</h2><div>
            <button class="nav-day" aria-label="Previous month" @click="changeMonth(-1)"><ChevronLeft :size="16"/></button>
            <button class="nav-day" aria-label="Next month" @click="changeMonth(1)"><ChevronRight :size="16"/></button>
          </div></header>
          <div class="month-grid"><span v-for="dow in DOW_SHORT" :key="dow" class="weekday">{{dow}}</span>
            <button v-for="cell in calDays" :key="cell.date" class="day-cell" :class="{outside:!cell.inMonth,current:cell.date===today}"
              :aria-label="displayDate(cell.date) + ', ' + eventsOn(cell.date).length + ' changes'"
              :aria-current="cell.date===today?'date':undefined" :aria-pressed="period==='day' && calendarSelection.includes(cell.date)" @click="openCalendarDate(cell.date,$event)">
              <span>{{parseDateLocal(cell.date).getDate()}}</span>
              <span class="markers" aria-hidden="true"><i v-if="countKind(cell.date,true)" class="closure-dot"></i><i v-if="countKind(cell.date,false)" class="hours-dot"></i></span>
            </button>
          </div>
          <div class="calendar-selection"><span>{{calendarSelection.length ? calendarSelection.length + ' dates selected' : 'Click dates to select · Shift-click for a range'}}</span><button v-if="calendarSelection.length" class="sd-link" @click="clearCalendarSelection">Clear</button></div>
          <footer><span><i class="closure-dot"></i>Closure</span><span><i class="hours-dot"></i>Custom hours</span><button class="sd-link" @click="focusDay(today)">Today</button></footer>
        </section>
        <section class="schedule-agenda" aria-label="Schedule changes">
          <header class="agenda-head"><div><h2 ref="agendaHeading" tabindex="-1">{{period === 'day' ? (calendarSelection.length === 1 ? displayDate(calendarSelection[0]) : calendarSelection.length + ' selected dates') : period === 'month' ? MONTH_NAMES[calMonth] + ' schedule' : period === 'past' ? 'Past changes' : 'Upcoming changes'}}</h2>
            <span>{{agendaCount}} schedule change{{agendaCount === 1 ? '' : 's'}}</span></div>
            <div class="agenda-controls"><button class="btn btn-primary btn-sm" @click="openConfigure()"><Plus :size="14"/> Add change</button>
              <select v-model="period" aria-label="Dates to show"><option v-if="calendarSelection.length" value="day">Selected dates</option><option value="month">This calendar month</option><option value="upcoming">All upcoming</option><option value="past">Past changes</option></select></div>
          </header>
          <div v-if="visibleRows.length" class="agenda-selection" :class="{active:selectedRows.length}">
            <label><input type="checkbox" :checked="allVisibleSelected" :indeterminate="selectedRows.length>0 && !allVisibleSelected" :disabled="clearing" @change="toggleVisible($event.target.checked)" aria-label="Select visible schedule changes"/><span>{{selectedRows.length ? selectedRows.length + ' selected' : 'Select visible changes'}}</span></label>
            <template v-if="selectedRows.length"><button class="btn btn-secondary btn-sm" :disabled="clearing" @click="editSelected"><Edit2 :size="14"/> Edit selected</button><button class="btn btn-secondary btn-sm" :disabled="clearing" @click="deleteSelected"><Trash2 :size="14"/> Delete selected</button><button class="sd-link" :disabled="clearing" @click="selectedRowIds=[]">Clear selection</button></template>
          </div>
          <section v-for="date in agendaDates.slice(0,dateLimit)" :key="date" class="agenda-day" :aria-label="displayDate(date)">
            <header v-if="period!=='day' || calendarSelection.length > 1"><button class="day-heading" @click="focusDay(date)"><CalendarDays :size="15"/>{{displayDate(date)}}</button>
              <button class="btn btn-primary btn-sm" :aria-label="'Add change on ' + displayDate(date)" @click="openConfigure('holiday',date)"><Plus :size="14"/> Add change</button></header>
            <article v-for="d in eventsOn(date)" :key="d.id" class="schedule-row" :class="{selected:selectedRowIds.includes(d.id)}">
              <input class="row-select" type="checkbox" v-model="selectedRowIds" :value="d.id" :disabled="clearing || (selectedRowIds.length>=500 && !selectedRowIds.includes(d.id))" :aria-label="'Select ' + (d.name || 'change') + ' at ' + (listingName(d.listing_id)||locationName(d.location_id)) + ' on ' + d.date"/>
              <div class="kind-icon" :class="{closed:d.is_closed}"><component :is="d.is_closed ? CalendarX : CalendarClock" :size="18"/></div>
              <div class="entry-main"><strong>{{listingName(d.listing_id) || locationName(d.location_id)}}</strong>
                <span class="entry-place"><component :is="d.listing_id ? MapPin : Layers" :size="13"/>{{d.listing_id ? locationName(d.location_id) : 'Entire venue'}}</span>
                <span v-if="d.name" class="schedule-entry-label">{{d.name}}</span>
                <small v-if="!d.listing_id && listingOverrideDates.has(date)" class="entry-precedence">The selected listing has its own schedule on this date.</small></div>
              <div class="entry-hours"><span class="kind-tag" :class="{closed:d.is_closed}">{{d.is_closed ? 'Closed all day' : 'Custom hours'}}</span>
                <span v-for="(w,index) in d.windows" :key="index">{{fmtRange12(w.open_time,w.close_time)}}</span><small v-if="priceBadge(d)">{{priceBadge(d)}}</small></div>
              <div class="row-actions"><button class="edit-change" :aria-label="'Edit ' + d.name + ' at ' + (listingName(d.listing_id)||locationName(d.location_id))" @click="openEdit(d)"><Edit2 :size="13"/> Edit</button>
                <button class="remove-change" :aria-label="'Remove ' + d.name + ' at ' + (listingName(d.listing_id)||locationName(d.location_id))" @click="remove(d)"><Trash2 :size="14"/></button></div>
            </article>
          </section>
          <div v-if="!agendaDates.length" class="agenda-empty"><CalendarDays :size="26"/><h3>No schedule changes here</h3><p>Choose another date or add a closure or custom hours.</p>
            <button class="btn btn-primary" :disabled="!locations.length" @click="openConfigure()"><Plus :size="14"/> Add change</button></div>
          <footer class="agenda-footer"><button v-if="agendaDates.length > dateLimit" class="sd-link" @click="dateLimit += 10">Show more dates</button>
            <button v-if="days.length" class="sd-link manage-clear" @click="openClear()"><Trash2 :size="13"/> Bulk remove…</button></footer>
        </section>
      </div>
    </template>

    <ScheduleBulkEditor v-if="bulkRows" :rows="bulkRows" @close="bulkRows=null" @saved="bulkSaved"/>

    <!-- ═══════════════ CONFIGURE MODAL ═══════════════════════════════════ -->
    <div v-if="showModal" class="modal-backdrop" @click.self="requestClose">
      <section class="modal change-editor" role="dialog" aria-modal="true" aria-labelledby="schedule-editor-title" v-dialog="requestClose">
        <header class="ce-header">
          <span class="ce-header-icon"><CalendarDays :size="23"/></span>
          <h2 id="schedule-editor-title">{{ editing ? 'Edit schedule change' : 'Add schedule change' }}</h2>
          <button class="btn-icon" type="button" aria-label="Close" @click="requestClose"><X :size="18"/></button>
        </header>

        <div class="ce-body">
          <fieldset class="ce-fields" :disabled="saving" @input="markDirty" @change="markDirty">
            <section class="ce-section">
              <h3 id="change-kind">What’s changing?</h3>
              <div class="ce-kinds" role="group" aria-labelledby="change-kind">
                <button v-for="kind in changeKinds" :key="kind.value" type="button" :aria-pressed="form.type===kind.value"
                  :class="['ce-kind',kind.value]" @click="form.type=kind.value; markDirty()">
                  <span class="ce-kind-icon"><component :is="kind.value==='holiday' ? CalendarX : CalendarClock" :size="19"/></span>
                  <span><strong>{{kind.title}}</strong><small>{{kind.description}}</small></span>
                  <span class="ce-choice-dot" aria-hidden="true"></span>
                </button>
              </div>
            </section>

            <section class="ce-section">
              <div class="ce-section-head"><h3>Dates</h3>
                <span v-if="!editing" class="ce-date-count" role="status">{{chosenDates.length}} selected</span>
              </div>
              <p v-if="editing" class="ce-fixed-date"><CalendarDays :size="16"/>{{displayDate(chosenDates[0])}}</p>
              <ScheduleDatePicker v-else v-model="chosenDates" v-model:picking-range="pickingRange"
                :initial-date="pickerStart" @update:model-value="markDirty"/>
            </section>

            <section class="ce-section">
              <h3>Where does it apply?</h3>
              <label v-if="editing">Venue
                <select v-model="form.location_id" @change="form.listing_id=''">
                  <option value="" disabled>Choose a venue</option><option v-for="v in locations" :key="v.id" :value="v.id">{{v.name}}</option>
                </select>
              </label>
              <div v-else class="ce-field"><span>Venues</span>
                <MultiSelect v-model="selLocIds" placeholder="Choose venues" :options="venueOptions" @update:modelValue="markDirty"/>
              </div>
              <label v-if="editing"><span>Listing <small class="ce-optional">Optional</small></span>
                <select v-model="form.listing_id" :disabled="!form.location_id">
                  <option value="">Whole venue</option>
                  <option v-for="l in listingsForLocation" :key="l.id" :value="l.id">{{l.name}}</option>
                </select>
              </label>
              <div v-else class="ce-field"><span>Venue booking listings <small class="ce-optional">Optional</small></span>
                <MultiSelect v-model="selListingIds" placeholder="Choose listings" :disabled="!selectedVenues.length" :options="listingOptions" @update:modelValue="markDirty"/>
              </div>
              <p class="ce-note">Leave empty for all venue bookings. Manage membership class cancellations in the <RouterLink v-if="canViewMembershipCalendar" to="/membership-calendar">class calendar</RouterLink><span v-else>class calendar</span>.</p>
              <div v-if="conflictCount" class="ce-notice"><AlertTriangle :size="16"/>
                <div><strong>{{conflictCount}} existing booking{{conflictCount===1?'':'s'}}</strong> in this selection. Existing bookings stay scheduled. <router-link to="/bookings">Review bookings</router-link></div>
              </div>
              <div v-if="existingMatches.length" class="ce-notice"><Info :size="16"/>
                <div>{{existingMatches.length}} saved change{{existingMatches.length===1?' already covers':'s already cover'}} this selection.
                  <button v-if="!editing && existingMatches.length===1" type="button" class="sd-link" @click="editExisting">Edit existing change</button></div>
              </div>
            </section>

            <section v-if="form.type==='custom'" class="ce-section">
              <h3>Opening hours</h3>
              <div v-for="(w,index) in form.windows" :key="index" class="ce-window">
                <label>Opens at<input type="time" v-model="w.open_time" :aria-label="'Opening time '+(index+1)"/></label>
                <label>Closes at<input type="time" v-model="w.close_time" :aria-label="'Closing time '+(index+1)"/></label>
                <button v-if="form.windows.length>1" type="button" class="remove-change" :aria-label="'Remove window '+(index+1)" @click="form.windows.splice(index,1); markDirty()"><Trash2 :size="15"/></button>
                <small v-if="form.priceMode==='keep' && w.effectivePrice!=null">{{w.currency?.toUpperCase()}} {{w.effectivePrice}} per slot</small>
              </div>
              <button type="button" class="sd-link" @click="addWindow"><Plus :size="14"/> Add time window</button>
              <label>Slot pricing<select v-model="form.priceMode">
                <option v-if="editing?.windows.some(w => w.price != null && w.price !== editing.day_price)" value="keep">Keep saved window prices</option>
                <option value="none">Use listing prices</option><option value="flat">Set a price per slot</option><option value="percent">Adjust listing prices by a percentage</option>
              </select></label>
              <label v-if="form.priceMode==='flat'">Price per slot (listing currency)<input v-model="form.custom_price" type="number" min="0" step="0.01"/></label>
              <label v-if="form.priceMode==='percent'">Price adjustment (%)<input v-model="form.pct" type="number" min="-99" step="0.01" placeholder="e.g. −20 or 25"/></label>
            </section>

            <section class="ce-section ce-name"><label for="schedule-name">Calendar label <span>Optional</span></label>
              <input id="schedule-name" v-model="form.name" aria-label="Calendar label" maxlength="500" placeholder="e.g. Court maintenance"/>
            </section>
          </fieldset>

          <aside ref="previewPanel" tabindex="-1" class="ce-review" aria-label="Schedule preview">
            <h3>Schedule preview</h3>
            <div class="ce-summary">
              <div class="ce-summary-kind" :class="form.type">
                <component :is="form.type==='holiday' ? CalendarX : CalendarClock" :size="22" aria-hidden="true"/>
                <div><strong>{{form.type==='holiday' ? 'Closed all day' : 'Custom opening hours'}}</strong>
                  <span v-if="form.name.trim()">{{form.name.trim()}}</span></div>
              </div>
              <section class="ce-summary-section">
                <h4>Dates <span>{{chosenDates.length}}</span></h4>
                <p v-if="!chosenDates.length" class="ce-placeholder">Choose dates on the calendar.</p>
                <p v-else-if="chosenDates.length===1">{{displayDate(chosenDates[0])}}</p>
                <ul v-else class="ce-months">
                  <li v-for="month in previewMonths" :key="month.key">
                    <strong>{{month.label}}</strong><span>{{month.days}}</span>
                  </li>
                </ul>
              </section>
              <section class="ce-summary-section">
                <h4>Applies to</h4>
                <p v-if="!previewTargets.length" class="ce-placeholder">Choose a venue.</p>
                <ul v-else class="ce-places">
                  <li v-for="target in previewTargets" :key="target.id">
                    <strong><MapPin :size="14" aria-hidden="true"/>{{target.name}}</strong>
                    <ul v-if="target.listings.length"><li v-for="l in target.listings" :key="l.id">{{l.name}}</li></ul>
                    <span v-else>Whole venue</span>
                  </li>
                </ul>
              </section>
              <section v-if="form.type==='custom'" class="ce-summary-section">
                <h4>Bookable hours</h4>
                <p v-if="timeInvalid" class="ce-placeholder">Check opening hours.</p>
                <ul v-else class="ce-hours">
                  <li v-for="w in previewWindows" :key="w.open_time">
                    {{fmtRange12(w.open_time,w.close_time)}}
                    <small v-if="form.priceMode==='keep' && w.effectivePrice!=null">{{w.currency?.toUpperCase()}} {{w.effectivePrice}} per slot</small>
                  </li>
                </ul>
                <h4>Slot pricing</h4><p>{{priceSummary}}</p>
              </section>
            </div>
          </aside>
        </div>
        <footer class="ce-footer">
          <span class="ce-feedback" role="status"><Info v-if="saveProblem || saveError" :size="15"/>{{saveError || saveProblem}}</span>
          <button v-if="!saveProblem && !saveError" type="button" class="sd-link ce-preview-jump" @click="previewPanel?.focus(); previewPanel?.scrollIntoView({block:'nearest'})">Preview · {{chosenDates.length}} date{{chosenDates.length===1?'':'s'}}</button>
          <div><button type="button" class="btn btn-secondary" :disabled="saving" @click="requestClose">Cancel</button>
            <button type="button" class="btn btn-primary" :disabled="saving || !!saveProblem" @click="save">{{saving ? 'Saving…' : submitLabel}}</button></div>
        </footer>
      </section>
    </div>
    <!-- ═══════════════ BULK CLEAR MODAL ═══════════════════════════════════ -->
    <div v-if="showClear" class="modal-backdrop" @click.self="showClear = false">
      <div class="modal special-modal" v-dialog="() => showClear = false">
        <div class="modal-header">
          <div class="modal-title">Clear special days</div>
          <button class="btn-icon" @click="showClear = false" aria-label="Close"><X :size="18" /></button>
        </div>
        <div class="modal-body sd-modal-body">
          <div class="field-section">
            <div class="field-label">Scope</div>
            <div class="scope-row">
              <div class="form-group" style="flex:1">
                <label class="form-label">Venue</label>
                <select v-model="cForm.location_id" @change="cForm.listing_id=''">
                  <option value="">All my venues</option>
                  <option v-for="l in locations" :key="l.id" :value="l.id">{{ l.name }}</option>
                </select>
              </div>
              <div class="form-group" style="flex:1">
                <label class="form-label">Listing <span class="opt">optional</span></label>
                <select v-model="cForm.listing_id" :disabled="!cForm.location_id">
                  <option value="">Any listing / venue-wide</option>
                  <option v-for="l in cListings" :key="l.id" :value="l.id">{{ l.name }}</option>
                </select>
              </div>
            </div>
          </div>
          <div class="field-section">
            <div class="field-label">What to clear</div>
            <div class="sd-clear-chips">
              <button type="button" :class="{ on: cForm.type === 'all' }" @click="cForm.type = 'all'">Everything</button>
              <button type="button" :class="{ on: cForm.type === 'off' }" @click="cForm.type = 'off'">Off-days only</button>
              <button type="button" :class="{ on: cForm.type === 'custom' }" @click="cForm.type = 'custom'">Custom schedules only</button>
            </div>
          </div>
          <div class="field-section" style="border-bottom:none">
            <div class="field-label">Dates</div>
            <div class="sd-clear-chips">
              <button v-if="selDates.length" type="button" :class="{ on: cForm.dates === 'selected' }" @click="cForm.dates = 'selected'">Selected on calendar ({{ selDates.length }})</button>
              <button type="button" :class="{ on: cForm.dates === 'upcoming' }" @click="cForm.dates = 'upcoming'">All upcoming</button>
              <button type="button" :class="{ on: cForm.dates === 'range' }" @click="cForm.dates = 'range'">Date range</button>
              <button type="button" :class="{ on: cForm.dates === 'past' }" @click="cForm.dates = 'past'">Past only</button>
            </div>
            <div v-if="cForm.dates === 'range'" class="sd-qs-range" style="margin-top:10px">
              <input type="date" v-model="cForm.from" aria-label="From" />
              <span class="sd-qs-sep">→</span>
              <input type="date" v-model="cForm.to" aria-label="To" />
            </div>
          </div>
          <div class="sd-clear-preview" :class="{ none: !clearMatches.length }">
            <template v-if="clearMatches.length"><strong>{{ clearMatches.length }}</strong> schedule change{{clearMatches.length === 1 ? '' : 's'}} selected for removal.</template>
            <template v-else>Nothing matches this selection.</template>
          </div>
        </div>
        <div class="modal-footer">
          <button class="btn btn-secondary" @click="showClear = false">Cancel</button>
          <button class="btn btn-danger" :disabled="clearing || !clearMatches.length" @click="runClear">
            <Trash2 :size="15" />{{ clearing ? 'Clearing…' : `Clear ${clearMatches.length || ''}` }}
          </button>
        </div>
      </div>
    </div>

  </div>
</template>

<style scoped>
.schedule-scope{display:flex;gap:6px;margin-bottom:18px;border-bottom:1px solid var(--border)}
.schedule-scope > *{display:flex;align-items:center;gap:7px;padding:10px 14px;font-size:13px;color:var(--text-muted);border-bottom:2px solid transparent}
.schedule-scope > span{color:var(--primary-ink);border-bottom-color:var(--primary);font-weight:600}
.schedule-scope > a:hover{color:var(--primary-ink);background:var(--primary-soft)}
@media(max-width:600px){.schedule-scope > *{padding:10px 8px;font-size:12px}}

.page { max-width: 100%; overflow-x: clip; }

/* Calendar and day agenda */
.schedule-filters, .schedule-calendar, .schedule-agenda, .sd-state {
  background: var(--surface); border: 1px solid var(--border); border-radius: 12px;
}
.schedule-filters { display:flex; align-items:center; flex-wrap:wrap; gap:14px; padding:14px 18px; margin:18px 0; }
.schedule-filters > svg { color:var(--text-muted); flex:none; }
.schedule-filter { display:grid; gap:5px; min-width:0; font-size:12px; font-weight:600; }
.schedule-filter { flex:1 1 160px; max-width:330px; }

.schedule-layout { display:grid; grid-template-columns:minmax(240px,290px) minmax(0,1fr); align-items:start; gap:20px; }
.schedule-calendar { padding:16px; }
.schedule-calendar header, .agenda-head, .agenda-day > header, .schedule-calendar footer { display:flex; justify-content:space-between; align-items:center; gap:8px; }
.schedule-calendar h2, .agenda-head h2 { margin:0; font-size:17px; line-height:1.3; color:var(--text); }
.schedule-calendar header > div, .row-actions { display:flex; gap:4px; align-items:center; }
.nav-day, .remove-change, .edit-change, .sd-link { display:inline-flex; align-items:center; justify-content:center; gap:5px; border:0; border-radius:6px; cursor:pointer; font-weight:600; }
.nav-day, .remove-change { width:32px; height:32px; background:transparent; color:var(--text-muted); }
.nav-day:hover { background:var(--bg); }
.remove-change:hover { color:var(--danger-ink,#b32636); background:var(--danger-bg,#fff0f1); }
.edit-change { padding:7px 10px; background:var(--primary-soft,#edf1ff); color:var(--primary-ink,#2349b5); }
.sd-link { padding:5px 3px; background:transparent; color:var(--primary-ink,#2349b5); font-size:12px; }
.sd-link:hover, .day-heading:hover { text-decoration:underline; }
.month-grid { display:grid; grid-template-columns:repeat(7,minmax(0,1fr)); gap:2px; margin:12px 0; }
.weekday { padding:4px 0; text-align:center; color:var(--text-muted); font-size:11px; font-weight:600; }
.day-cell { position:relative; height:36px; padding:0 0 4px; border:1px solid transparent; border-radius:7px; background:transparent; color:var(--text); font-variant-numeric:tabular-nums; cursor:pointer; }
.day-cell:hover { background:var(--bg); }
.day-cell.outside { color:var(--text-muted); opacity:.65; }
.day-cell.current { border-color:var(--primary); font-weight:700; }
.day-cell[aria-pressed=true] { background:var(--primary); color:white; }
.markers { position:absolute; bottom:3px; inset-inline:0; display:flex; justify-content:center; gap:2px; }
.closure-dot, .hours-dot { display:inline-block; width:6px; height:6px; border-radius:50%; background:#cb4960; }
.hours-dot { background:#7061d3; }
.day-cell[aria-pressed=true] i { outline:1px solid white; }
.schedule-calendar footer { border-top:1px solid var(--border); padding-top:10px; flex-wrap:wrap; }
.schedule-calendar footer span { display:inline-flex; align-items:center; gap:5px; font-size:11px; color:var(--text-muted); }
.agenda-head { padding:16px 20px; }
.agenda-head h2 { scroll-margin-top:90px; }
.agenda-controls { display:flex; flex-wrap:wrap; align-items:center; gap:10px; }
.agenda-day > article:first-child { border-top:1px solid var(--border); }
.entry-precedence { color:var(--text-muted); font-size:12px; line-height:1.4; }
.agenda-head span, .entry-place, .entry-hours small, .agenda-empty p { color:var(--text-muted); font-size:12px; }
.agenda-head select { width:auto; max-width:100%; }
.agenda-day > header { padding:7px 18px; background:var(--bg); border-block:1px solid var(--border); }
.day-heading { display:inline-flex; align-items:center; gap:8px; background:none; border:0; color:var(--text); padding:4px 0; font-weight:650; font-size:13px; cursor:pointer; }
.schedule-row { display:grid; grid-template-columns:20px 34px minmax(130px,1fr) minmax(125px,.65fr) auto; gap:12px; padding:14px 18px; align-items:start; }
.schedule-row + .schedule-row { border-top:1px solid var(--border); }
.kind-icon { display:grid; place-items:center; height:32px; width:32px; border-radius:9px; background:var(--primary-soft,#eff1fe); color:var(--primary-ink,#3b4cab); }
.kind-icon.closed, .kind-tag.closed { background:var(--danger-bg,#fff1f2); color:var(--danger-ink,#af2945); }
.kind-tag { align-self:start; width:fit-content; padding:2px 7px; border-radius:5px; background:var(--primary-soft,#eff1fe); color:var(--primary-ink,#3b4cab); font-size:11px; font-weight:650; }
.entry-main, .entry-hours { display:grid; gap:4px; min-width:0; font-size:13px; overflow-wrap:anywhere; }
.entry-place { display:flex; align-items:baseline; gap:5px; }
.entry-place svg { flex:none; align-self:flex-start; margin-top:2px; }
.schedule-entry-label { color:var(--text-muted); font-size:12px; }
.agenda-empty, .sd-state { padding:28px 16px; text-align:center; }
.agenda-empty > svg { color:var(--primary); }
.agenda-empty h3 { font-size:16px; margin:8px 0 4px; }
.agenda-empty p { margin:0 0 14px; }
.agenda-footer { display:flex; justify-content:space-between; flex-wrap:wrap; gap:8px; }
.agenda-footer:not(:empty) { border-top:1px solid var(--border); padding:8px 18px; }
.manage-clear { margin-inline-start:auto; color:var(--text-muted); }
.page button:focus-visible { outline:2px solid var(--primary); outline-offset:2px; }
.sd-qs-range { display:flex; flex-wrap:wrap; gap:6px; align-items:center; }
@media (max-width:1060px) {
  .schedule-layout { grid-template-columns:minmax(215px,245px) minmax(0,1fr); gap:12px; }
  .schedule-row { grid-template-columns:20px minmax(110px,1fr) minmax(100px,.7fr) auto; gap:8px; }
  .kind-icon { display:none; }
}
@media (max-width:820px) {
  .schedule-layout { grid-template-columns:minmax(0,1fr); }
  .schedule-calendar { max-width:460px; width:100%; box-sizing:border-box; }
}
@media (max-width:560px) {
  .schedule-calendar { max-width:none; }
  .schedule-filters { padding:12px; gap:8px; }
  .schedule-filters > svg { display:none; }
  .schedule-filter { flex:1 1 130px; }
  .agenda-head, .agenda-day > header, .schedule-row { padding:12px; }
  .agenda-head { align-items:start; flex-wrap:wrap; }
  .schedule-row { grid-template-columns:20px minmax(0,1fr) auto; gap:8px; }
  .entry-hours { grid-row:2; grid-column:2/-1; display:flex; align-items:center; flex-wrap:wrap; }
  .row-actions { grid-column:3; grid-row:1; }
}
.agenda-selection { display:flex; align-items:center; flex-wrap:wrap; gap:10px; padding:10px 18px; border-top:1px solid var(--border); font-size:12px; }
.agenda-selection.active,.schedule-row.selected { background:var(--primary-soft,#eff3ff); }
.agenda-selection label { display:flex; align-items:center; gap:10px; margin-inline-end:auto; font-weight:600; }
.agenda-selection input,.row-select { width:16px; height:16px; accent-color:var(--primary); cursor:pointer; }
.row-select { margin:8px 0 0; }
.schedule-filter>span { color:var(--text); }
/* Modal */
.special-modal { max-width: 640px; width: 100%; }
.sd-modal-body { display: flex; flex-direction: column; gap: 0; }
.field-section { padding: 16px 0; border-bottom: 1px solid var(--border); }
.field-label { font-size: 12px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: .06em; margin-bottom: 10px; }
.opt { font-size: 11px; color: var(--text-muted); font-weight: 400; text-transform: none; letter-spacing: 0; margin-left: 4px; }
.scope-row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
.scope-row .form-group { min-width: 0; }
.scope-row :deep(.ms-wrap) { min-width: 0; }
@media (max-width:680px) {
  .scope-row { grid-template-columns:1fr; }
  .special-modal select, .special-modal input { font-size:16px; }
}
/* Bulk clear */
.sd-clear-chips { display: flex; flex-wrap: wrap; gap: 8px; }
.sd-clear-chips button { padding: 8px 14px; border: 1.5px solid var(--border); border-radius: 999px; background: var(--surface, #ffffff); font-size: 13px; font-weight: 600; color: var(--text); cursor: pointer; }
.sd-clear-chips button.on { border-color: var(--primary); background: var(--positive-bg, #ecfdf5); color: var(--positive-ink, #065f46); }
.sd-clear-preview { margin-top: 4px; padding: 10px 12px; border-radius: 9px; background: var(--warning-bg, #fff7ed); border: 1px solid var(--warning-border, #fed7aa); color: var(--warning-ink, #9a3412); font-size: 13px; }
.sd-clear-preview.none { background: var(--bg); border-color: var(--border); color: var(--text-muted); }

@media (max-width: 600px) {
  .sd-qs-range input { font-size: 16px; height: 44px; }
  .sd-clear-chips button { min-height: 42px; }
}
</style>
<style scoped src="./specialDayEditor.css"></style>

<style scoped>
.calendar-selection{display:flex;align-items:center;justify-content:space-between;gap:8px;font-size:11px;color:var(--text-muted);padding:10px 0;min-height:36px}
.agenda-controls .btn-primary,.agenda-day .btn-primary{white-space:nowrap;background:var(--primary);color:var(--primary-contrast,#fff)}
</style>
