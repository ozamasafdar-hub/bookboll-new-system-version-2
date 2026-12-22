import { mapCustomerBooking } from './customerBookingPresentation.js'
import { fmtRange12, toMinutes } from './slots.js'

const pause = ms => new Promise(resolve => setTimeout(resolve, ms))

function positiveId(value) {
  return /^[1-9]\d*$/.test(String(value)) && Number.isSafeInteger(Number(value)) ? Number(value) : null
}

function firstId(ids) {
  return positiveId(Array.isArray(ids) ? ids[0] : String(ids || '').split(',')[0])
}

// The return URL is a pointer, never a receipt. A supplied session, even a
// malformed one, takes precedence over every other query parameter.
export async function recoverBookingOrder({
  sessionId, bookingIds, listingId, brandOwner, apiFetch, trackBookingConversion,
  isCurrent = () => true, delay = pause, onSettled = () => {},
}) {
  const scope = brandOwner ? { brand_owner: brandOwner } : {}
  const unknown = { status: 'unknown' }
  let anchor = firstId(bookingIds)
  if (sessionId !== undefined) {
    if (typeof sessionId !== 'string' || !/^cs_[a-zA-Z0-9_]+$/.test(sessionId)) return unknown
    anchor = null
    for (let attempt = 0; attempt < 4; attempt++) {
      if (!isCurrent()) return unknown
      const response = await apiFetch('/customer/payments/checkout-session/' + encodeURIComponent(sessionId), {
        query: scope, timeout: 12000,
      })
      if (!isCurrent() || !response?.success) return unknown
      const payment = response.data
      if (payment?.source && payment.source !== 'customer') return unknown
      if (payment?.status === 'cancelled' && payment.checkout_status === 'expired') {
        return { status: 'expired' }
      }
      if (payment?.status === 'completed') {
        onSettled(sessionId)
        anchor = firstId(payment.booking_ids)
        // Analytics must never delay rendering a customer's receipt.
        if (payment.conversion) trackBookingConversion('Purchase', payment.conversion)
        if (payment.booking_conversion) trackBookingConversion('Schedule', payment.booking_conversion)
        break
      }
      if (payment?.status !== 'processing' || attempt === 3) return { status: 'pending' }
      await delay(1500)
    }
  }
  if (!anchor || !isCurrent()) return unknown
  const response = await apiFetch('/customer/bookings/order', {
    query: { ...scope, booking_id: anchor }, timeout: 12000,
  })
  if (!isCurrent() || !response?.success) return unknown
  const { status, checkout_reference: reference, bookings } = response.data || {}
  if (!Array.isArray(bookings) || !bookings.some(row => positiveId(row.id) === anchor)
      || new Set(bookings.map(row => positiveId(row.id))).size !== bookings.length
      || bookings.some(row => !positiveId(row.id) || (listingId && String(row.listing_id) !== String(listingId)))
      || !['confirmed', 'changed', 'pending', 'cancelled'].includes(status)) return unknown

  const rows = bookings.map(row => ({
    ...mapCustomerBooking(row), gameSize:Number(row.game_size)||0,
    listingId: row.listing_id, venueId: row.venue_id, timezone: row.timezone,
    paid: row.paid_amount == null ? null : Number(row.paid_amount),
    credit: row.booking_credit == null ? null : Number(row.booking_credit),
    entryRule: row.entry_rule || '',
  }))
  return { status, reference, rows }
}

export function groupBookingTimes(rows) {
  const groups = new Map()
  for (const row of rows) {
    const key = JSON.stringify([row.booking_date, row.start_time, row.end_time, row.venueId, row.listingId, row.timezone])
    if (!groups.has(key)) groups.set(key, { key, first: row, units: [] })
    groups.get(key).units.push(row)
  }
  return Array.from(groups.values()).sort((a, b) =>
    a.first.booking_date.localeCompare(b.first.booking_date) || toMinutes(a.first.start_time) - toMinutes(b.first.start_time))
}

export function canShareBooking(row) {
  return row.booking_status === 'confirmed' && row.payment_status !== 'refunded' &&
    !!row.listingId && !!row.booking_date && !!row.start_time && !!row.end_time
}

export function venueDay(date, arabic) {
  if (!date) return ''
  return new Date(date + 'T00:00:00').toLocaleDateString(arabic ? 'ar' : 'en-GB', {
    weekday: 'short', day: 'numeric', month: 'short', year: 'numeric',
  })
}

export function venueTime(row, arabic) {
  const nextDay = toMinutes(row.end_time) <= toMinutes(row.start_time) || toMinutes(row.end_time) >= 1440
  const range = fmtRange12(row.start_time, row.end_time)
  return (arabic ? range.replaceAll('AM', 'ص\u200e').replaceAll('PM', 'م\u200e') : range)
    + (nextDay ? ' (+1)' : '')
}

// This is a public listing URL with a schedule in the message. Keep private
// order identifiers, customer data and payment/return parameters out of both.
export function scheduleMessage(rows, { base, slug, arabic = false }) {
  if (!rows.length || !rows.every(canShareBooking)) return ''
  const links = new Set()
  const lines = groupBookingTimes(rows).map(({ first, units }) => {
    const url = new URL(base)
    url.search = ''
    url.hash = ''
    url.pathname = url.pathname.replace(/\/$/, '') + (arabic ? '/ar' : '') + '/listings/' + encodeURIComponent(first.listingId)
    if (slug) url.searchParams.set('b', slug)
    links.add(url.href)
    return [first.locationName, first.listingName, venueDay(first.booking_date, arabic),
      venueTime(first, arabic), first.timezone, units.length > 1 && '×' + units.length].filter(Boolean).join(' · ')
  })
  return [arabic ? 'مواعيد اللعب' : 'Our playing times', ...lines, '', ...links].join('\n')
}
