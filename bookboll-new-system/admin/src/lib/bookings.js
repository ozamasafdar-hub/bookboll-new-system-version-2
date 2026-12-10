/**
 * Bookings — Laravel admin API for the enhanced apps/admin Bookings page.
 * Payload shape matches the existing Bookings UI (location_id, booking_date, origin).
 */
import { apiFetch } from './api.js'

/**
 * The bookings table. Filtering, sorting and paging all happen on the SERVER —
 * the browser used to pull every booking plus every lookup list (~2 MB, most of it
 * the 15k customer list) and do the work itself, which stops scaling the moment
 * bookings run to thousands.
 *
 * `params` mirrors the page's filter state one-for-one; empty values are dropped so
 * the query string stays readable.
 */
export async function fetchBookingsDashboard(params = {}, { signal } = {}) {
  const query = {}
  for (const [k, v] of Object.entries(params)) {
    if (v == null) continue
    const value = Array.isArray(v) || selectionFilters.has(k) ? selectionValues(v).join(',') : typeof v === 'string' ? v.trim() : v
    if (value !== '') query[k] = value
  }
  const res = await apiFetch('/admin/bookings/dashboard', { query, signal })
  if (!res.success || !(query.with_activity || query.analytics_only)) return res

  if (!matchesBookingFilters(query, res.data?.filters)) {
    return { success: false, message: 'Could not verify the booking filters for this report.' }
  }
  const activity = res.data.activity
  if (!completeBookingActivity(activity, !!query.activity_summary && !query.analytics_only)) {
    return { ...res, data: { ...res.data, activity: null }, activityError: 'Complete booking activity totals are unavailable for these filters.' }
  }
  return res
}

const filterDefaults = { date_basis: 'booking', sort: 'created_at', sort_dir: 'desc' }
const reportControls = new Set(['page', 'per_page', 'analytics_only', 'with_activity', 'activity_summary', 'with_customers', 'with_directory_count'])
const selectionFilters = new Set(['status','payment_status','payment_method','currency','kind','channel','purpose',
  'business_id','listing_id','venue_id','country_id','city_id'])

function selectionValues(input) {
  const entries = Array.isArray(input) ? input : String(input).split(',')
  return [...new Set(entries.filter(v => v != null).map(v => String(v).trim()).filter(Boolean))]
}

function matchesBookingFilters(query, filters) {
  if (!filters || !Object.hasOwn(filters, 'date_basis')) return false
  // Laravel echoes multi-selects as arrays, but receives them as CSV query parameters.
  for (const key of new Set([...Object.keys(query), ...Object.keys(filters)])) {
    if (reportControls.has(key)) continue
    const asked = query[key] ?? filterDefaults[key] ?? ''
    const echoed = filters[key] ?? filterDefaults[key] ?? ''
    if (selectionFilters.has(key)) {
      if (JSON.stringify(selectionValues(asked).sort()) !== JSON.stringify(selectionValues(echoed).sort())) return false
    } else if (String(asked) !== String(echoed)) return false
  }
  return true
}

function completeBookingActivity(activity, summaryOnly = false) {
  if (activity?.version !== 1 || activity.coverage?.status !== 'complete' || activity.coverage.matched !== activity.matched) return false
  const counts = ['matched', 'active', 'customers', 'identified_bookings', 'walk_in_bookings', 'slot_blocks', 'cancelled']
  return counts.every(key => Number.isSafeInteger(activity[key]) && activity[key] >= 0)
    && ['per_customer', 'repeat_pct'].every(key => activity[key] === null || Number.isFinite(activity[key]))
    && (summaryOnly && activity.detail === 'summary' || ['channels', 'statuses', 'series', 'frequency', 'hours', 'sales', 'venues'].every(key => Array.isArray(activity[key])))
}

/** Picker lists only (new-booking drawer, detail modal) — no bookings page. */
export async function fetchBookingLookups({ withCustomers = false } = {}) {
  return apiFetch('/admin/bookings/dashboard', {
    query: { lookups_only: 1, ...(withCustomers ? { with_customers: 1 } : {}) },
  })
}

/** Every row matching the current filters, for CSV export (not just this page). */
export async function fetchBookingsForExport(params = {}) {
  const rows = [], seen = new Set()
  let after = 0, through
  do {
    const res = await fetchBookingsDashboard({ ...params, with_activity:undefined, export:1, after_id:after, through_id:through, page:undefined, per_page:undefined })
    if (!res.success) return res
    through ??= res.data?.through_id
    for (const row of res.data?.bookings || []) if (!seen.has(row.id)) { seen.add(row.id); rows.push(row) }
    const next = res.data?.next_after_id
    if (next && Number(next) <= after) return {success:false,message:'Export could not advance. Try again.'}
    after = Number(next) || 0
  } while (after)
  return {success:true,data:{bookings:rows,truncated:false}}
}

export async function fetchBookingCrm(id) {
  if (!id) return { success: false, message: 'Missing booking', data: null }
  return apiFetch(`/admin/bookings/${id}/crm`)
}

export async function fetchBookingOccupancy(listingId, date) {
  return apiFetch('/admin/bookings/occupancy', {
    query: { listing_id: listingId, date },
  })
}

export async function createDashboardBooking(body) {
  return apiFetch('/admin/bookings/dashboard', { method: 'POST', body })
}

export async function updateDashboardBooking(id, body) {
  return apiFetch(`/admin/bookings/${id}/dashboard`, { method: 'PUT', body })
}

export async function cancelDashboardBooking(body) {
  return apiFetch('/admin/bookings/dashboard-cancel', { method: 'POST', body })
}

export async function collectDashboardPayment(bookingId, paymentId, body) {
  return apiFetch(`/admin/bookings/${bookingId}/payments/${paymentId}/collect`, {
    method: 'PUT',
    body,
  })
}

export async function closeOnlineCollection(id) { return apiFetch(`/admin/bookings/${id}/online-collection`, { method: 'DELETE' }) }

export async function generateDashboardPaymentLink(body) {
  return apiFetch('/admin/bookings/dashboard-payment-link', { method: 'POST', body })
}

export async function registerCustomer(body) {
  return apiFetch('/admin/customers/register', { method: 'POST', body })
}

export function firstError(res, fallback = 'Could not save booking.') {
  if (!res) return fallback
  const errors = res.errors || {}
  const first = Object.values(errors).flat().find(Boolean)
  if (first) return String(first)
  return res.message || fallback
}
