/**
 * Laravel-backed booking adapter for ListingDetail.vue.
 * Same function names as booking.js for the I/O that hits a database;
 * quoting / payment-plan math stay in booking.js.
 */
import { apiFetch, getCustomerToken, setCustomerToken } from '../lib/api.js'
import { trackBookingConversion } from '../lib/bookingConversions.js'
import { redemptionFields } from '../lib/checkoutRewards.js'
import { createdBookingCurrency } from '../lib/bookingCurrency.js'
import { mapCustomerBooking } from '../lib/customerBookingPresentation.js'
import { checkoutSlots, checkoutAddonIds, slotCount } from '../lib/slotSelection.js'
export { mapCustomerBooking } from '../lib/customerBookingPresentation.js'

/** UI payment method → the API's payment_method enum. */
export const PAY_MAP = {
  cash: 'cash_on_arrival',
  deposit: 'deposit_remaining_on_arrival',
  online: 'online_payment',
}

export { holdToken } from '../lib/holdSession.js'



function hm(t) {
  return String(t || '').slice(0, 5)
}

function mapSlot(s) {
  const available = !!s.available
  return {
    start_time: hm(s.start_time),
    end_time: hm(s.end_time),
    price: Number(s.price) || 0,
    original_price: Number(s.original_price ?? s.price) || 0,
    last_minute_discount_pct: Number(s.last_minute_discount_pct) || 0,
    available,
    booked: !available,
    past: false,
    spacesLeft: Number(s.available_count ?? (available ? 1 : 0)),
    capacity: Number(s.max_bookings_per_slot || s.capacity || 1),
    slotCountLimit: Number(s.slot_count_limit ?? s.max_bookings_per_slot ?? 1),
  }
}

export async function loadDayAvailability(listing, date) {
  const res = await apiFetch('/fetch-time-slots', { query: { listing_id: listing.id, date } })
  const raw = Array.isArray(res.data?.timeSlots) ? res.data.timeSlots : []
  const slots = raw.map(mapSlot)
  const msg = res.message || ''
  const holiday = /holiday/i.test(msg)
  const none = !slots.length
  // A calendar that has not been RELEASED yet is not a closed day. The server
  // says which it is; the old code collapsed every failed reply into the flat
  // word "Closed", which reads as "this venue never opens then" rather than
  // "not out yet, check back".
  const notOpenYet = res.errors?.reason === 'not_open_yet'

  return {
    slots,
    closed: none && (holiday || /no available/i.test(msg) || !res.success),
    closedName: holiday ? 'Holiday' : (none ? 'Closed' : ''),
    // Shown verbatim when present — the server already phrased it for a reader.
    notice: notOpenYet ? msg : '',
    opensOn: notOpenYet ? (res.errors?.opens_on || '') : '',
    special: false,
    // The venue's own currency, resolved server-side the same way the booking is
    // charged. Carried even on a closed day, so an empty state can still label itself.
    currency: res.data?.currency || '',
  }
}

export function dayScheduleInfo(_listing, _date, avail) {
  if (avail?.closed) return { closed: true, name: avail.closedName || 'Closed', notice: avail.notice || '', windows: [] }
  if (avail?.special) return { closed: false, special: true, name: avail.closedName || 'Special schedule', windows: [{}] }
  return { closed: false, windows: [{}] }
}

export function buildDaySlots(_listing, _date, avail) {
  return avail?.slots || []
}

export async function loadMonthAvailability(listing, fromISO, toISO) {
  const slotsByDate = {}
  const from = new Date(fromISO + 'T00:00:00')
  const to = new Date(toISO + 'T00:00:00')
  const today = new Date(); today.setHours(0, 0, 0, 0)
  const days = []
  for (let d = new Date(from); d <= to; d.setDate(d.getDate() + 1)) {
    if (d < today) continue
    const z = n => String(n).padStart(2, '0')
    days.push(`${d.getFullYear()}-${z(d.getMonth() + 1)}-${z(d.getDate())}`)
  }
  const chunk = 7
  for (let i = 0; i < days.length; i += chunk) {
    const slice = days.slice(i, i + chunk)
    const results = await Promise.all(slice.map(date => loadDayAvailability(listing, date)))
    slice.forEach((date, idx) => { slotsByDate[date] = results[idx]?.slots || [] })
  }
  return { slotsByDate }
}

export function cheapestAvailableForDay(_listing, date, month) {
  const slots = month?.slotsByDate?.[date] || []
  let min = Infinity
  for (const s of slots) {
    if (s.available && Number(s.price) < min) min = Number(s.price)
  }
  return min === Infinity ? null : min
}

export async function holdSlots(listing, date, slots, { purpose = 'booking' } = {}) {
  if (!slots?.length) return { ok: true }
  let earliest = null
  for (const s of slots) {
    const res = await apiFetch('/lock-slot', {
      method: 'POST',
      body: { listing_id: listing.id, date, start_time: hm(s.start_time), end_time: hm(s.end_time),
        hold_purpose: purpose, slot_count: purpose === 'booking' ? slotCount(s) : 1 },
    })
    if (!res.success) return { ok: false, start_time: s.start_time, reason: res.message }
    const until = res.data?.locked_until
    if (until) {
      const t = new Date(until).getTime()
      earliest = earliest ? Math.min(earliest, t) : t
    }
  }
  return { ok: true, expiresAt: earliest ? new Date(earliest).toISOString() : null }
}

export async function releaseSlot(listing, date, slot) {
  await apiFetch('/unlock-slot', {
    method: 'POST',
    body: { listing_id: listing.id, date, start_time: hm(slot.start_time), end_time: hm(slot.end_time) },
  })
}

export async function releaseHolds(listing, date = null) {
  await apiFetch('/unlock-all-slots', {
    method: 'POST',
    body: { listing_id: listing?.id || undefined, date: date || undefined },
  })
}

export async function resolveFacilityCommission(listing) {
  const n = Number(listing?.commission_rate)
  return Number.isFinite(n) && n > 0 ? n : 15
}

function guestPwKey(email) {
  return 'bb_guest_pw:' + String(email || '').trim().toLowerCase()
}

async function ensureLaravelCustomer(customer) {
  if (getCustomerToken()) return { ok: true }
  const email = String(customer?.email || '').trim()
  const name = String(customer?.full_name || customer?.name || 'Guest').trim() || 'Guest'
  const phone = String(customer?.phone || '').replace(/\D/g, '') || '00000000'
  if (!email) return { error: 'Please add your email to book.' }

  const stored = (() => { try { return localStorage.getItem(guestPwKey(email)) || '' } catch { return '' } })()
  if (stored) {
    const login = await apiFetch('/customer/login', { method: 'POST', body: { email, password: stored } })
    if (login.success && login.data?.token) {
      setCustomerToken(login.data.token)
      return { ok: true, user: login.data.user }
    }
  }

  const password = (window.crypto?.randomUUID?.() || (Date.now() + 'Aa1xxxxx')).replace(/-/g, '').slice(0, 12) + 'Aa1'
  const reg = await apiFetch('/register', {
    method: 'POST',
    body: { name, email, phone, password, password_confirmation: password },
  })
  if (reg.success && reg.data?.token) {
    try { localStorage.setItem(guestPwKey(email), password) } catch { /* ignore */ }
    setCustomerToken(reg.data.token)
    return { ok: true, user: reg.data.user }
  }

  if (stored === '' && /already exists/i.test(reg.message || '')) {
    return { error: 'An account with this email already exists. Please sign in to complete booking.' }
  }
  return { error: reg.message || 'Could not start checkout.' }
}

function bookingPayload({ listing, location, selectionByDate, addons, players, customer, payment, surface = 'marketplace' }) {
  const slots = checkoutSlots(selectionByDate, players)
  if (!slots.length) return { error: 'Please pick at least one time slot.' }
  const addonIds = checkoutAddonIds(addons)

  return {
    venue_id: location?.id || listing.venue_id || listing.location_id,
    listing_id: listing.id,
    slots,
    payment_method: PAY_MAP[payment.method],
    add_ons: addonIds.length ? addonIds : undefined,
    phone: customer?.phone || undefined,
    promocode: payment?.promocode || null,
    use_booking_credit:surface === 'marketplace' && payment?.use_booking_credit === true,
    ...(payment?.tax_fingerprint ? { tax_fingerprint: payment.tax_fingerprint } : {}),
    ...(payment?.provider_reward ? { provider_reward:payment.provider_reward } : {}),
    booking_credit_quote_id:surface === 'marketplace' && payment?.use_booking_credit ? payment.booking_credit_quote_id : null,
    // The server must verify the storefront and resolve commission from the
    // merchant's plan at booking time. Never accept a client-supplied fee rate.
    surface: surface === 'site' ? 'site' : 'marketplace',
    ...(surface === 'marketplace' ? redemptionFields(payment?.rewards) : {}),
  }
}

export async function quoteBookingTax(options) {
  const body = bookingPayload(options)
  if (body.error) return body
  const res = await apiFetch('/customer/bookings/tax-quote', { method: 'POST', body })
  if (!res.success) return { error: res.message || 'Could not check the total.' }
  return res.data
}

export async function createCustomerBookingsMulti({
  listing, location, selectionByDate, addons = [], players = 1, customer,
  payment = null, surface = 'marketplace', siteCashEnabled = false, requestId, onRedirect,
}) {
  if (!Object.hasOwn(PAY_MAP, payment?.method)) return { error: 'Please choose a payment method to continue.' }
  if (surface === 'site' && payment.method === 'cash' && !siteCashEnabled) return { error: 'Cash on arrival is unavailable for this listing.' }
  const auth = await ensureLaravelCustomer(customer)
  if (auth.error) return { error: auth.error }

  let payload
  try { payload = bookingPayload({ listing, location, selectionByDate, addons, players, customer, payment, surface }) }
  catch (error) { return { error: error.message } }
  if (payload.error) return payload

  if (requestId) payload.request_id = await requestId(payload)
  const method = payload.payment_method
  if (method === 'online_payment' || method === 'deposit_remaining_on_arrival') {
    const res = await apiFetch('/customer/payments/create-checkout-session', { method: 'POST', body: payload })
    if (!res.success) return { error: res.message || 'Could not start payment.' }
    if (res.data?.free_booking && res.data?.bookings) {
      if (res.data.booking_conversion) await trackBookingConversion('Schedule', res.data.booking_conversion)
      await releaseHolds(listing)
      return { bookings: (res.data.bookings || []).map(b => b.id || b), currency: createdBookingCurrency(res.data.bookings, location), creditUsed: Number(res.data.credit_used || 0) }
    }
    if (res.data?.session_id) onRedirect?.(res.data.session_id)
    if (res.data?.session_id && res.data.replayed) {
      return { redirect: true, verify: res.data.session_id }
    }
    if (res.data?.url) {
      const tracked = await trackBookingConversion('InitiateCheckout', res.data.checkout_conversion)
      // Give the browser's tag transports a turn before leaving for Stripe.
      if (tracked) await new Promise(resolve => setTimeout(resolve, 200))
      window.location.href = res.data.url
      return { redirect: true, bookings: [], currency: createdBookingCurrency(null, location) }
    }
    return { error: res.message || 'Failed to create checkout session.' }
  }

  const res = await apiFetch('/customer/bookings/create', { method: 'POST', body: payload })
  if (!res.success) return { error: res.message || 'Could not create the booking.' }
  if (res.data?.booking_conversion) await trackBookingConversion('Schedule', res.data.booking_conversion)
  await releaseHolds(listing)
  const bookings = (res.data?.bookings || []).map(b => b.id || b)
  return { bookings, currency: createdBookingCurrency(res.data?.bookings, location) }
}

function bookingList(res) {
  const d = res?.data
  if (Array.isArray(d?.bookings)) return d.bookings
  if (Array.isArray(d?.data)) return d.data
  if (Array.isArray(d)) return d
  return []
}

export async function loadCustomerBookings() {
  const [upcoming, recent] = await Promise.all([
    apiFetch('/customer/bookings/upcoming'),
    apiFetch('/customer/bookings/recent'),
  ])
  const ok = upcoming.success || recent.success
  if (!ok) {
    return { error: upcoming.message || recent.message || 'Could not load bookings.', bookings: [] }
  }
  const seen = new Set()
  const bookings = []
  for (const row of [...bookingList(upcoming), ...bookingList(recent)]) {
    if (row?.id == null || seen.has(row.id)) continue
    seen.add(row.id)
    bookings.push(mapCustomerBooking(row))
  }
  return { bookings }
}

export async function previewCustomerCancellation(id) {
  const res = await apiFetch('/customer/bookings/cancellation-preview', { query: { booking_id: id } })
  return res.success ? res.data : { error: res.message || 'Could not load the refund estimate.' }
}

export async function requestCustomerCreditReview(id) {
  const res = await apiFetch('/customer/bookings/credit-refund-review', {method:'POST',body:{booking_id:id}})
  return res.success ? {ok:true} : {error:res.message || 'Could not send the review request.'}
}

export async function cancelCustomerBooking(id, reason, fingerprint, deliveryMethod='online', customerAgreed=false) {
  const res = await apiFetch('/customer/bookings/cancel', {
    method: 'POST',
    body: { booking_id: id, cancel_reason: reason || undefined, fingerprint, delivery_method:deliveryMethod, customer_agreed:customerAgreed },
  })
  if (!res.success) return { error: res.message || 'Sorry — the booking could not be cancelled. Please try again.' }
  return { ok: true, booking: res.data?.booking, cancellation: res.data?.cancellation }
}

/**
 * The bookings a Stripe checkout just paid for. Stripe sends the customer back to
 * /thank-you with the ids, so the page can confirm exactly what was booked.
 */
export async function loadBookingsByIds(ids) {
  const list = (Array.isArray(ids) ? ids : String(ids || '').split(','))
    .map(v => String(v).trim()).filter(Boolean)
  if (!list.length) return []

  const res = await apiFetch('/customer/bookings/by-ids', { query: { booking_ids: list.join(',') } })
  if (!res.success) return []

  return bookingList(res).map(mapCustomerBooking)
}
