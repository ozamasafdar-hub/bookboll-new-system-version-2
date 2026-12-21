<script setup>
import { ref, onMounted, onBeforeUnmount, computed, watch, nextTick } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiFetch } from '../lib/api.js'
import MembershipClassRoster from '../components/MembershipClassRoster.vue'
import MembershipWorkspaceNav from '../components/MembershipWorkspaceNav.vue'
import AdminAppDownloadButton from '../components/AdminAppDownloadButton.vue'
import { ChevronDown, Clock3, LocateFixed, Plus, CalendarCheck, MapPin, RefreshCw, GraduationCap, GripVertical, Lock } from 'lucide-vue-next'
import { useCurrentUser, activeUserId } from '../lib/currentUser.js'
import { CAP } from '../lib/permissions.js'
import BookingDetailModal from '../components/BookingDetailModal.vue'
import NewBookingDrawer from '../components/NewBookingDrawer.vue'
import CalendarToolbar from '../components/CalendarToolbar.vue'
import { calendarEventColors } from '../lib/calendarColor.js'
import { CALENDAR_GRANULARITIES, toMinutes, endMinutes, toTimeStr, fmt12, fmtRange12 } from '../lib/slots.js'
import { resolveSpecialDay } from '../lib/specialDays.js'
import { fetchCalendarDashboard } from '../lib/calendar.js'
import { CalendarX, CalendarClock } from 'lucide-vue-next'
import { createTouchReorder } from '../lib/touchReorder.js'
import { pushToast } from '../lib/toast.js'
import { bookingMinutes, compactEventTime, layoutCalendarColumn, calendarFocusMinute } from '../lib/calendarLayout.js'
import { localCalendarDate as ymd } from '../lib/calendarDate.js'

const props = defineProps({ membershipOnly: Boolean })
const route = useRoute()
const router = useRouter()
const { isProviderScoped, currentOwnerUserId, can, scopeLocations } = useCurrentUser()

const bookings  = ref([])
const listings  = ref([])
const bookingLocations = ref([])
const locationHours = ref([])   // [{location_id, day_of_week, is_open, open_time, close_time}] — for closed-slot shading
const specialDays = ref([])     // special_days rows for the shown venues (closures / custom hours)
const memberships = ref([])
const classes = ref([])
const programFilter = ref('')
const classError = ref('')
const bookingError = ref('')
const selectedClass = ref(null)
const canOpenRoster = computed(() => can(CAP.VIEW_SUBSCRIPTIONS) || can(CAP.MANAGE_SUBSCRIPTIONS))
const programById = computed(() => new Map(memberships.value.map(p => [String(p.id), p])))
function classVenueId(program) { return String(program?.venue_id || 'unassigned') }
const locations = computed(() => {
  const venues = new Map(bookingLocations.value.map(v => [String(v.id), {...v, id: String(v.id)}]))
  const programs = props.membershipOnly
    ? memberships.value.filter(p => !programFilter.value || String(p.id) === programFilter.value)
    : classEvents.value.map(e => e.program)
  for (const program of programs) {
    const id = classVenueId(program)
    if (!venues.has(id)) venues.set(id, { id, name: program?.venue_name || 'Unassigned venue' })
  }
  return [...venues.values()]
})
const viewingBookingId = ref(null)
const selectedDate = ref(ymd(new Date()))
const view = ref('day')
const loading = ref(false)
let loadVersion = 0, loadAbort

async function load() {
  const version = ++loadVersion
  loadAbort?.abort()
  loadAbort = new AbortController()
  if (!/^\d{4}-\d{2}-\d{2}$/.test(selectedDate.value)) {
    selectedDate.value = ymd(new Date())
    return
  }
  loading.value = true
  const range = visibleRangeForFetch()
  const [venue, schedule] = await Promise.all([
    props.membershipOnly ? null : fetchCalendarDashboard(range, {signal:loadAbort.signal}),
    apiFetch('/admin/membership-schedule', {query: range, signal:loadAbort.signal}),
  ])
  if (version !== loadVersion) return

  classError.value = schedule.success ? '' : (schedule.message || 'Could not load membership classes.')
  bookingError.value = venue && !venue.success ? (venue.message || 'Could not load bookings.') : ''
  classes.value = schedule.data?.sessions || []
  memberships.value = schedule.data?.programs || []
  const d = venue?.data || {}
  bookingLocations.value = d.locations || []
  listings.value = d.listings || []
  bookings.value = d.bookings || []
  locationHours.value = d.location_hours || []
  specialDays.value = d.special_days || []
  if (isProviderScoped.value && currentOwnerUserId.value) {
    bookingLocations.value = scopeLocations(bookingLocations.value)
    const ownedLocIds = new Set(bookingLocations.value.map(l => l.id))
    bookings.value = bookings.value.filter(b => ownedLocIds.has(resolvedLocationId(b)))
    listings.value = listings.value.filter(l => ownedLocIds.has(l.location_id))
  }
  loading.value = false
  await nextTick()
  scrollDayToActivity()
}

/** Visible date window for the current view (day / week / month). */
function visibleRangeForFetch() {
  if (view.value === 'week') return { from: weekDates.value[0], to: weekDates.value.at(-1) }
  if (view.value === 'month') return { from: monthDates.value[0].date, to: monthDates.value.at(-1).date }
  return { from: selectedDate.value, to: selectedDate.value }
}

// ── Quick add booking (from the "Quick Booking" button or a calendar slot) ───
const canBook = computed(() => !props.membershipOnly && can(CAP.MANAGE_BOOKINGS))
const showNewBooking = ref(false)
const presetVenueId   = ref('')
const presetListingId = ref('')
const presetDate      = ref('')
const presetStartTime = ref('')

function openQuickBooking() {
  presetVenueId.value = ''
  presetListingId.value = ''
  presetDate.value = selectedDate.value
  presetStartTime.value = ''
  showNewBooking.value = true
}
// Click an empty area of a day column → prefill venue, listing, date and the clicked time
function openSlotBooking(loc, evt) {
  if (!canBook.value) return
  const body = evt.currentTarget
  const rect = body.getBoundingClientRect()
  const offsetY = evt.clientY - rect.top
  let mins = dayBounds.value.start + Math.floor(offsetY / pxPerMin.value)
  mins = Math.round(mins / 15) * 15      // snap to 15-min boundary
  if (!isOpenAt(loc.id, mins)) {
    pushToast('This venue is closed at that time. Use “Quick Booking” to book outside opening hours.', 'error')
    return
  }
  presetVenueId.value = loc.id
  // Preselect the location's first listing as a sensible default (the user can
  // switch it in the form if the venue has several courts/listings).
  presetListingId.value = listingsOf(loc.id)[0]?.id || ''
  const slotDate = new Date(selectedDate.value + 'T12:00:00')
  slotDate.setDate(slotDate.getDate() + Math.floor(mins / 1440))
  presetDate.value = `${slotDate.getFullYear()}-${String(slotDate.getMonth()+1).padStart(2,'0')}-${String(slotDate.getDate()).padStart(2,'0')}`
  presetStartTime.value = toTimeStr(mins % 1440)
  showNewBooking.value = true
}
function onBookingSaved() {
  showNewBooking.value = false
  load()
}

function onEventClick(event) {
  if (event.session) {
    if (canOpenRoster.value) selectedClass.value = event.session
  } else viewingBookingId.value = event.id
}
function closeRoster() {
  selectedClass.value = null
  if (route.query.class) {
    const query = { ...route.query }
    delete query.class
    delete query.member
    router.replace({query})
  }
}
watch(() => [route.query.date, route.query.program, route.query.class, route.query.member], ([date, program, id]) => {
  if (/^\d{4}-\d{2}-\d{2}$/.test(date || '')) selectedDate.value = date
  if (!props.membershipOnly) return
  programFilter.value = /^\d+$/.test(program || '') ? String(program) : ''
  selectedClass.value = id && date && canOpenRoster.value ? {id, held_on: date} : null
}, {immediate: true})
onMounted(load)
onBeforeUnmount(() => { ++loadVersion; loadAbort?.abort() })
watch([currentOwnerUserId, activeUserId], () => {
  selectedClass.value = null
  viewingBookingId.value = null
  classes.value = []; memberships.value = []; bookings.value = []; bookingLocations.value = []
  listings.value = []; specialDays.value = []; locationHours.value = []
  load()
})
watch([selectedDate, view], load)

// Day-view time granularity (60 / 30 / 15 min). The grid always covers the full
// 24-hour day (00:00–24:00) so every slot is reachable; closed hours are shaded.
const dayGranularity = ref(60)
const DEFAULT_START_MIN = 0
const DEFAULT_END_MIN   = 24 * 60

const dayBounds = computed(() => {
  let start = DEFAULT_START_MIN
  let end   = DEFAULT_END_MIN
  for (const b of events.value) {
    if (b.booking_date !== selectedDate.value || !b.start_time) continue
    start = Math.min(start, Math.floor(toMinutes(b.start_time) / 60) * 60)
    end   = Math.max(end,   Math.ceil(bookingMinutes(b).end / 60) * 60)
  }
  return { start, end }
})

const daySlots = computed(() => {
  const step = dayGranularity.value
  const { start, end } = dayBounds.value
  const out = []
  for (let m = start; m < end; m += step) {
    out.push(`${String(Math.floor(m / 60)).padStart(2, '0')}:${String(m % 60).padStart(2, '0')}`)
  }
  return out
})
// kept for the week/month helpers that still reference hourly buckets
const hours = daySlots

const weekDates = computed(() => {
  const d = new Date(selectedDate.value + 'T00:00:00')
  const monday = new Date(d)
  monday.setDate(d.getDate() - ((d.getDay() + 6) % 7))
  return Array.from({ length: 7 }, (_, i) => {
    const dd = new Date(monday)
    dd.setDate(monday.getDate() + i)
    return ymd(dd)
  })
})
const monthDates = computed(() => {
  const d = new Date(selectedDate.value + 'T00:00:00')
  const year = d.getFullYear(), month = d.getMonth()
  const firstDay = new Date(year, month, 1)
  const lastDay  = new Date(year, month + 1, 0)
  const startPad = (firstDay.getDay() + 6) % 7
  const days = []
  for (let i = -startPad; i < lastDay.getDate(); i++) {
    const dd = new Date(year, month, 1 + i)
    days.push({ date: ymd(dd), inMonth: i >= 0 })
  }
  while (days.length % 7 !== 0) {
    const last = new Date(days[days.length - 1].date + 'T00:00:00')
    last.setDate(last.getDate() + 1)
    days.push({ date: ymd(last), inMonth: false })
  }
  return days
})

function listingsOf(locationId) {
  return listings.value.filter(l => l.location_id === locationId)
}
function listingById(id) {
  return listings.value.find(l => l.id === id)
}
function resolvedLocationId(booking) {
  return booking.location_id || listingById(booking.listing_id)?.location_id
}

const classEvents = computed(() => classes.value
  .filter(c => !props.membershipOnly || !programFilter.value || String(c.program_id) === programFilter.value)
  .map(session => {
    const program = programById.value.get(String(session.program_id))
    return {
      id: 'class-' + session.id + '-' + session.held_on, session, program,
      location_id: classVenueId(program), booking_date: session.held_on,
      start_time: session.starts_at, end_time: session.ends_at,
      booking_status: session.cancelled ? 'cancelled' : 'scheduled',
    }
  }))
const events = computed(() => [...bookings.value, ...classEvents.value])
const statusColors = { confirmed: '#3b82f6', completed: '#10b981', cancelled: '#94a3b8', pending: '#f59e0b' }
function eventColors(booking) {
  if (booking.session) return calendarEventColors(booking.program?.color, '#7c3aed')
  return calendarEventColors(listingById(booking.listing_id)?.booking_color, statusColors[booking.booking_status])
}

function bookingLabel(booking) {
  if (booking.session) return booking.session.name
  return listingById(booking.listing_id)?.name || '—'
}

// ── Day-view geometry ─────────────────────────────────────────────────────────
// Row height per granularity (px). Everything else is derived from this so a
// booking's block height is always proportional to its real duration.
const ROW_HEIGHTS = { 60: 64, 30: 46, 15: 34 }
const rowHeight      = computed(() => ROW_HEIGHTS[dayGranularity.value] || 64)
const pxPerMin       = computed(() => rowHeight.value / dayGranularity.value)
const dayPixelHeight = computed(() => (dayBounds.value.end - dayBounds.value.start) * pxPerMin.value)

// Widen busy venues instead of hiding individual bookings in a group.
const dayLayouts = computed(() => Object.fromEntries(locations.value.map(loc => [loc.id,
  layoutCalendarColumn(events.value.filter(b => resolvedLocationId(b) === loc.id && b.booking_date === selectedDate.value), pxPerMin.value, dayBounds.value.start)
])))
function customerLabel(b) {
  if (b.session) return b.session.cancelled ? 'Cancelled class' : 'Membership class'
  return b.customer_name || (b.customer_id ? 'Customer name unavailable' : 'Walk-in customer') }
function eventTime(b) { return fmtRange12(b.start_time, b.end_time) + (bookingMinutes(b).end > 1440 ? ' (+1 day)' : '') }

// ── Operating hours → closed-slot shading (day view) ──────────────────────────
// location_hours holds one row per weekday (0=Sun..6=Sat) with open/close times.
// For the selected date's weekday, derive each venue's OPEN intervals; everything
// else in the day is "closed" and gets shaded + blocked for quick-click booking.
const selectedDow = computed(() => new Date(selectedDate.value + 'T00:00:00').getDay())

// Venue-wide special day for the selected date (listing-specific rows don't
// re-shape a whole venue column — they surface via the header chip instead).
const locationSpecials = computed(() => {
  const out = {}
  for (const loc of locations.value) {
    const sd = resolveSpecialDay(specialDays.value, {
      date: selectedDate.value, locationId: loc.id, listingId: null,
    })
    if (sd) out[loc.id] = sd
  }
  return out
})
// Listing-scoped special days on the selected date, per venue — for the chip.
function listingSpecialsAt(locId) {
  const rows = specialDays.value.filter(r =>
    r.date === selectedDate.value && r.location_id === locId && r.listing_id)
  return [...new Set(rows.map(r => r.listing_id))]
}
// All special days on a date across the shown venues — month-view marker.
function specialsOn(date) {
  return specialDays.value.filter(r => r.date === date)
}

const openIntervalsByLoc = computed(() => {
  const map = {}
  for (const r of locationHours.value) {
    const lid = r.location_id
    if (!map[lid]) map[lid] = { configured: true, open: [] }   // this venue has hours set
    if (Number(r.day_of_week) !== selectedDow.value) continue
    if (r.is_open && r.open_time && r.close_time) {
      const s = toMinutes(r.open_time)
      let e = endMinutes(r.close_time)
      if (e <= s) e += 1440
      if (e > s) map[lid].open.push({ startM: s, endM: e })
    }
  }
  // Special days override the weekly grid for their date: an off-day shades the
  // whole column; a custom window replaces the venue's open interval(s).
  for (const loc of locations.value) {
    const sd = locationSpecials.value[loc.id]
    if (!sd) continue
    const open = sd.carryOnly ? map[loc.id]?.open : []
    if (open) map[loc.id] = { configured:true, open:sd.closed ? [] : [
      ...open, ...sd.windows.map(w => ({ startM:w.openMins, endM:w.closeMins })),
    ] }
  }
  return map
})
// Closed bands = the day minus the open intervals, per venue. A venue with NO hours
// configured at all is treated as always-open (nothing shaded).
function closedBands(locationId) {
  const info = openIntervalsByLoc.value[locationId]
  if (!info || !info.configured) return []
  const { start: dayStart, end: dayEnd } = dayBounds.value
  const ppm = pxPerMin.value
  const open = [...info.open].sort((a, b) => a.startM - b.startM)
  const bands = []
  let cursor = dayStart
  for (const iv of open) {
    const s = Math.max(iv.startM, dayStart), e = Math.min(iv.endM, dayEnd)
    if (s > cursor) bands.push({ startM: cursor, endM: s })
    cursor = Math.max(cursor, e)
  }
  if (cursor < dayEnd) bands.push({ startM: cursor, endM: dayEnd })
  return bands.map(b => ({ top: (b.startM - dayStart) * ppm, height: (b.endM - b.startM) * ppm }))
}
function isOpenAt(locationId, mins) {
  const info = openIntervalsByLoc.value[locationId]
  if (!info || !info.configured) return true
  return info.open.some(iv => mins >= iv.startM && mins < iv.endM)
}

const dayScrollEl = ref(null)

// ── Slot hover indicator (day view) — highlight only the slot under the cursor ──
const hoverCol = ref(null)      // location id currently hovered
const hoverTop = ref(0)         // px offset of the hovered slot band
const hoverClosed = ref(false)  // hovered slot falls outside operating hours
function onColHover(loc, evt) {
  if (!canBook.value) { hoverCol.value = null; return }
  const rect = evt.currentTarget.getBoundingClientRect()
  const step = dayGranularity.value
  let mins = dayBounds.value.start + Math.floor((evt.clientY - rect.top) / pxPerMin.value)
  mins = Math.floor(mins / step) * step                 // snap to the slot row
  hoverCol.value = loc.id
  hoverTop.value = (mins - dayBounds.value.start) * pxPerMin.value
  hoverClosed.value = !isOpenAt(loc.id, mins)
}
function clearColHover() { hoverCol.value = null }

// ── Per-user column order (drag-and-drop, persisted in localStorage) ──────────
// Each admin/provider user keeps their own left-to-right ordering of venue columns.
const colOrderKey = computed(() => `bb_cal_col_order_${activeUserId.value || 'anon'}`)
// Venue filter — narrows the day/week columns (a super admin sees EVERY business's
// venues otherwise). Persisted per user beside the column order.
const venueFilterKey = computed(() => `bb_${props.membershipOnly ? 'class' : 'cal'}_venue_filter_${activeUserId.value || 'anon'}`)
const venueFilter = ref([])
function loadVenueFilter() {
  try { const saved = JSON.parse(localStorage.getItem(venueFilterKey.value) || '[]'); venueFilter.value = Array.isArray(saved) ? saved.map(String) : [] }
  catch { venueFilter.value = [] }
}
watch(activeUserId, loadVenueFilter, { immediate: true })
watch(venueFilter, v => { try { localStorage.setItem(venueFilterKey.value, JSON.stringify(v)) } catch {} }, { deep: true })
// Keep the full venue filter available while narrowing to one membership.
const venueOptions = computed(() => props.membershipOnly
  ? Array.from(new Map(memberships.value.map(p => [classVenueId(p), {value: classVenueId(p), label: p.venue_name || 'Unassigned venue'}])).values())
  : locations.value.map(l => ({ value: l.id, label: l.name })))
const savedColOrder = ref([])
function loadColOrder() {
  try { savedColOrder.value = JSON.parse(localStorage.getItem(colOrderKey.value) || '[]') || [] }
  catch { savedColOrder.value = [] }
}
watch(activeUserId, loadColOrder, { immediate: true })
const orderedLocations = computed(() => {
  const base = venueFilter.value.length
    ? locations.value.filter(l => venueFilter.value.includes(l.id))
    : locations.value
  if (!savedColOrder.value.length) return base
  const byId = new Map(base.map(l => [l.id, l]))
  const out = []
  for (const id of savedColOrder.value) { const l = byId.get(id); if (l) { out.push(l); byId.delete(id) } }
  for (const l of base) if (byId.has(l.id)) out.push(l)   // new venues fall to the end
  return out
})
const hiddenClassCount = computed(() => {
  if (loading.value || classError.value || !venueFilter.value.length) return 0
  const selected = new Set(venueFilter.value.map(String))
  return classEvents.value.filter(event => !selected.has(event.location_id)).length
})
function showAllVenues() { venueFilter.value = [] }
const visibleDayBookings = computed(() => {
  const ids = new Set(orderedLocations.value.map(loc => loc.id))
  return events.value.filter(b => b.booking_date === selectedDate.value && ids.has(resolvedLocationId(b)))
})
const dayClasses = computed(() => visibleDayBookings.value.filter(b => b.session).length)
const dayBookings = computed(() => visibleDayBookings.value.length - dayClasses.value)
const dayFocusMinute = computed(() => calendarFocusMinute(visibleDayBookings.value,
  orderedLocations.value.flatMap(loc => (openIntervalsByLoc.value[loc.id]?.open || []).map(iv => iv.startM))))
const jumpHours = computed(() => daySlots.value.filter(h => h.endsWith(':00')))
function scrollDayToMinute(minute) {
  if (dayScrollEl.value && view.value === 'day') {
    dayScrollEl.value.scrollTop = Math.max(0, (minute - dayBounds.value.start) * pxPerMin.value)
  }
}
function scrollDayToActivity() { scrollDayToMinute(dayFocusMinute.value) }
function scrollToFirstBooking() {
  const first = visibleDayBookings.value.filter(b => b.start_time && b.end_time)
    .sort((a, b) => bookingMinutes(a).start - bookingMinutes(b).start)[0]
  if (!first) return
  scrollDayToMinute(Math.max(0, bookingMinutes(first).start - 30))
  const scroller = dayScrollEl.value
  const column = [...scroller.querySelectorAll('.day-col')].find(el => el.dataset.trCol === String(resolvedLocationId(first)))
  if (column) {
    const gutterWidth = scroller.querySelector('.day-gutter').getBoundingClientRect().width
    const bounds = scroller.getBoundingClientRect()
    const target = column.getBoundingClientRect()
    scroller.scrollLeft += scroller.matches(':dir(rtl)')
      ? target.right - bounds.right + gutterWidth
      : target.left - bounds.left - gutterWidth
  }
}
function jumpToTime(event) {
  scrollDayToMinute(toMinutes(event.target.value))
  event.target.value = ''
}
watch([dayGranularity, venueFilter, programFilter], () => {
  if (!loading.value) nextTick(scrollDayToActivity)
}, { deep: true })
const dragColId = ref(null)
const dragOverColId = ref(null)
function onColDragStart(loc, evt) {
  dragColId.value = loc.id
  if (evt.dataTransfer) { evt.dataTransfer.effectAllowed = 'move'; try { evt.dataTransfer.setData('text/plain', loc.id) } catch {} }
}
function onColDragOver(loc, evt) {
  if (dragColId.value == null) return
  evt.preventDefault()
  if (evt.dataTransfer) evt.dataTransfer.dropEffect = 'move'
  dragOverColId.value = loc.id
}
function onColDrop(loc) {
  const from = dragColId.value, to = loc.id
  dragColId.value = null; dragOverColId.value = null
  if (!from || from === to) return
  const ids = orderedLocations.value.map(l => l.id)
  const fromIdx = ids.indexOf(from), toIdx = ids.indexOf(to)
  if (fromIdx < 0 || toIdx < 0) return
  ids.splice(toIdx, 0, ids.splice(fromIdx, 1)[0])
  savedColOrder.value = ids
  try { localStorage.setItem(colOrderKey.value, JSON.stringify(ids)) } catch {}
}
function onColDragEnd() { dragColId.value = null; dragOverColId.value = null }
// Touch path for column reordering — HTML5 drag events never fire on touch
// screens, so the grip routes gestures through the same handlers.
const colTR = createTouchReorder({
  attr: 'data-tr-col',
  start: (e, id) => onColDragStart({ id }, e),
  over: (e, id) => onColDragOver({ id }, e),
  leave: () => { dragOverColId.value = null },
  drop: (e, id) => onColDrop({ id }),
  end: onColDragEnd,
})

function bookingsOnDay(locationId, date) {
  return events.value.filter(b =>
    resolvedLocationId(b) === locationId && b.booking_date === date
  )
}
function bookingsOnDate(date) {
  return events.value.filter(b => b.booking_date === date && orderedLocations.value.some(loc => loc.id === resolvedLocationId(b)))
}
function isToday(date) {
  return date === ymd(new Date())
}

function statusLabel(s) {
  return { confirmed: 'Confirmed', completed: 'Done', cancelled: 'Cancelled', pending: 'Pending', scheduled: 'Scheduled' }[s] || s
}

// Returns true when a booking has an outstanding / un-collected payment
function hasPendingPayment(bk) {
  if (bk.session) return false
  if (bk.booking_status === 'cancelled') return false
  if (bk.payment_method === 'payment_skipped') return false
  // payment_status values: 'paid' = done; 'deposit_paid' = partial; null/'pending' = nothing collected
  const ps = bk.payment_status
  return !ps || ps === 'pending' || ps === 'deposit_paid'
}
</script>

<template>
  <div class="page">
    <div class="page-header">
      <div>
        <h1 class="page-title">{{ membershipOnly ? 'Membership class calendar' : 'Venue calendar' }}</h1>
        <div class="page-subtitle">{{ membershipOnly ? 'Class times and attendance by venue.' : 'Bookings and membership classes by venue.' }}</div>
      </div>
      <div class="cal-head-actions">
        <AdminAppDownloadButton v-if="!membershipOnly" />
        <button class="btn btn-secondary" :disabled="loading" @click="load"><RefreshCw :size="15"/>Refresh</button>
        <button v-if="canBook" class="btn btn-primary" @click="openQuickBooking"><Plus :size="16" />Quick Booking</button>
      </div>
    </div>

    <MembershipWorkspaceNav v-if="membershipOnly" />
    <div class="card cal-card">
      <CalendarToolbar
        v-model:date="selectedDate" v-model:view="view"
        v-model:venues="venueFilter" v-model:program="programFilter"
        :week-dates="weekDates" :venue-options="venueOptions"
        :membership-only="membershipOnly" :memberships="memberships" />

      <div v-if="classError || bookingError" class="cal-error" role="alert">
        <span v-if="classError">Membership classes unavailable. {{ classError }}</span>
        <span v-if="bookingError">Bookings unavailable. {{ bookingError }}</span>
        <button type="button" class="btn btn-secondary" :disabled="loading" @click="load">Try again</button>
      </div>
      <div v-if="hiddenClassCount" class="cal-filter-notice" role="status">
        <GraduationCap :size="18" />
        <span>{{ hiddenClassCount }} membership {{ hiddenClassCount === 1 ? 'class is' : 'classes are' }} at venues outside your filter.</span>
        <button type="button" class="btn btn-sm btn-primary" @click="showAllVenues">Show all venues</button>
      </div>
      <div v-if="view === 'day'" class="day-navigation">
        <div class="day-stats" aria-live="polite" aria-atomic="true">
          <span v-if="loading">Loading schedule…</span>
          <template v-else>
            <span v-if="!membershipOnly && !bookingError"><CalendarCheck :size="16" aria-hidden="true" />{{ dayBookings }} {{ dayBookings === 1 ? 'booking' : 'bookings' }}</span>
            <span v-if="!classError"><GraduationCap :size="17" aria-hidden="true" />{{ dayClasses }} {{ dayClasses === 1 ? 'class' : 'classes' }}</span>
          </template>
        </div>
        <button type="button" class="first-activity" :disabled="loading || !visibleDayBookings.length" @click="scrollToFirstBooking">
          <LocateFixed :size="15" aria-hidden="true" />{{ membershipOnly ? 'First class' : 'First activity' }}
        </button>
        <label class="time-jump">
          <Clock3 :size="15" aria-hidden="true" />
          <select aria-label="Go to time" @change="jumpToTime">
            <option value="" disabled selected>Go to time</option>
            <option v-for="h in jumpHours" :key="h" :value="h">{{ fmt12(h) }}{{ toMinutes(h) >= 1440 ? ' (next day)' : '' }}</option>
          </select>
          <ChevronDown :size="14" aria-hidden="true" />
        </label>
        <div class="gran-toggle" role="group" aria-label="Time slot size">
          <button v-for="g in CALENDAR_GRANULARITIES" :key="g.value" type="button"
            :class="{ active: dayGranularity === g.value }" :aria-pressed="dayGranularity === g.value"
            @click="dayGranularity = g.value">{{ g.label }}</button>
        </div>
      </div>
      <!-- ── DAY VIEW (positioned event blocks) ────────────────────────── -->
      <div v-if="view === 'day'" ref="dayScrollEl" class="cal-scroll" :aria-busy="loading" aria-label="Day schedule" tabindex="0">
        <div v-if="orderedLocations.length" class="day-grid" :class="`gran-${dayGranularity}`">
          <!-- Time gutter -->
          <div class="day-gutter">
            <div class="day-corner"></div>
            <div class="day-gutter-body" :style="{ height: dayPixelHeight + 'px' }">
              <div
                v-for="(h, idx) in hours" :key="h"
                class="day-gutter-slot"
                :class="{ 'is-hour': h.endsWith(':00') }"
                :style="{ top: (idx * rowHeight) + 'px', height: rowHeight + 'px' }"
              >{{ fmt12(h) }}<small v-if="toMinutes(h) >= 1440">Next day</small></div>
            </div>
          </div>

          <!-- Location columns (drag a header to reorder — saved per user) -->
          <div class="day-cols">
            <div v-for="loc in orderedLocations" :key="loc.id" class="day-col" :style="dayLayouts[loc.id].lanes > 1 ? { '--column-width': dayLayouts[loc.id].width + 'px', '--lanes': dayLayouts[loc.id].lanes } : undefined" :data-tr-col="loc.id" :class="{ 'col-dragover': dragOverColId === loc.id, 'col-dragging': dragColId === loc.id }">
              <div
                class="day-col-head" draggable="true" :title="`${loc.name} · Drag to reorder columns`"
                @dragstart="onColDragStart(loc, $event)"
                @dragover="onColDragOver(loc, $event)"
                @drop="onColDrop(loc)"
                @dragend="onColDragEnd"
              >
                <span class="col-grip-tap"
                  @touchstart.stop="colTR.onTouchstart($event, loc.id)" @touchmove="colTR.onTouchmove($event)"
                  @touchend="colTR.onTouchend($event)" @touchcancel="colTR.onTouchend($event)"><GripVertical :size="13" class="col-grip" /></span>
                <MapPin :size="12" class="th-pin" /><span class="day-venue-name">{{ loc.name }}</span>
              </div>
              <!-- Special-day banner: venue closed / custom hours / listing-level overrides.
                   Zero-height sticky wrapper + absolute chip = the banner overlays the top
                   of the column WITHOUT shifting the body, so gridlines/bookings stay
                   aligned with the time gutter and the chip-less sibling columns. -->
              <div v-if="locationSpecials[loc.id] || listingSpecialsAt(loc.id).length" class="day-sd-wrap">
                <div class="day-sd-chip" :class="{ closed: locationSpecials[loc.id]?.closed }">
                  <component :is="locationSpecials[loc.id]?.closed ? CalendarX : CalendarClock" :size="11" />
                  <template v-if="locationSpecials[loc.id]?.closed">Closed — {{ locationSpecials[loc.id].name }}</template>
                  <template v-else-if="locationSpecials[loc.id]">
                    {{ locationSpecials[loc.id].name }} · {{ locationSpecials[loc.id].windows.map(w => fmtRange12(toTimeStr(w.openMins), toTimeStr(w.closeMins)) + (w.closeMins > 1440 ? ' (next day)' : '')).join(', ') }}
                  </template>
                  <template v-else>Special hours · {{ listingSpecialsAt(loc.id).length }} listing{{ listingSpecialsAt(loc.id).length > 1 ? 's' : '' }}</template>
                </div>
              </div>
              <div class="day-col-body" :class="{ 'is-bookable': canBook }" :style="{ height: dayPixelHeight + 'px' }" @click="openSlotBooking(loc, $event)" @mousemove="onColHover(loc, $event)" @mouseleave="clearColHover">
                <!-- closed-hours shading -->
                <div
                  v-for="(cb, ci) in closedBands(loc.id)" :key="'cb-' + ci"
                  class="day-closed-band" :style="{ top: cb.top + 'px', height: cb.height + 'px' }"
                ><span v-if="cb.height >= 24" class="day-closed-tag"><Lock :size="10" />Closed</span></div>
                <!-- hovered-slot highlight -->
                <div
                  v-if="hoverCol === loc.id"
                  class="day-hover-band" :class="{ closed: hoverClosed }"
                  :style="{ top: hoverTop + 'px', height: rowHeight + 'px' }"
                ></div>
                <!-- gridlines -->
                <div
                  v-for="(h, idx) in hours" :key="'gl-' + h"
                  class="day-gridline" :class="{ 'is-hour': h.endsWith(':00') }"
                  :style="{ top: (idx * rowHeight) + 'px' }"
                ></div>
                <button v-for="ev in dayLayouts[loc.id].events" :key="ev.bk.id"
                  type="button" class="day-event" :class="{ 'short-event': ev.height < 56, 'tiny-event': ev.height < 30 }"
                  :style="{ top: ev.top + 'px', height: ev.height + 'px', left: `calc(${ev.leftPct}% + 2px)`, width: `calc(${ev.widthPct}% - 4px)`, ...eventColors(ev.bk) }"
                  :disabled="!!ev.bk.session && !canOpenRoster"
                  :aria-label="`${customerLabel(ev.bk)} · ${bookingLabel(ev.bk)} · ${eventTime(ev.bk)}${hasPendingPayment(ev.bk) ? ' · Payment pending' : ''}`"
                  :title="`${customerLabel(ev.bk)} · ${bookingLabel(ev.bk)} · ${eventTime(ev.bk)} · ${statusLabel(ev.bk.booking_status)}`"
                  @click.stop="onEventClick(ev.bk)">
                  <span class="day-event-inner">
                    <strong class="day-event-customer">
                      <template v-if="customerLabel(ev.bk) === 'Walk-in customer'">Walk-in<span class="event-wide"> customer</span></template>
                      <template v-else>{{ ev.bk.session ? bookingLabel(ev.bk) : customerLabel(ev.bk) }}</template>
                    </strong>
                    <span class="day-event-name">{{ ev.bk.session ? customerLabel(ev.bk) + ' · ' + (ev.bk.program?.name || '') : bookingLabel(ev.bk) }}</span>
                    <span class="day-event-time">
                      <span class="event-wide">{{ eventTime(ev.bk) }}</span>
                      <span class="event-compact">{{ compactEventTime(ev.bk) }}</span>
                    </span>
                  </span>
                  <span v-if="hasPendingPayment(ev.bk)" class="pay-dot" title="Balance to collect"></span>
                </button>
              </div>
            </div>
          </div>
        </div>
        <div v-else class="cal-empty-note">{{ loading ? 'Loading schedule…' : (classError || bookingError ? 'Schedule unavailable' : 'No venues in this view.') }}</div>
      </div>

      <!-- ── WEEK VIEW ─────────────────────────────────────────────────── -->
      <div v-else-if="view === 'week'" class="week-scroll" tabindex="0" aria-label="Week schedule">
        <table class="week-table">
          <thead>
            <tr>
              <th class="week-th-loc">Location</th>
              <th
                v-for="d in weekDates" :key="d"
                class="week-th-day" :class="{ today: isToday(d) }"
              >
                <div class="week-day-name">{{ new Date(d + 'T00:00:00').toLocaleDateString('en-US', { weekday: 'short' }) }}</div>
                <div class="week-day-num" :class="{ today: isToday(d) }">{{ new Date(d + 'T00:00:00').getDate() }}</div>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="loc in orderedLocations" :key="loc.id">
              <td class="week-td-loc">
                <div class="wk-loc-name"><MapPin :size="11" />{{ loc.name }}</div>
              </td>
              <td v-for="d in weekDates" :key="d" class="week-td-day" :class="{ today: isToday(d) }">
                <button type="button" :disabled="!!bk.session && !canOpenRoster"
                  v-for="bk in bookingsOnDay(loc.id, d)" :key="bk.id"
                  class="week-chip"
                  :style="eventColors(bk)"
                  :title="`${customerLabel(bk)} · ${bookingLabel(bk)} · ${fmtRange12(bk.start_time, bk.end_time)}${hasPendingPayment(bk) ? ' · ⚠ Payment pending' : ''}`"
                  @click.stop="onEventClick(bk)"
                >
                  <span class="wk-inner">
                    <span class="wk-customer">{{ customerLabel(bk) }}</span><span class="wk-name"><GraduationCap v-if="bk.session" :size="10" class="ev-prog-icon" />{{ bookingLabel(bk) }}</span>
                    <span class="wk-time">{{ fmt12(bk.start_time) }}</span>
                  </span>
                  <span v-if="hasPendingPayment(bk)" class="pay-dot wk-pay-dot" title="Payment pending"></span>
                </button>
              </td>
            </tr>
            <tr v-if="!orderedLocations.length">
              <td colspan="8" class="no-data">{{ loading ? 'Loading schedule…' : (classError || bookingError ? 'Schedule unavailable' : 'No venues in this view.') }}</td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- ── MONTH VIEW ────────────────────────────────────────────────── -->
      <div v-else class="month-wrap">
        <div class="month-grid">
          <div v-for="day in ['Mon','Tue','Wed','Thu','Fri','Sat','Sun']" :key="day" class="month-dow">{{ day }}</div>
          <div
            v-for="cell in monthDates" :key="cell.date"
            class="month-cell"
            :class="{ 'other-month': !cell.inMonth, today: isToday(cell.date) }"
            @click="selectedDate = cell.date; view = 'day'"
          >
            <div class="month-day-num">{{ new Date(cell.date + 'T00:00:00').getDate() }}</div>
            <div v-if="specialsOn(cell.date).length" class="month-sd"
              :class="{ closed: specialsOn(cell.date).some(r => r.is_closed) }"
              :title="specialsOn(cell.date).map(r => r.name || (r.is_closed ? 'Closed' : 'Special hours')).join(', ')">
              <component :is="specialsOn(cell.date).some(r => r.is_closed) ? CalendarX : CalendarClock" :size="10" />
              <span class="month-sd-label">{{ specialsOn(cell.date)[0].name || (specialsOn(cell.date)[0].is_closed ? 'Closed' : 'Special') }}</span>
            </div>
            <div class="month-events">
              <button type="button" :disabled="!!bk.session && !canOpenRoster"
                v-for="bk in bookingsOnDate(cell.date).slice(0, 4)" :key="bk.id"
                class="month-event"
                :style="eventColors(bk)"
                :aria-label="`${cell.date} · ${bookingLabel(bk)} · ${eventTime(bk)} · ${statusLabel(bk.booking_status)}${hasPendingPayment(bk) ? ' · Payment pending' : ''}`"
                :title="`${bookingLabel(bk)} · ${fmt12(bk.start_time)}${hasPendingPayment(bk) ? ' · ⚠ Payment pending' : ''}`"
                @click.stop="onEventClick(bk)"
              >
                <GraduationCap v-if="bk.session" :size="10" class="me-prog-icon" />
                <span class="me-label">{{ bk.session?.cancelled ? 'Cancelled · ' : '' }}{{ bookingLabel(bk) }}</span>
                <span v-if="hasPendingPayment(bk)" class="me-pay-dot" title="Payment pending"></span>
              </button>
              <div v-if="bookingsOnDate(cell.date).length > 4" class="month-more">
                +{{ bookingsOnDate(cell.date).length - 4 }} more
              </div>
            </div>
          </div>
        </div>
      </div>

      <BookingDetailModal v-if="!membershipOnly"
        :bookingId="viewingBookingId"
        @close="viewingBookingId = null"
        @viewBooking="viewingBookingId = $event"
      />

      <!-- Quick-add booking drawer (from Quick Booking button or a calendar slot) -->
      <NewBookingDrawer v-if="!membershipOnly"
        :open="showNewBooking"
        :presetVenueId="presetVenueId"
        :presetListingId="presetListingId"
        :presetDate="presetDate"
        :presetStartTime="presetStartTime"
        @close="showNewBooking = false"
        @saved="onBookingSaved"
      />

      <MembershipClassRoster v-if="selectedClass && canOpenRoster" :session="selectedClass" @close="closeRoster" @changed="load" />

      <div v-if="listings.length || classEvents.length" class="legend">
        <div v-for="lst in listings" :key="lst.id" class="legend-item">
          <span class="leg-dot" :style="{ background: calendarEventColors(lst.booking_color, '#94a3b8')['--c'] }"></span>
          {{ lst.name }}
        </div>
        <div v-for="program in memberships.filter(p => classEvents.some(e => String(e.program?.id)===String(p.id)))" :key="'program-'+program.id" class="legend-item">
          <span class="leg-dot" :style="{background: calendarEventColors(program.color, '#7c3aed')['--c']}"></span>
          {{ program.name }}
        </div>
        <div v-if="!membershipOnly" class="legend-sep"></div>
        <div v-if="!membershipOnly" class="legend-item">
          <span class="leg-pay-dot"></span>
          Payment pending
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.cal-error { padding:12px 20px; display:flex; flex-wrap:wrap; gap:10px; align-items:center; background:var(--warning-bg); color:var(--warning-ink); }
.cal-head-actions { display: flex; flex-wrap: wrap; gap: 10px; }
@media (max-width: 600px) { .cal-head-actions { width: 100%; }.cal-head-actions :deep(.btn) { flex: 1 1 auto; justify-content: center; } }
/* ── Shared ───────────────────────────────────────────────────────────────── */
.cal-card { padding: 0; overflow: hidden; container: calendar / inline-size; }

/* ── Day view — table grid ────────────────────────────────────────────────── */
.cal-scroll { overflow: auto; max-height: 70vh; overscroll-behavior: contain; scrollbar-gutter: stable; }
.cal-scroll:focus-visible { outline: 2px solid var(--primary); outline-offset: -2px; }
.cal-filter-notice { display:flex; align-items:center; gap:10px; flex-wrap:wrap; padding:12px 18px; background:var(--primary-soft); border-bottom:1px solid var(--border); color:var(--text); font-size:13px; }
.cal-filter-notice > svg { flex:none; color:var(--primary-ink); }
.cal-filter-notice > span { flex:1; min-width:180px; }
.day-navigation, .day-stats, .day-stats span, .first-activity, .time-jump, .gran-toggle {
  display: flex; align-items: center;
}
.day-navigation {
  padding: 8px 20px; gap: 14px; border-bottom: 1px solid var(--border);
  font-size: 12.5px; color: var(--text-secondary); font-weight: 550;
}
.day-stats { gap: 14px; margin-inline-end: auto; }
.day-stats span, .first-activity { gap: 6px; white-space: nowrap; }
.day-stats .lucide-calendar-check { color: var(--primary-ink); }
.day-stats .lucide-graduation-cap { color: var(--purple-ink); }
.first-activity, .gran-toggle button, .time-jump select {
  color: inherit; font: inherit; border-radius: 7px; white-space: nowrap;
}
.first-activity, .time-jump select { min-height: 34px; }
.first-activity { color: var(--primary-ink); padding-inline: 6px; font-weight: 600; }
.time-jump { position: relative; }
.time-jump svg { position: absolute; pointer-events: none; }
.time-jump svg:first-child { inset-inline-start: 7px; }
.time-jump svg:last-child { inset-inline-end: 7px; }
.time-jump select {
  appearance: none; border: none; cursor: pointer; background: transparent;
  padding: 0; padding-inline: 28px 23px; width: 118px;
}
.time-jump select:focus-visible { outline: 2px solid var(--primary-ink); }
.time-jump option { color: var(--text); background: var(--surface); }
.first-activity:enabled:hover, .time-jump:hover, .gran-toggle button:not(.active):hover {
  background: var(--surface-hover); color: var(--primary-ink);
}
.gran-toggle { padding: 3px; gap: 2px; background: var(--bg); border-radius: 9px; }
.gran-toggle button { min-height: 29px; padding: 0 11px; font-size: 12px; }
.gran-toggle button.active { background: var(--surface); color: var(--primary-ink); box-shadow: 0 1px 4px #172f561f; }
@container calendar (max-width: 755px) {
  .day-navigation { padding: 8px 12px; gap: 6px; }
  .day-stats { gap: 9px; }
  .gran-toggle button { padding: 0 8px; }
}
@container calendar (max-width: 655px) {
  .day-navigation { display: grid; grid-template-columns: auto 1fr; padding: 5px 12px 10px; gap: 3px 8px; }
  .day-stats { grid-area: 1 / 1 / 2 / 3; flex-wrap: wrap; max-width: calc(100% - 108px); gap: 2px 9px; }
  .first-activity { grid-area: 1 / 2; justify-self: end; }
  .gran-toggle { justify-content: space-between; }
  .first-activity, .time-jump select { min-height: 40px; }
  .time-jump select { width: 115px; background: var(--bg); }
  .gran-toggle button { flex: 1; min-height: 34px; }
}
@container calendar (max-width: 355px) {
  .day-navigation { padding-inline: 8px; gap: 3px 5px; font-size: 12px; }
  .day-stats span, .first-activity { gap: 4px; }
  .first-activity { padding-inline: 0; }
  .gran-toggle button { font-size: 11.5px; padding: 0 4px; }
  .time-jump select { width: 101px; padding-inline: 23px 14px; }
  .time-jump svg:first-child { inset-inline-start: 4px; }
  .time-jump svg:last-child { inset-inline-end: 3px; }
}
@container calendar (max-width: 305px) {
  .day-stats svg, .time-jump svg:first-child { display: none; }
  .time-jump select { width: 87px; padding-inline-start: 7px; }
}
.cal-table { border-collapse: collapse; width: 100%; min-width: max-content; }

/* Sticky header row */
.cal-th-gutter {
  width: 72px; min-width: 72px;
  background: var(--bg); border-bottom: 2px solid var(--border);
  position: sticky; top: 0; z-index: 20;
}
.cal-th-loc {
  min-width: 210px; padding: 10px 14px;
  text-align: left; vertical-align: top;
  background: var(--bg);
  border-left: 1px solid var(--border);
  border-bottom: 2px solid var(--border);
  position: sticky; top: 0; z-index: 20;
}
.th-loc-name {
  font-weight: 700; font-size: 13px;
  display: flex; align-items: center; gap: 5px;
}
.th-pin { color: var(--primary-ink); flex-shrink: 0; }
.th-listings { margin-top: 6px; display: flex; flex-wrap: wrap; gap: 4px 10px; }
.th-lst { display: flex; align-items: center; gap: 4px; font-size: 11px; color: var(--text-muted); }
.th-dot { width: 7px; height: 7px; border-radius: 50%; flex-shrink: 0; }

/* Sticky time gutter */
.cal-td-gutter {
  width: 72px; min-width: 72px;
  padding: 0 12px; padding-top: 6px;
  font-size: 11px; font-weight: 500; color: var(--text-muted);
  vertical-align: top; white-space: nowrap;
  border-bottom: 1px solid var(--border);
  background: var(--bg);
  position: sticky; left: 0; z-index: 10;
}

/* Slot cells — fixed height so all rows stay aligned */
.cal-td-slot {
  height: 64px;
  padding: 3px 4px;
  vertical-align: top;
  border-left: 1px solid var(--border);
  border-bottom: 1px solid var(--border);
  transition: background 0.1s;
}
.cal-td-slot:hover { background: var(--surface-hover, #f8fafc); }
/* Finer granularity → shorter rows so the day fits comfortably */
.cal-table.gran-30 .cal-td-slot,
.cal-table.gran-30 .cal-td-gutter { height: 46px; }
.cal-table.gran-15 .cal-td-slot,
.cal-table.gran-15 .cal-td-gutter { height: 34px; }
.cal-table.gran-15 .cal-td-gutter,
.cal-table.gran-30 .cal-td-gutter { font-size: 10px; padding-top: 3px; }
.cal-td-empty {
  border-left: 1px solid var(--border);
  border-bottom: 1px solid var(--border);
  color: var(--text-muted); font-size: 13px;
  padding: 20px; text-align: center;
}

/* Chips side by side, scrolling horizontally when many bookings */
.slot-chips {
  display: flex;
  flex-direction: row;
  flex-wrap: nowrap;
  gap: 3px;
  height: 100%;
  align-items: stretch;
  overflow-x: auto;
}
.slot-chips::-webkit-scrollbar { height: 3px; }
.slot-chips::-webkit-scrollbar-thumb { background: var(--border, #e5e7eb); border-radius: 2px; }

/* Booking chip: white card with colored left accent */
.bk-chip {
  display: flex;
  flex: 1;
  min-width: 100px;
  flex-shrink: 0;
  border-radius: 5px;
  overflow: hidden;
  cursor: pointer;
  background: var(--surface, #ffffff);
  border: 1px solid var(--border, #e5e7eb);
  transition: box-shadow 0.12s;
  position: relative;
}
.bk-chip:hover { box-shadow: 0 2px 8px rgba(0,0,0,0.13); }
.bk-bar { width: 4px; flex-shrink: 0; background: var(--c); }
.bk-inner {
  flex: 1; min-width: 0;
  padding: 3px 5px;
  display: flex; flex-direction: column; justify-content: center;
}
.bk-name {
  font-size: 11px; font-weight: 600; color: var(--text);
  white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}
.bk-time { font-size: 10px; color: var(--text-muted); white-space: nowrap; margin-top: 1px; }

/* ── Day view: positioned event grid ──────────────────────────────────────── */
.day-grid { --day-head-height: 56px; display: flex; min-width: max-content; }

/* Time gutter */
.day-gutter {
  position: sticky; inset-inline-start: 0; z-index: 6;
  width: 64px; min-width: 64px; flex-shrink: 0; background: var(--surface, #ffffff);
  border-right: 1px solid var(--border);
}
.day-corner {
  height: var(--day-head-height); background: var(--bg);
  border-bottom: 2px solid var(--border);
  position: sticky; top: 0; z-index: 7;
}
.day-gutter-body { position: relative; }
.day-gutter-slot {
  position: absolute; left: 0; right: 0;
  padding: 2px 8px 0 0; text-align: right;
  font-size: 11px; color: var(--text-muted); white-space: nowrap;
}
.day-gutter-slot.is-hour { font-weight: 600; color: var(--text); }
.cal-table.gran-15 .day-gutter-slot, .day-gutter-slot { font-size: 10.5px; }

/* Columns */
.day-cols { display: flex; flex: 1; }
.day-col {
  flex: 1 0 0; width: 0; min-width: var(--column-width, 240px);
  border-left: 1px solid var(--border);
}
.day-col-head {
  height: var(--day-head-height); display: flex; align-items: center; gap: 5px;
  padding: 0 10px; font-weight: 700; font-size: 12px;
  background: var(--bg); border-bottom: 2px solid var(--border);
  position: sticky; top: 0; z-index: 5; white-space: nowrap;
  cursor: grab; user-select: none;
}
.day-col-head:active { cursor: grabbing; }
.day-venue-name { min-width: 0; white-space: normal; line-height: 1.4; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.col-grip { color: var(--text-light, #cbd5e1); flex-shrink: 0; }
.col-grip-tap { display: inline-flex; align-items: center; padding: 6px 4px; margin: -6px -2px; touch-action: none; }
.day-col-head:hover .col-grip { color: var(--text-light, #94a3b8); }
.day-col.col-dragging { opacity: .5; }
.day-col.col-dragover .day-col-head { box-shadow: inset 3px 0 0 var(--primary); background: var(--info-bg, #eef2ff); }
.day-col-body { position: relative; }
.day-col-body.is-bookable { cursor: copy; }

/* Special-day banner under a column head (custom hours = indigo, closed = red).
   The wrapper is sticky but ZERO-HEIGHT (no layout space), and the chip hangs
   from it absolutely — the column body below keeps the exact same y-origin as
   the time gutter and chip-less columns. */
.day-sd-wrap { position: sticky; top: var(--day-head-height); height: 0; z-index: 4; }
.day-sd-chip {
  position: absolute; top: 0; left: 0; right: 0;
  display: flex; align-items: center; gap: 5px; padding: 4px 10px;
  font-size: 11px; font-weight: 700; color: var(--purple-ink, #4338ca); background: var(--info-bg, #eef2ff);
  border-bottom: 1px solid var(--purple-border, #c7d2fe);
  white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}
.day-sd-chip.closed { color: var(--danger-ink, #b91c1c); background: var(--danger-bg, #fef2f2); border-bottom-color: var(--danger-border, #fecaca); }

/* Month-view special-day marker */
.month-sd {
  display: inline-flex; align-items: center; gap: 3px; max-width: 100%;
  padding: 1px 5px; margin-top: 2px; border-radius: 5px;
  font-size: 10px; font-weight: 700; color: var(--purple-ink, #4338ca); background: var(--info-bg, #eef2ff);
}
.month-sd.closed { color: var(--danger-ink, #b91c1c); background: var(--danger-bg, #fef2f2); }
.month-sd-label { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
/* Only the hovered slot lights up (see .day-hover-band), not the whole column. */

/* Closed-hours shading — outside the venue's operating hours for this weekday */
.day-closed-band {
  position: absolute; left: 0; right: 0; pointer-events: none;
  background: repeating-linear-gradient(135deg, rgba(148,163,184,.04) 0 8px, rgba(148,163,184,.09) 8px 16px);
  border-top: 1px dashed rgba(148,163,184,.5);
}
.day-closed-tag {
  position: absolute; top: 3px; left: 6px; display: inline-flex; align-items: center; gap: 3px;
  font-size: 9.5px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase;
  color: var(--text-light, #94a3b8);
}
/* Hovered-slot highlight band (follows the cursor, snapped to the slot) */
.day-hover-band {
  position: absolute; left: 0; right: 0; z-index: 1; pointer-events: none;
  background: rgba(16,185,129,.10); border: 1px solid rgba(16,185,129,.35);
}
.day-hover-band.closed { background: rgba(148,163,184,.14); border-color: rgba(148,163,184,.5); }

/* Gridlines */
.day-gridline {
  position: absolute; left: 0; right: 0; height: 0; pointer-events: none;
  border-top: 1px solid var(--border, #f1f5f9);
}
.day-gridline.is-hour { border-top-color: var(--border); }


/* Use the listing swatch itself in every view, including read-only classes. */
.day-event, .week-chip, .month-event {
  background: var(--c); color: var(--tc); text-align: start; cursor: pointer;
  border: 1px solid color-mix(in srgb, var(--text) 16%, var(--c));
  overflow: hidden; font-family: inherit; transition: box-shadow .12s;
}
#app .cal-card button:is(.day-event, .week-chip, .month-event):disabled { opacity: 1; }
.day-event:enabled:hover, .week-chip:enabled:hover, .month-event:enabled:hover {
  box-shadow: inset 0 0 0 1px var(--tc), 0 2px 7px #0a204222;
}
.day-event {
  container: booking / inline-size;
  position: absolute; border-radius: 7px; padding: 0; display: flex; z-index: 2;
  box-shadow: 0 1px 2px #0a204215;
}
.day-event:hover, .day-event:focus-visible { z-index: 3; }
.day-event-inner {
  flex: 1; min-width: 0; padding: 5px 9px; display: flex; flex-direction: column;
  gap: 2px; overflow: hidden; line-height: 1.2;
}
.day-event-customer, .day-event-name, .day-event-time, .wk-customer, .wk-name, .wk-time {
  white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
  color: inherit; flex: none;
}
.day-event-customer { font-size: 13px; font-weight: 750; padding-inline-end: 11px; }
.day-event-name { font-size: 12px; font-weight: 550; }
.day-event-time, .wk-time { font-size: 11px; font-weight: 500; font-variant-numeric: tabular-nums; }
.short-event .day-event-inner { padding: 0 7px; gap: 0; justify-content: center; }
.short-event .day-event-name, .tiny-event .day-event-time { display: none; }
.tiny-event .day-event-customer { font-size: 11px; }
.event-compact { display: none; }
@container booking (max-width: 137px) {
  .day-event-inner { padding-inline: 5px; gap: 3px; }
  .day-event-customer { font-size: 12px; padding-inline-end: 13px; }
  .day-event-name { font-size: 11px; }
  .event-wide { display: none; }
  .event-compact { display: inline; }
}
@container booking (max-width: 100px) {
  .day-event-inner { padding-inline: 4px; letter-spacing: -.02em; }
  .day-event-time { font-variant-numeric: normal; }
}
.day-gutter-slot small { display: block; font-size: 9px; color: var(--primary-ink); }
.day-event .pay-dot, .week-chip .pay-dot {
  position: absolute; top: 7px; inset-inline-end: 7px;
}
.tiny-event .pay-dot { top: 50%; transform: translateY(-50%); }
.pay-dot, .me-pay-dot {
  flex: none; width: 7px; height: 7px; border-radius: 50%;
  background: #f59e0b; box-shadow: 0 0 0 1.5px #fff, 0 0 0 2.5px #4a2c0b66;
}
.cal-empty-note { padding: 40px; text-align: center; color: var(--text-muted); font-size: 14px; }

/* ── Week view ────────────────────────────────────────────────────────────── */
.week-scroll { overflow: auto; max-height: 70vh; scroll-padding-block-start: 78px; }
.week-table { width: 100%; min-width: 985px; table-layout: fixed; border-collapse: separate; border-spacing: 0; }
.week-table th { position: sticky; top: 0; z-index: 2; }
.week-th-loc, .week-td-loc { position: sticky; inset-inline-start: 0; z-index: 1; }
.week-table .week-th-loc { width: 17%; z-index: 3; }
#app .week-table .week-td-day { padding: 5px; }
#app .week-table .week-td-loc { padding: 10px 12px; vertical-align: middle; }
@container calendar (max-width: 655px) {
  .week-table { min-width: 1050px; }
  .week-table .week-th-loc { min-width: 0; width: 116px; }
  #app .week-table .week-td-loc { padding: 9px 7px; }
  .week-scroll { scroll-padding-inline-start: 116px; }
}
.week-th-loc {
  padding: 10px 14px; background: var(--bg);
  border-bottom: 2px solid var(--border); border-right: 1px solid var(--border);
  font-size: 12px; color: var(--text-muted); font-weight: 600;
  text-transform: uppercase; letter-spacing: .04em;
  min-width: 140px; text-align: start;
}
.week-th-day {
  padding: 10px 8px; background: var(--bg);
  border-bottom: 2px solid var(--border); border-right: 1px solid var(--border);
  text-align: center; min-width: 110px;
}
.week-th-day.today { background: var(--positive-bg, #f0fdf4); }
.week-day-name { font-size: 11px; color: var(--text-muted); font-weight: 600; text-transform: uppercase; }
.week-day-num {
  font-size: 18px; font-weight: 700; color: var(--text);
  width: 32px; height: 32px;
  display: flex; align-items: center; justify-content: center;
  margin: 4px auto 0; border-radius: 50%;
}
.week-day-num.today { background: var(--primary); color: #fff; }
.week-td-loc {
  padding: 10px 14px;
  border-bottom: 1px solid var(--border); border-right: 1px solid var(--border);
  background: var(--bg); vertical-align: top;
}
.wk-loc-name { display: flex; align-items: baseline; gap: 5px; font-size: 12px; font-weight: 600; overflow-wrap: anywhere; text-align: start; }
.wk-loc-name svg { color: var(--primary-ink); flex-shrink: 0; }
.week-td-day {
  padding: 4px 5px;
  border-bottom: 1px solid var(--border); border-right: 1px solid var(--border);
  vertical-align: top; min-height: 64px;
}
.week-td-day.today { background: var(--primary-soft); }

.week-chip {
  display: flex; width: 100%; position: relative; padding: 5px 7px;
  border-radius: 6px; margin-bottom: 3px; line-height: 1.25;
}
.wk-inner { display: flex; flex-direction: column; gap: 2px; min-width: 0; }
.wk-customer { font-weight: 700; font-size: 12px; }
.week-chip:has(.pay-dot) .wk-customer { padding-inline-end: 12px; }
.wk-name {
  display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical;
  white-space: normal; overflow-wrap: anywhere; font-size: 11px; font-weight: 550;
}
.ev-prog-icon { vertical-align: -2px; margin-inline-end: 3px; }

/* ── Month view ───────────────────────────────────────────────────────────── */
.month-grid {
  display: grid; grid-template-columns: repeat(7, minmax(0, 1fr));
  border-left: 1px solid var(--border); border-top: 1px solid var(--border);
}
.month-dow {
  padding: 8px; text-align: center;
  font-size: 12px; font-weight: 600; color: var(--text-muted);
  text-transform: uppercase; letter-spacing: .04em;
  background: var(--bg);
  border-right: 1px solid var(--border); border-bottom: 1px solid var(--border);
}
.month-cell {
  min-height: 100px; padding: 6px 7px; background: var(--surface, #ffffff); cursor: pointer;
  border-right: 1px solid var(--border); border-bottom: 1px solid var(--border);
  transition: background 0.1s;
}
.month-cell:hover { background: var(--surface-hover, #f8fafc); }
.month-cell.other-month { background: var(--surface-hover, #fafafa); }
.month-cell.today { background: var(--positive-bg, #f0fdf4); }
.month-day-num { font-size: 13px; font-weight: 600; margin-bottom: 4px; color: var(--text); }
.month-cell.today .month-day-num {
  width: 24px; height: 24px; background: var(--primary); color: #fff;
  border-radius: 50%; display: flex; align-items: center; justify-content: center;
}
.month-cell.other-month .month-day-num { color: var(--text-muted); }
.month-events { display: flex; flex-direction: column; gap: 2px; }
.month-event {
  display: flex; align-items: center; gap: 4px; width: 100%;
  border-radius: 5px; padding: 4px 6px; min-height: 23px; font-size: 11px; font-weight: 600;
}
.me-prog-icon { flex: none; }
.me-label { flex: 1; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.me-pay-dot { margin-inline-start: auto; margin-inline-end: 1px; }
.month-more { font-size: 11px; color: var(--text-muted); padding-left: 3px; }

/* ── Legend ───────────────────────────────────────────────────────────────── */
.legend {
  padding: 12px 20px; display: flex; gap: 16px; flex-wrap: wrap; align-items: center;
  border-top: 1px solid var(--border); background: var(--bg);
}
.legend-item { display: flex; align-items: center; gap: 6px; font-size: 13px; color: var(--text-muted); }
.leg-dot { width: 10px; height: 10px; border-radius: 3px; flex-shrink: 0; }
.legend-sep { width: 1px; height: 16px; background: var(--border); flex-shrink: 0; margin: 0 4px; }
.leg-pay-dot {
  width: 9px; height: 9px; border-radius: 50%;
  background: #f59e0b; flex-shrink: 0;
  box-shadow: 0 0 0 1.5px #fff, 0 0 0 2.5px #f59e0b;
}

.no-data { padding: 40px; text-align: center; color: var(--text-muted); font-size: 14px; }

/* ── Phone (≤600px) — 360px-wide fixes; desktop untouched ─────────────────── */
@media (max-width: 600px) {
  /* Type floor: nothing below 11px */
  .day-closed-tag { font-size: 11px; }
  .bk-time, .wk-time { font-size: 11px; }
  .day-gutter-slot { font-size: 11px; }
  .day-event-time { font-size: 11px; }

  /* Day view: narrower gutter + columns keep more of the event area visible */
  .day-col { min-width: var(--column-width, min(240px, calc(100cqi - 74px))); }
  /* Let a single venue fill the phone before requiring horizontal scrolling. */
  .day-col:only-child { min-width: calc(var(--lanes, 1) * 94px); }
  .day-col-head { font-size: 12px; padding: 0 8px; }
  .day-gutter { width: 56px; min-width: 56px; }
}
@media (max-width: 380px) {
  .cal-card { margin-inline: -8px; }
}
@container calendar (max-width: 660px) {
  .month-cell { min-height: 72px; padding: 3px; }
  .month-dow { font-size: 11px; padding-inline: 0; }
  .month-event { min-height: 16px; padding: 2px 4px; justify-content: center; }
  .month-event .me-label, .month-sd-label { display: none; }
  .month-more { font-size: 10px; padding-inline: 0; }
}
</style>
