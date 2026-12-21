/**
 * specialDays.js — single source of truth for how Special Days affect
 * SLOT AVAILABILITY on a concrete date, plus Laravel admin CRUD helpers
 * for apps/admin SpecialDays.vue.
 *
 * A special_days row scopes to a whole venue (listing_id NULL) or to one
 * listing inside it. Two kinds:
 *   • Off-day (is_closed)             → no bookable slots on that date.
 *   • Custom  (open_time/close_time)  → that window REPLACES the regular
 *                                       weekly schedule for that date.
 *
 * Pricing: OPTIONAL per-special-day override on custom-schedule days.
 *   • custom_price set        → every slot that date costs exactly this.
 *   • price_multiplier ≠ 1    → the listing's resolved price (base or dynamic)
 *                               is multiplied (e.g. 1.25 = +25%).
 *   • neither                 → the listing form's base & dynamic pricing apply
 *                               unchanged.
 *
 * Precedence on a given date (most specific wins):
 *   1. listing-specific row  (closed beats custom)
 *   2. venue-wide row        (closed beats custom)
 */
import { apiFetch } from './api.js'
import { toMinutes, endMinutes, generateSlots, customSlotsForDay, fmtRange12, normalizeDuration, toTimeStr } from './slots.js'

// Regular-schedule fallback when a listing has no listing_hours rows at all —
// the same 06:00–23:00 window generateSlots() defaults to.
const DEFAULT_OPEN = 6 * 60
const DEFAULT_CLOSE = 23 * 60

/** Full Special Days page payload: locations, listings, special_days. */
export async function fetchSpecialDaysDashboard() {
  return apiFetch('/admin/special-days/dashboard')
}

/** Fetch special_days rows for one venue / a set of venues, optionally date-bounded. */
export async function fetchSpecialDays({ locationId, locationIds, date, from, to, listingId } = {}) {
  const res = await apiFetch('/admin/bookings/special-days', {
    query: {
      location_id: locationId || undefined,
      location_ids: locationIds?.length ? locationIds.join(',') : undefined,
      listing_id: listingId || undefined,
      date: date || undefined,
      from: from || undefined,
      to: to || undefined,
    },
  })
  return res.success ? (res.data?.special_days || []) : []
}

/** Create / upsert many special-day rows (venue×date or listing×date). */
export async function createSpecialDays(rows, { createOnly = false } = {}) {
  return apiFetch('/admin/special-days/dashboard', {
    method: 'POST',
    body: { rows, create_only: createOnly },
  })
}

/** Update one special day (id may be composite `dayId-blockId`). */
export async function updateSpecialDay(id, body) {
  return apiFetch(`/admin/special-days/dashboard/${encodeURIComponent(id)}`, {
    method: 'PUT',
    body,
  })
}

export async function updateSpecialDays(ids, changes) {
  return apiFetch('/admin/special-days/dashboard-bulk', { method: 'PATCH', body: { ids: ids.map(Number), changes } })
}

/** Delete one special day (id may be composite). */
export async function deleteSpecialDay(id) {
  return apiFetch(`/admin/special-days/dashboard/${encodeURIComponent(id)}`, {
    method: 'DELETE',
  })
}

/** Bulk delete by UI ids. */
export async function clearSpecialDays(ids) {
  return apiFetch('/admin/special-days/dashboard-clear', {
    method: 'POST',
    body: { ids },
  })
}

/** Count non-cancelled bookings overlapping the configure scope. */
export async function countSpecialDayConflicts({ dates, locationIds, listingIds } = {}) {
  const res = await apiFetch('/admin/special-days/dashboard-conflicts', {
    method: 'POST',
    body: {
      dates: dates || [],
      location_ids: locationIds || [],
      listing_ids: listingIds?.length ? listingIds : undefined,
    },
  })
  if (!res.success) return 0
  return Number(res.data?.count) || 0
}

export function firstError(res, fallback = 'Something went wrong.') {
  if (!res) return fallback
  const errors = res.errors || {}
  const first = Object.values(errors).flat().find(Boolean)
  if (first) return String(first)
  return res.message || fallback
}

export function isOvernight(row) {
  return !!(row.open_time && row.close_time && endMinutes(row.close_time) < toMinutes(row.open_time))
}

export function specialWindowLabel(row) {
  return fmtRange12(row.open_time, row.close_time) + (isOvernight(row) ? ' (next day)' : '')
}

function closingMinute(row) {
  return endMinutes(row.close_time) + (isOvernight(row) ? 1440 : 0)
}

export function validSpecialWindows(windows) {
  if (!windows.length) return false
  let previousEnd = 0
  for (const row of [...windows].sort((a,b) => toMinutes(a.open_time) - toMinutes(b.open_time))) {
    if (!row.open_time || !row.close_time || toMinutes(row.open_time) < previousEnd) return false
    previousEnd = closingMinute(row)
    if (previousEnd <= toMinutes(row.open_time)) return false
  }
  return true
}

// A row is usable when it closes the day or carries a valid replacement window.
function usable(r) {
  if (r.is_closed) return true
  if (!r.open_time || !r.close_time) return false
  return closingMinute(r) > toMinutes(r.open_time)
}

// Best row within one scope: closure wins over a custom window.
function pickRow(scope) {
  const closed = scope.find(r => r.is_closed)
  if (closed) return { closed: true, name: closed.name || 'Closed' }
  if (!scope.length) return null
  // Several rows can be time windows of one schedule. An unrelated legacy
  // schedule at the same scope must not extend the active schedule.
  const parentId = row => String(row.id).split('-')[0]
  const active = scope.filter(row => parentId(row) === parentId(scope[0]))
  const windows = active.map(row => ({
    openMins: toMinutes(row.open_time), closeMins: closingMinute(row),
    customPrice: row.custom_price == null ? null : Number(row.custom_price),
    multiplier: Number(row.price_multiplier) || 1,
  })).sort((a, b) => a.openMins - b.openMins)
  return { closed: false, name: scope[0].name || 'Special schedule', ...windows[0], windows }
}

/**
 * The effective special-day override for one listing on one date, or null when
 * the regular schedule applies.
 * → { closed:true, name } | { closed:false, openMins, closeMins, name } | null
 */
function specialOn(rows, { date, locationId, listingId }) {
  const relevant = (rows || []).filter(r =>
    r.date === date &&
    (!locationId || r.location_id === locationId) &&
    (!r.listing_id || r.listing_id === listingId) &&
    usable(r)
  )
  if (!relevant.length) return null
  const own = relevant.filter(r => r.listing_id)
  return (own.length && pickRow(own)) || pickRow(relevant.filter(r => !r.listing_id))
}

function dateOffset(date, days) {
  const day = new Date(date + 'T00:00:00Z')
  day.setUTCDate(day.getUTCDate() + days)
  return day.toISOString().slice(0, 10)
}

// Mirror SpecialHours in the API. Preserve all regular hours that begin
// after the overnight portion, and let explicit next-day closures win.
export function resolveSpecialDay(rows, options) {
  const today = specialOn(rows, options)
  if (!rows?.length || !options.date || today?.closed) return today
  const adjacent = days => specialOn(rows, { ...options, date: dateOffset(options.date, days) })
  const prev = adjacent(-1)
  const carry = prev?.windows?.find(w => w.closeMins > 1440)
  const windows = (today?.windows || []).map(w => {
    if (w.closeMins <= 1440) return w
    const next = adjacent(1)
    const limit = next?.closed ? 0 : next?.windows?.[0]?.openMins ?? 1440
    return { ...w, closeMins: Math.min(w.closeMins, 1440 + limit), strictClose:true }
  })
  if (carry) {
    const closeMins = Math.min(carry.closeMins - 1440, windows[0]?.openMins ?? 1440)
    if (closeMins > 0) windows.unshift({ ...carry, openMins:0, closeMins, overnightOrigin:carry.openMins })
  }
  if (!windows.length) return null
  return { ...today, closed:false, name:today?.name || prev.name, ...windows[0], windows, carryOnly:!today }
}

/**
 * The bookable window(s) for a listing on a date, resolving:
 *   special-day override → weekly listing_hours → 06:00–23:00 default.
 *
 * @param date        'YYYY-MM-DD'
 * @param listing     needs id + location_id
 * @param hoursRows   raw listing_hours rows for THIS listing (all weekdays fine)
 * @param specialRows special_days rows covering the listing's venue
 * @returns { closed, special, name, windows: [{ openMins, closeMins }] }
 */
export function dayWindows(options) {
  const day = calendarDayWindows(options)
  if (options.listing?.start_time_mode !== 'flexible' || !day.windows.some(w => w.closeMins === 1440)) return day
  const next = new Date(options.date + 'T00:00:00Z')
  next.setUTCDate(next.getUTCDate() + 1)
  const tomorrow = calendarDayWindows({ ...options, date: next.toISOString().slice(0, 10) })
  let continuation = 0
  for (const w of [...tomorrow.windows].sort((a, b) => a.openMins - b.openMins)) {
    if (w.openMins > continuation) break
    continuation = Math.max(continuation, w.closeMins)
  }
  return { ...day, windows: day.windows.map(w => w.closeMins === 1440 && !w.strictClose ? { ...w, flexibleCloseMins: 1440 + continuation } : w) }
}

function calendarDayWindows({ date, listing, hoursRows, specialRows }) {
  const sd = resolveSpecialDay(specialRows, {
    date, locationId: listing?.location_id, listingId: listing?.id,
  })
  if (sd?.closed) return { closed: true, special: true, name: sd.name, windows: [] }
  if (!sd) return regularWindows(date, listing, hoursRows)
  const windows = [...sd.windows]
  if (sd.carryOnly) {
    const after = windows[0].closeMins
    for (const window of regularWindows(date, listing, hoursRows).windows) {
      if (window.closeMins > after) windows.push({ ...window, openMins: Math.max(window.openMins, after) })
    }
  }
  return {
    closed: false, special: true, name: sd.name, windows,
    pricing: sd.carryOnly ? null : { customPrice: sd.customPrice ?? null, multiplier: sd.multiplier ?? 1 },
  }
}

function regularWindows(date, listing, hoursRows) {
  // A custom-slot listing is open exactly when its slots are, whatever its
  // weekly rows say (the venue's hours are enforced server-side on save).
  if (listing?.start_time_mode === 'custom' && Array.isArray(listing.custom_slots) && listing.custom_slots.length) {
    const dow = new Date(date + 'T00:00:00').getDay()
    const windows = customSlotsForDay(listing, dow).map(s => {
      const openMins = toMinutes(s.start_time)
      let closeMins = endMinutes(s.end_time)
      if (closeMins <= openMins) closeMins += 24 * 60
      return { openMins, closeMins }
    })
    if (windows.length) return { closed: false, special: false, name: '', windows }
    return { closed: true, special: false, name: '', windows: [] }
  }

  if (hoursRows?.length) {
    const dow = new Date(date + 'T00:00:00').getDay()
    const windows = hoursRows
      .filter(r => Number(r.day_of_week) === dow && r.is_open && r.open_time && r.close_time)
      .map(r => ({ openMins: toMinutes(r.open_time), closeMins: endMinutes(r.close_time) }))
      .filter(w => w.closeMins > w.openMins)
      .sort((a, b) => a.openMins - b.openMins)
    if (windows.length) return { closed: false, special: false, name: '', windows }
    // Hours are configured but this weekday has no open period → closed.
    return { closed: true, special: false, name: '', windows: [] }
  }
  // No weekly hours configured at all → legacy always-open window.
  return { closed: false, special: false, name: '', windows: [{ openMins: DEFAULT_OPEN, closeMins: DEFAULT_CLOSE }] }
}

/** generateSlots across multiple windows, deduped and time-sorted.
 *  `date` ('YYYY-MM-DD') tells a custom-slot listing which weekday's slots apply. */
export function slotsForWindows(listing, windows, date = null) {
  const seen = new Set()
  const out = []
  const dow = date ? new Date(date + 'T00:00:00').getDay() : null
  for (const w of windows || []) {
    let start = w.openMins
    if (w.overnightOrigin != null && !['flexible','custom'].includes(listing?.start_time_mode)) {
      const step = normalizeDuration(listing?.slot_duration) + (Number(listing?.buffer_time) || 0)
      start = (step - (1440 - w.overnightOrigin) % step) % step
    }
    for (const s of generateSlots(listing, start, w.flexibleCloseMins ?? w.closeMins, dow)) {
      // A booking is always stored under the date on which its slot begins.
      if (toMinutes(s.start_time) >= 1440 || seen.has(s.start_time)) continue
      if (w.strictClose && !slotInWindows(s, [w])) continue
      if (endMinutes(s.end_time) > 1440) s.end_time = toTimeStr(endMinutes(s.end_time) - 1440)
      seen.add(s.start_time)
      out.push(s)
    }
  }
  return out.sort((a, b) => toMinutes(a.start_time) - toMinutes(b.start_time))
}

/** Does [start_time, end_time] fit fully inside one of the windows? */
export function slotInWindows(slot, windows) {
  const s = toMinutes(slot.start_time), e = endMinutes(slot.end_time)
  const finish = e <= s ? e + 1440 : e
  return (windows || []).some(w => s >= w.openMins && finish <= (w.flexibleCloseMins ?? w.closeMins))
}

/**
 * Apply a special day's OPTIONAL pricing override to a slot price.
 * `sched` is a dayWindows() result; on regular days (or overrides without
 * pricing) the input price passes through untouched.
 */
export function applySpecialDayPrice(price, sched, startTime) {
  const p = Number(price) || 0
  const start = startTime ? toMinutes(startTime) : null
  const pr = sched?.special && start != null
    ? sched.windows.find(w => w.openMins <= start && start < w.closeMins)
    : sched?.pricing
  if (!pr) return p
  if (pr.customPrice != null) return pr.customPrice
  const m = Number(pr.multiplier)
  if (Number.isFinite(m) && m > 0 && m !== 1) return Math.round(p * m * 100) / 100
  return p
}
