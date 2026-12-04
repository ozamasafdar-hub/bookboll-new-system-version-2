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
  ChevronLeft, ChevronRight, Ban, Clock, Plus, Layers, ListFilter,
  MapPin, AlertTriangle, Info, CalendarX, CalendarClock,
} from 'lucide-vue-next'
import { useCurrentUser } from '../lib/currentUser.js'
import MultiSelect from '../components/MultiSelect.vue'

const { isSuperAdmin, isCountryAdmin, currentOwnerUserId, isProviderScoped, scopeLocations } = useCurrentUser()
const isPlatformAdmin = computed(() => isSuperAdmin.value || isCountryAdmin.value)

// ── data ──────────────────────────────────────────────────────────────────────
const days      = ref([])
const locations = ref([])
const listings  = ref([])
const showModal = ref(false)
const triedSave = ref(false)
const editing   = ref(null)
const saving    = ref(false)
const modalMode = ref('create')  // 'create' (dates preselected on page) | 'edit'
const form      = ref(defaultForm())

// Calendar state (drives the main page calendar)
const calYear   = ref(new Date().getFullYear())
const calMonth  = ref(new Date().getMonth())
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
// CREATE-mode scope: pick MANY venues, then (optionally) many listings within
// them. With venues selected, an empty listing selection means venue-wide.
const selLocIds     = ref([])
const selListingIds = ref([])
const targetLocIds = computed(() => selLocIds.value)
const venueOptions = computed(() => locations.value.map(l => ({ value: l.id, label: l.name })))
const listingOptions = computed(() => {
  const set = new Set(targetLocIds.value)
  return listings.value.filter(l => set.has(l.location_id))
    .map(l => ({ value: l.id, label: `${l.name}${selLocIds.value.length !== 1 ? ` — ${locationName(l.location_id)}` : ''}` }))
})
// Deselecting a venue prunes listings that no longer belong to the scope.
watch(selLocIds, () => {
  const set = new Set(targetLocIds.value)
  selListingIds.value = selListingIds.value.filter(id => set.has(listings.value.find(l => l.id === id)?.location_id))
}, { deep: true })

// ── quick select (rapid multi-date picking) ───────────────────────────────────
const qsFrom = ref(''); const qsTo = ref(''); const qsDows = ref([])
function toggleQsDow(d) {
  const i = qsDows.value.indexOf(d)
  if (i >= 0) qsDows.value.splice(i, 1); else qsDows.value.push(d)
}
function addQuickSelect() {
  if (!qsFrom.value || !qsTo.value || qsTo.value < qsFrom.value) {
    pushToast('Pick a valid From / To range first.', 'error'); return
  }
  const set = new Set(selDates.value)
  let added = 0
  const d = parseDateLocal(qsFrom.value); const end = parseDateLocal(qsTo.value)
  if (end.getFullYear() - d.getFullYear() > 1 || (end - d) / 86400000 > 366) {
    pushToast('Choose a range of up to one year at a time.', 'error'); return
  }
  for (; d <= end; d.setDate(d.getDate() + 1)) {
    if (qsDows.value.length && !qsDows.value.includes(d.getDay())) continue
    const iso = fmtDate(d)
    if (!set.has(iso)) { set.add(iso); added++ }
  }
  selDates.value = [...set]
  pushToast(added ? `Added ${added} date${added > 1 ? 's' : ''} to the selection.` : 'Those dates were already selected.', added ? 'success' : 'info')
}

// ── bulk clear ────────────────────────────────────────────────────────────────
const showClear = ref(false)
const clearing  = ref(false)
const cForm = ref({ location_id: '', listing_id: '', type: 'all', dates: 'upcoming', from: '', to: '' })
function openClear(preset = {}) {
  cForm.value = { location_id: venueFilter.value, listing_id: listingFilter.value, type: kindFilter.value || 'all',
    dates: period.value === 'day' ? 'selected' : period.value === 'month' ? 'range' : period.value,
    from: fmtDate(new Date(calYear.value, calMonth.value, 1)), to: fmtDate(new Date(calYear.value, calMonth.value + 1, 0)), ...preset }
  selDates.value = period.value === 'day' ? [focusDate.value] : []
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
  if (!showModal.value || !selDates.value.length) return
  const locIds = modalMode.value === 'create' ? targetLocIds.value
    : (form.value.location_id ? [form.value.location_id] : [])
  if (!locIds.length) return
  const listingIds = modalMode.value === 'create'
    ? selListingIds.value
    : (form.value.listing_id ? [form.value.listing_id] : [])
  const count = await countSpecialDayConflicts({ dates: selDates.value, locationIds: locIds, listingIds })
  if (request === conflictRequest) conflictCount.value = count
}
watch([showModal, selDates, selLocIds, selListingIds, () => form.value.location_id, () => form.value.listing_id], checkConflicts, { deep: true })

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
function fmtDate(d) {
  return `${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,'0')}-${String(d.getDate()).padStart(2,'0')}`
}
function parseDateLocal(str) { const [y,m,d] = str.split('-').map(Number); return new Date(y, m-1, d) }
function displayDate(str) { return parseDateLocal(str).toLocaleDateString('en-US', { weekday:'short', month:'short', day:'numeric', year:'numeric' }) }
function shortDate(str) { return parseDateLocal(str).toLocaleDateString('en-US', { month:'short', day:'numeric' }) }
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
  if (period.value === 'day') return date === focusDate.value
  if (period.value === 'month') return date.startsWith(monthKey.value)
  return period.value === 'past' ? date < today : date >= today
}).sort((a,b) => period.value === 'past' ? b.localeCompare(a) : a.localeCompare(b)))
const agendaCount = computed(() => agendaDates.value.reduce((total,date) => total + eventsOn(date).length, 0))
watch([period, monthKey, venueFilter, listingFilter, kindFilter], () => { dateLimit.value = 10 })
function changeVenue() { listingFilter.value = '' }
function focusDay(date) {
  const dt = parseDateLocal(date)
  focusDate.value = date; calYear.value = dt.getFullYear(); calMonth.value = dt.getMonth(); period.value = 'day'
}
async function openCalendarDate(date) {
  focusDay(date)
  if (window.matchMedia('(max-width:820px)').matches) {
    await nextTick()
    agendaHeading.value?.focus({ preventScroll:true })
    agendaHeading.value?.scrollIntoView({ block:'start' })
  }
}
function changeMonth(offset) {
  const dt = new Date(calYear.value, calMonth.value + offset, 1)
  calYear.value = dt.getFullYear(); calMonth.value = dt.getMonth(); period.value = 'month'
}

// ── calendar grid ─────────────────────────────────────────────────────────────
const calDays = computed(() => {
  const first = new Date(calYear.value, calMonth.value, 1)
  const last  = new Date(calYear.value, calMonth.value + 1, 0)
  const startDow = first.getDay()
  const grid = []
  for (let i = startDow - 1; i >= 0; i--) grid.push({ date: fmtDate(new Date(calYear.value, calMonth.value, -i)), inMonth: false })
  for (let d = 1; d <= last.getDate(); d++) grid.push({ date: fmtDate(new Date(calYear.value, calMonth.value, d)), inMonth: true })
  while (grid.length % 7 !== 0) { const p = parseDateLocal(grid[grid.length-1].date); p.setDate(p.getDate()+1); grid.push({ date: fmtDate(p), inMonth: false }) }
  return grid
})

// Map date → events (respecting the location filter)
const eventsByDate = computed(() => {
  const map = {}
  for (const d of filteredDays.value) (map[d.date] ||= []).push(d)
  for (const entries of Object.values(map)) entries.sort((a,b) =>
    locationName(a.location_id).localeCompare(locationName(b.location_id)) ||
    (listingName(a.listing_id) || '').localeCompare(listingName(b.listing_id) || '') || a.name.localeCompare(b.name))
  return map
})
function eventsOn(date) { return eventsByDate.value[date] || [] }
function countKind(date, closed) { return eventsOn(date).filter(d => d.is_closed === closed).length }

function toggleDate(date) {
  const i = selDates.value.indexOf(date)
  if (i >= 0) selDates.value.splice(i, 1)
  else selDates.value.push(date)
}
function clearSelection() { selDates.value = [] }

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
const dateMode = ref('single')
const existingMatches = computed(() => modalMode.value === 'create' ? days.value.filter(d => selDates.value.includes(d.date) &&
  (selListingIds.value.length ? selListingIds.value.includes(d.listing_id) : targetLocIds.value.includes(d.location_id) && !d.listing_id)) : [])
const priceInvalid = computed(() => {
  if (form.value.type !== 'custom') return false
  if (form.value.priceMode === 'flat') return form.value.custom_price === '' ||
    !Number.isFinite(Number(form.value.custom_price)) || Number(form.value.custom_price) < 0
  if (form.value.priceMode === 'percent') {
    const p = Number(form.value.pct)
    return !Number.isFinite(p) || p === 0 || p <= -100
  }
  return false
})
const canSave = computed(() => {
  if (modalMode.value === 'create' ? !targetLocIds.value.length : !form.value.location_id) return false
  if (timeInvalid.value || priceInvalid.value || existingMatches.value.length) return false
  if (modalMode.value === 'create' && !selDates.value.length) return false
  return true
})

// ── open configure (from page selection) ──────────────────────────────────────
function openConfigure(type = 'holiday', date) {
  const suggested = period.value === 'day' ? focusDate.value : period.value === 'month' && !today.startsWith(monthKey.value) ? monthKey.value + '-01' : today
  selDates.value = [date || suggested]
  dateMode.value = 'single'
  qsFrom.value = qsTo.value = ''; qsDows.value = []
  editing.value = null
  modalMode.value = 'create'
  const listing = listings.value.find(l => l.id === listingFilter.value)
  const venue = listing?.location_id || venueFilter.value || (locations.value.length === 1 ? locations.value[0].id : '')
  selLocIds.value = venue ? [venue] : []
  selListingIds.value = listing ? [listing.id] : []
  form.value = { ...defaultForm(), type }
  triedSave.value = false
  clearDirty()
  showModal.value = true
}
function openEdit(d) {
  editing.value = d
  modalMode.value = 'edit'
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
  selDates.value = [d.date]
  triedSave.value = false
  clearDirty()
  showModal.value = true
}
function closeModal() { clearDirty(); showModal.value = false; editing.value = null }
async function requestClose() { if (!saving.value && await confirmDiscardIfDirty()) closeModal() }

// ── save ──────────────────────────────────────────────────────────────────────
async function save() {
  if (saving.value) return
  triedSave.value = true
  if (!canSave.value) { pushToast('Please complete the highlighted required fields.', 'error'); return }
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
      res = await updateSpecialDay(editing.value.id, { ...base, date: selDates.value[0] })
    } else if (selListingIds.value.length) {
      // Listing-specific rows: one per (listing × date); each row carries its
      // listing's own venue so precedence resolves correctly.
      const rows = []
      for (const lid of selListingIds.value) {
        const locId = listings.value.find(l => l.id === lid)?.location_id
        if (!locId) continue
        for (const date of selDates.value) rows.push({ ...base, location_id: locId, listing_id: lid, date })
      }
      res = await createSpecialDays(rows, { createOnly: true })
    } else {
      // Venue-wide rows: one per selected venue and date.
      const rows = []
      for (const locId of targetLocIds.value)
        for (const date of selDates.value) rows.push({ ...base, location_id: locId, listing_id: null, date })
      res = await createSpecialDays(rows, { createOnly: true })
    }
    if (!res.success) throw new Error(firstError(res, 'Could not save the special day.'))
    clearDirty()
    pushToast(editing.value ? 'Special day updated' : `Special day${selDates.value.length > 1 ? 's' : ''} saved`, 'success')
    focusDay(selectedSorted.value[0])
    if (kindFilter.value && (form.value.type === 'holiday' ? 'off' : 'custom') !== kindFilter.value) kindFilter.value = ''
    closeModal()
    clearSelection()
    await load()
  } catch (e) {
    pushToast(e?.message || 'Could not save the special day.', 'error')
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
const selectedSorted = computed(() => selDates.value.slice().sort())
</script>

<template>
  <div class="page">
    <div class="page-header">
      <div><h1 class="page-title">Special days &amp; closures</h1>
        <p class="page-subtitle">Manage closures, opening hours and special prices by venue and listing.</p></div>
      <button class="btn btn-primary" :disabled="loading || !!loadError || !locations.length" @click="openConfigure()"><Plus :size="16"/> Add change</button>
    </div>
    <div v-if="loading" class="sd-state" role="status">Loading schedule…</div>
    <div v-else-if="loadError" class="sd-state" role="alert">{{loadError}} <button class="btn btn-secondary" @click="load">Try again</button></div>
    <template v-else>
      <div class="schedule-filters">
        <ListFilter :size="18" aria-hidden="true"/>
        <label>Venue<select v-model="venueFilter" @change="changeVenue"><option value="">All venues</option><option v-for="v in locations" :key="v.id" :value="v.id">{{v.name}}</option></select></label>
        <label>Listing<select v-model="listingFilter" @change="listingFilter && (venueFilter = listings.find(l => l.id === listingFilter)?.location_id || '')"><option value="">All listings</option><option v-for="l in visibleListings" :key="l.id" :value="l.id">{{l.name}}</option></select></label>
        <label>Change type<select v-model="kindFilter"><option value="">All changes</option><option value="off">Closures</option><option value="custom">Custom hours</option></select></label>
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
              :aria-current="cell.date===today?'date':undefined" :aria-pressed="period==='day' && focusDate===cell.date" @click="openCalendarDate(cell.date)">
              <span>{{parseDateLocal(cell.date).getDate()}}</span>
              <span class="markers" aria-hidden="true"><i v-if="countKind(cell.date,true)" class="closure-dot"></i><i v-if="countKind(cell.date,false)" class="hours-dot"></i></span>
            </button>
          </div>
          <footer><span><i class="closure-dot"></i>Closure</span><span><i class="hours-dot"></i>Custom hours</span><button class="sd-link" @click="openCalendarDate(today)">Today</button></footer>
        </section>
        <section class="schedule-agenda" aria-label="Schedule changes">
          <header class="agenda-head"><div><h2 ref="agendaHeading" tabindex="-1">{{period === 'day' ? displayDate(focusDate) : period === 'month' ? MONTH_NAMES[calMonth] + ' schedule' : period === 'past' ? 'Past changes' : 'Upcoming changes'}}</h2>
            <span>{{agendaCount}} schedule change{{agendaCount === 1 ? '' : 's'}}</span></div>
            <div class="agenda-controls"><button v-if="period==='day' && agendaDates.length" class="sd-link" @click="openConfigure('holiday',focusDate)"><Plus :size="14"/> Add change</button>
              <select v-model="period" aria-label="Dates to show"><option v-if="period === 'day'" value="day">Selected date</option><option value="month">This calendar month</option><option value="upcoming">All upcoming</option><option value="past">Past changes</option></select></div>
          </header>
          <section v-for="date in agendaDates.slice(0,dateLimit)" :key="date" class="agenda-day" :aria-label="displayDate(date)">
            <header v-if="period!=='day'"><button class="day-heading" @click="focusDay(date)"><CalendarDays :size="15"/>{{displayDate(date)}}</button>
              <button class="sd-link" :aria-label="'Add change on ' + displayDate(date)" @click="openConfigure('holiday',date)"><Plus :size="14"/> Add change</button></header>
            <article v-for="d in eventsOn(date)" :key="d.id" class="schedule-row">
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
            <button class="btn btn-secondary" :disabled="!locations.length" @click="openConfigure()"><Plus :size="14"/> Add change</button></div>
          <footer class="agenda-footer"><button v-if="agendaDates.length > dateLimit" class="sd-link" @click="dateLimit += 10">Show more dates</button>
            <button v-if="days.length" class="sd-link manage-clear" @click="openClear()"><Trash2 :size="13"/> Bulk remove…</button></footer>
        </section>
      </div>
    </template>

    <!-- ═══════════════ CONFIGURE MODAL ═══════════════════════════════════ -->
    <div v-if="showModal" class="modal-backdrop" @click.self="requestClose">
      <div class="modal special-modal" role="dialog" aria-modal="true" aria-labelledby="schedule-editor-title" v-dialog="requestClose" @input="markDirty" @change="markDirty">
        <div class="modal-header">
          <h2 class="modal-title" id="schedule-editor-title">{{ editing ? 'Edit schedule change' : 'Add schedule change' }}</h2>
          <button class="btn-icon" @click="requestClose" aria-label="Close"><X :size="18" /></button>
        </div>

        <div class="modal-body sd-modal-body">
          <div v-if="triedSave && modalMode === 'create' && !selDates.length" class="form-error-banner">
            <AlertTriangle :size="15" />Select at least one date.
          </div>
          <div v-if="editing" class="sd-dates-summary"><CalendarDays :size="15"/> {{ displayDate(selDates[0]) }}</div>
          <section v-else class="field-section date-editor">
            <div class="field-label">Apply on</div>
            <div class="date-tabs"><button :aria-pressed="dateMode==='single'" @click="dateMode='single'; selDates=[selectedSorted[0] || today]">One date</button>
              <button :aria-pressed="dateMode==='multiple'" @click="if(dateMode!=='multiple'){ dateMode='multiple'; qsFrom=qsTo=selDates[0] || today; clearSelection() }">Multiple dates</button></div>
            <label v-if="dateMode==='single'" class="single-date">Date<input type="date" :value="selDates[0]" @input="selDates=$event.target.value ? [$event.target.value] : []"/></label>
            <template v-else><div class="range-fields"><label>From<input type="date" v-model="qsFrom" @change="!qsTo && (qsTo=qsFrom)"/></label>
              <label>Through<input type="date" v-model="qsTo" :min="qsFrom"/></label></div>
              <div class="dow-buttons"><button v-for="(dow,i) in DOW_SHORT" :key="i" :aria-pressed="qsDows.includes(i)" @click="toggleQsDow(i)">{{dow}}</button></div>
              <small>Choose weekdays to repeat, or leave all weekdays clear to include every date in the range.</small>
              <button class="btn btn-secondary btn-sm" @click="addQuickSelect"><Plus :size="14"/> Add dates</button>
              <div class="chosen-dates"><strong>{{selDates.length}} selected</strong><button class="sd-link" v-if="selDates.length" @click="clearSelection">Clear selection</button>
                <div><button v-for="date in selectedSorted" :key="date" @click="toggleDate(date)" :aria-label="'Remove selected date ' + date">{{shortDate(date)}} <X :size="10"/></button></div></div>
            </template>
          </section>

          <!-- Type toggle -->
          <div class="field-section">
            <div class="field-label">Type</div>
            <div class="type-toggle">
              <button type="button" class="type-btn" :class="{ active: form.type === 'holiday' }" @click="form.type = 'holiday'">
                <Ban :size="18" />
                <div><div class="type-btn-title">Off-day (Closed)</div><div class="type-btn-sub">No bookings on these dates</div></div>
              </button>
              <button type="button" class="type-btn" :class="{ active: form.type === 'custom' }" @click="form.type = 'custom'">
                <Clock :size="18" />
                <div><div class="type-btn-title">Custom Schedule</div><div class="type-btn-sub">Different hours for the venue or one listing</div></div>
              </button>
            </div>
          </div>

          <!-- Scope -->
          <div class="field-section">
            <div class="field-label">Scope</div>
            <div v-if="modalMode === 'create'" class="scope-row">
              <div class="form-group" style="flex:1">
                <label class="form-label">Venues</label>
                <MultiSelect v-model="selLocIds" placeholder="Choose venues" :options="venueOptions" />
                <small v-if="triedSave && !selLocIds.length" class="field-error-text">Choose at least one venue.</small>
              </div>
              <div class="form-group" style="flex:1">
                <label class="form-label">
                  Listings
                  <span class="opt">optional — blank = whole venue(s)</span>
                </label>
                <MultiSelect v-model="selListingIds" placeholder="All listings (venue-wide)" :options="listingOptions" />
              </div>
            </div>
            <div v-else class="scope-row">
              <div class="form-group" style="flex:1">
                <label class="form-label">Location <span class="req">*</span></label>
                <select v-model="form.location_id" aria-label="Venue" @change="form.listing_id=''" :class="{ 'input-invalid': triedSave && !form.location_id }">
                  <option value="">Select location…</option>
                  <option v-for="l in locations" :key="l.id" :value="l.id">{{ l.name }}</option>
                </select>
                <div v-if="triedSave && !form.location_id" class="field-error-text"><AlertTriangle :size="12" />Location is required</div>
              </div>
              <div class="form-group" style="flex:1">
                <label class="form-label">
                  Listing
                  <span class="opt">optional — blank = whole venue</span>
                </label>
                <select v-model="form.listing_id" aria-label="Listing" :disabled="!form.location_id">
                  <option value="">All listings (entire venue)</option>
                  <option v-for="l in listingsForLocation" :key="l.id" :value="l.id">{{ l.name }}</option>
                </select>
              </div>
            </div>
            <div v-if="conflictCount" class="conflict-warn">
              <AlertTriangle :size="14" />
              <span><strong>{{ conflictCount }} existing booking{{ conflictCount > 1 ? 's' : '' }}</strong> on the selected date(s) in this scope. They are NOT cancelled automatically — review them on the <router-link to="/bookings">Bookings page</router-link> if these dates are closing.</span>
            </div>
            <p v-if="selLocIds.length || editing" class="scope-note">A listing’s own change takes priority over a venue-wide change on the same date.</p>
            <div v-if="existingMatches.length" class="conflict-warn" role="status"><Info :size="15"/>
              <div>{{existingMatches.length}} existing change{{existingMatches.length === 1 ? '' : 's'}} in this selection. Edit the existing schedule or choose a different date or listing.
                <button v-if="existingMatches.length === 1" class="sd-link" @click="openEdit(existingMatches[0])">Edit existing change</button></div>
            </div>
          </div>

          <div v-if="form.type === 'custom'" class="field-section">
            <div class="field-label">Opening hours</div>
            <p class="scope-note">Bookings can start and finish within any one of these windows.</p>
            <div v-for="(w,index) in form.windows" :key="index" class="window-row">
              <label>Opens at<input type="time" v-model="w.open_time" :aria-label="'Opening time ' + (index+1)"/></label>
              <label>Closes at<input type="time" v-model="w.close_time" :aria-label="'Closing time ' + (index+1)"/></label>
              <button v-if="form.windows.length > 1" class="remove-change" :aria-label="'Remove window ' + (index+1)" @click="form.windows.splice(index,1); markDirty()"><Trash2 :size="15"/></button>
              <small v-if="form.priceMode === 'keep' && w.effectivePrice != null">{{w.currency?.toUpperCase()}} {{w.effectivePrice}} per slot</small>
            </div>
            <button class="sd-link" @click="addWindow"><Plus :size="14"/> Add time window</button>
            <p v-if="triedSave && timeInvalid" class="field-error-text" role="alert">Enter an opening and closing time for each window. Windows must run forward and cannot overlap.</p>
          </div>
          <!-- OPTIONAL special pricing (custom days only) -->
          <div v-if="form.type === 'custom'" class="field-section">
            <div class="field-label">Pricing on these dates <span class="opt">optional</span></div>
            <div class="sd-price-modes">
              <button v-if="editing?.windows.some(w => w.price != null && w.price !== editing.day_price)" class="sd-pm" :class="{ active: form.priceMode === 'keep' }" @click="form.priceMode='keep'"><div class="sd-pm-t">Keep window prices</div><div class="sd-pm-s">Use the saved price for each window</div></button>
              <button type="button" class="sd-pm" :class="{ active: form.priceMode === 'none' }" @click="form.priceMode = 'none'">
                <div class="sd-pm-t">Listing pricing</div><div class="sd-pm-s">Base &amp; dynamic pricing apply as usual</div>
              </button>
              <button type="button" class="sd-pm" :class="{ active: form.priceMode === 'flat' }" @click="form.priceMode = 'flat'">
                <div class="sd-pm-t">Flat price</div><div class="sd-pm-s">Every slot costs one set price</div>
              </button>
              <button type="button" class="sd-pm" :class="{ active: form.priceMode === 'percent' }" @click="form.priceMode = 'percent'">
                <div class="sd-pm-t">Adjust by %</div><div class="sd-pm-s">Raise or discount the normal prices</div>
              </button>
            </div>
            <div v-if="form.priceMode === 'flat'" class="sd-price-input">
              <label class="form-label">Price per slot</label>
              <input type="number" min="0" step="0.01" v-model="form.custom_price" placeholder="e.g. 250"
                :class="{ 'input-invalid': triedSave && priceInvalid }" />
              <div v-if="triedSave && priceInvalid" class="field-error-text"><AlertTriangle :size="12" />Enter a price of zero or more</div>
            </div>
            <div v-else-if="form.priceMode === 'percent'" class="sd-price-input">
              <label class="form-label">Adjustment % <span class="opt">positive = surcharge, negative = discount</span></label>
              <input type="number" min="-99" max="900" step="1" v-model="form.pct" placeholder="e.g. 25 or -20"
                :class="{ 'input-invalid': triedSave && priceInvalid }" />
              <div v-if="triedSave && priceInvalid" class="field-error-text"><AlertTriangle :size="12" />Enter a non-zero % above -100</div>
            </div>
            <div class="price-keep-note">
              <Info :size="13" />
              <span v-if="form.priceMode === 'none'">Each slot uses the listing’s usual price.</span>
              <span v-else-if="form.priceMode === 'flat'">Every slot on these dates will cost <strong>{{ form.custom_price === '' ? '—' : form.custom_price }}</strong>.</span>
              <span v-else-if="form.priceMode === 'percent'">Adjust listing prices by <strong>{{ form.pct || '—' }}%</strong> on these dates.</span>
              <span v-else>Each existing window keeps its pricing.</span>
            </div>
          </div>

          <!-- Label -->
          <div class="field-section" style="border-bottom:none">
            <div class="field-label">Label <span class="opt">optional</span></div>
            <input v-model="form.name" aria-label="Label" maxlength="500" placeholder="e.g. Court maintenance or Ramadan hours" />
          </div>
        </div>

        <div class="modal-footer">
          <button class="btn btn-secondary" @click="requestClose">Cancel</button>
          <button class="btn btn-primary" :disabled="saving" @click="save">
            {{ saving ? 'Saving…' : editing ? 'Save changes' : `Apply to ${selDates.length} date${selDates.length > 1 ? 's' : ''}` }}
          </button>
        </div>
      </div>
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
.page { max-width: 100%; overflow-x: clip; }

/* Calendar and day agenda */
.schedule-filters, .schedule-calendar, .schedule-agenda, .sd-state {
  background: var(--surface); border: 1px solid var(--border); border-radius: 12px;
}
.schedule-filters { display:flex; align-items:center; flex-wrap:wrap; gap:14px; padding:14px 18px; margin:18px 0; }
.schedule-filters > svg { color:var(--text-muted); flex:none; }
.schedule-filters label, .date-editor label, .window-row label { display:grid; gap:5px; min-width:0; font-size:12px; font-weight:600; }
.schedule-filters label { flex:1 1 160px; max-width:330px; }
.schedule-filters select, .date-editor input, .window-row input { width:100%; min-width:0; }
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
.agenda-head span, .entry-place, .entry-hours small, .scope-note, .agenda-empty p, .date-editor small { color:var(--text-muted); font-size:12px; }
.agenda-head select { width:auto; max-width:100%; }
.agenda-day > header { padding:7px 18px; background:var(--bg); border-block:1px solid var(--border); }
.day-heading { display:inline-flex; align-items:center; gap:8px; background:none; border:0; color:var(--text); padding:4px 0; font-weight:650; font-size:13px; cursor:pointer; }
.schedule-row { display:grid; grid-template-columns:34px minmax(130px,1fr) minmax(125px,.65fr) auto; gap:12px; padding:14px 18px; align-items:start; }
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
.date-tabs, .dow-buttons, .chosen-dates > div, .sd-qs-range { display:flex; flex-wrap:wrap; gap:6px; align-items:center; }
.date-tabs button, .dow-buttons button, .chosen-dates > div button { background:var(--surface); color:var(--text); border:1px solid var(--border); border-radius:6px; padding:6px 10px; font-size:12px; }
.date-editor button[aria-pressed=true] { color:var(--primary-ink); background:var(--primary-soft); border-color:var(--primary); }
.date-editor { display:grid; gap:10px; }
.date-editor .field-label { margin:0; }
.date-editor .btn { justify-self:start; }
.single-date { max-width:200px; }
.range-fields, .window-row { display:grid; grid-template-columns:1fr 1fr; gap:10px; align-items:end; }
.window-row { grid-template-columns: minmax(0,1fr) minmax(0,1fr) 32px; margin-bottom:8px; }
.window-row small { grid-column:1/-1; color:var(--text-muted); }
.chosen-dates { font-size:12px; }
.chosen-dates > div { max-height:110px; overflow:auto; }
.chosen-dates > .sd-link { margin-left:10px; }
.scope-note { line-height:1.5; margin:8px 0; }
.conflict-warn svg { flex:none; }
.conflict-warn .sd-link { display:block; }
@media (max-width:1060px) {
  .schedule-layout { grid-template-columns:minmax(215px,245px) minmax(0,1fr); gap:12px; }
  .schedule-row { grid-template-columns:minmax(110px,1fr) minmax(100px,.7fr) auto; gap:8px; }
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
  .schedule-filters label { flex:1 1 130px; }
  .agenda-head, .agenda-day > header, .schedule-row { padding:12px; }
  .agenda-head { align-items:start; flex-wrap:wrap; }
  .schedule-row { grid-template-columns:minmax(0,1fr) auto; gap:8px; }
  .entry-hours { grid-row:2; grid-column:1/-1; display:flex; align-items:center; flex-wrap:wrap; }
  .row-actions { grid-column:2; grid-row:1; }
}
/* Modal */
.special-modal { max-width: 640px; width: 100%; }
.sd-modal-body { display: flex; flex-direction: column; gap: 0; }
.sd-dates-summary { display: flex; align-items: center; gap: 8px; padding: 10px 14px; background: var(--positive-bg, #ecfdf5); border: 1px solid var(--positive-border, #a7f3d0); border-radius: 9px; font-size: 13px; color: var(--positive-ink, #065f46); margin-bottom: 4px; flex-wrap: wrap; }
.sd-ds-count { font-weight: 700; }
.sd-ds-list { color: var(--positive-ink, #047857); }
.field-section { padding: 16px 0; border-bottom: 1px solid var(--border); }
.field-label { font-size: 12px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: .06em; margin-bottom: 10px; }
.opt { font-size: 11px; color: var(--text-muted); font-weight: 400; text-transform: none; letter-spacing: 0; margin-left: 4px; }
.req { font-size: 11px; color: var(--danger-ink, #dc2626); font-weight: 500; text-transform: none; letter-spacing: 0; margin-left: 4px; }
.type-toggle { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.type-btn { display: flex; align-items: flex-start; gap: 12px; padding: 14px 16px; border: 2px solid var(--border); border-radius: 10px; background: var(--surface, #ffffff); text-align: left; cursor: pointer; transition: all .15s; }
.type-btn:hover { border-color: var(--primary); background: var(--primary-soft, #f0fdfa); }
.type-btn.active { border-color: var(--primary); background: var(--primary-soft, #f0fdfa); box-shadow: 0 0 0 3px rgba(16,185,129,.12); }
.type-btn-title { font-size: 14px; font-weight: 600; }
.type-btn-sub { font-size: 12px; color: var(--text-muted); margin-top: 2px; }
.scope-row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
.scope-row .form-group { min-width: 0; }
.scope-row :deep(.ms-wrap) { min-width: 0; }
.conflict-warn { display: flex; align-items: flex-start; gap: 8px; padding: 10px 12px; background: var(--warning-bg, #fff7ed); border: 1px solid var(--warning-border, #fed7aa); border-radius: 8px; font-size: 13px; color: var(--warning-ink, #9a3412); margin-top: 10px; line-height: 1.5; }
.holiday-info { display: flex; align-items: flex-start; gap: 8px; padding: 10px 12px; background: var(--info-bg, #eff6ff); border: 1px solid var(--info-border, #bfdbfe); border-radius: 8px; font-size: 13px; color: var(--info-ink, #1e40af); margin-top: 10px; line-height: 1.5; }
.custom-schedule-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
.price-keep-note { display: flex; align-items: flex-start; gap: 8px; padding: 10px 12px; background: var(--positive-bg, #f0fdf4); border: 1px solid var(--positive-border, #bbf7d0); border-radius: 8px; font-size: 12.5px; color: var(--positive-ink, #166534); margin-top: 12px; line-height: 1.5; }
@media (max-width: 680px) {
  .type-toggle, .scope-row, .custom-schedule-grid { grid-template-columns: 1fr; }
  /* ≥16px fields stop iOS auto-zoom on focus. */
  .special-modal select, .special-modal input { font-size: 16px; }
}

/* Pricing modes */
.sd-price-modes { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; }
.sd-pm { padding: 10px 12px; border: 2px solid var(--border); border-radius: 10px; background: var(--surface, #ffffff); text-align: left; cursor: pointer; transition: all .15s; min-width: 0; }
.sd-pm:hover { border-color: var(--primary); }
.sd-pm.active { border-color: var(--primary); background: var(--primary-soft, #f0fdfa); box-shadow: 0 0 0 3px rgba(16,185,129,.12); }
.sd-pm-t { font-size: 13px; font-weight: 700; }
.sd-pm-s { font-size: 11px; color: var(--text-muted); margin-top: 2px; line-height: 1.35; }
.sd-price-input { margin-top: 12px; max-width: 280px; }
.sd-price-input input { width: 100%; box-sizing: border-box; }

/* Bulk clear */
.sd-clear-chips { display: flex; flex-wrap: wrap; gap: 8px; }
.sd-clear-chips button { padding: 8px 14px; border: 1.5px solid var(--border); border-radius: 999px; background: var(--surface, #ffffff); font-size: 13px; font-weight: 600; color: var(--text); cursor: pointer; }
.sd-clear-chips button.on { border-color: var(--primary); background: var(--positive-bg, #ecfdf5); color: var(--positive-ink, #065f46); }
.sd-clear-preview { margin-top: 4px; padding: 10px 12px; border-radius: 9px; background: var(--warning-bg, #fff7ed); border: 1px solid var(--warning-border, #fed7aa); color: var(--warning-ink, #9a3412); font-size: 13px; }
.sd-clear-preview.none { background: var(--bg); border-color: var(--border); color: var(--text-muted); }

@media (max-width: 600px) {
  .sd-price-modes { grid-template-columns: 1fr; }
  .sd-qs-range input { font-size: 16px; height: 44px; }
  .sd-clear-chips button { min-height: 42px; }
}
</style>
