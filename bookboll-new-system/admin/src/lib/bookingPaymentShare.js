// Payment link cards describe a whole order. A collection in the drawer can instead
// describe just one booking's allocation of the same order.
function deadlineLabel(timestamp, zone) {
  const options = {
    day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit',
    hour12: true, timeZoneName: 'shortOffset', timeZone: zone || 'UTC',
  }
  try {
    return new Intl.DateTimeFormat('en-GB', options).format(timestamp)
  } catch {
    return new Intl.DateTimeFormat('en-GB', { ...options, timeZone: 'UTC', timeZoneName: 'short' }).format(timestamp)
  }
}

export function paymentRequest(link, now = Date.now()) {
  const count = Number(link.booking_count ?? link.booking_ids?.length ?? 1)
  const amount = Number(link.checkout_total_amount ?? link.total_amount)
  const currency = String(link.currency || '').toUpperCase()
  const url = link.link
  const cancel = link.cancel_unpaid_at ? Date.parse(link.cancel_unpaid_at) : Infinity
  const expires = link.expires_at ? Date.parse(link.expires_at) : Infinity
  const cutoff = Math.min(cancel, expires)
  if (link.status === 'paid') return { error: 'Payment received.' }
  if (cutoff <= now || link.status === 'expired') return { error: 'This payment link has expired.' }
  if ((link.status && !['offered', 'creating', 'open'].includes(link.status))
    || !/^https?:\/\//i.test(url) || !/^[A-Z]{3}$/.test(currency)
    || !Number.isFinite(amount) || amount <= 0 || !Number.isInteger(count) || count < 1
    || Number.isNaN(cutoff)) {
    return { error: 'Payment link unavailable. Refresh the booking to check its status.' }
  }

  const price = new Intl.NumberFormat('en', {
    style: 'currency', currency, currencyDisplay: 'code',
  }).format(amount).replace(/\u00a0/g, ' ')
  const plural = count > 1
  const refs = (link.booking_references || []).filter(Boolean)
  const lines = [`Hi! Please pay ${price} for your ${plural ? count + ' bookings' : 'booking'} through Bookboll.`]
  if (refs.length) {
    const more = refs.length > 3 ? ` and ${refs.length - 3} more` : ''
    lines.push(`Booking ${plural ? 'references' : 'reference'} · ${refs.slice(0, 3).join(', ')}${more}`)
  }

  const deadlines = []
  if (expires < cancel) {
    deadlines.push(`This link expires on ${deadlineLabel(expires, link.venue_timezone)}.`)
  }
  if (Number.isFinite(cancel)) {
    // A forwarded message must not imply that the clock starts again on receipt.
    const minutes = Number(link.cancel_after_minutes)
    const window = minutes > 0 ? ` (${minutes} minutes from link creation)` : ''
    const effect = plural ? 'Any unpaid bookings will be cancelled automatically.' : 'Your booking will be cancelled automatically if unpaid.'
    deadlines.push(`Please pay by ${deadlineLabel(cancel, link.venue_timezone)}${window}. ${effect}`)
  }
  if (deadlines.length) lines.push('', ...deadlines)
  lines.push('', link.requires_account ? 'Sign in or create a Bookboll account to pay.' : 'Pay securely here', url)
  return {
    title: plural ? 'Bookboll booking payments' : 'Bookboll booking payment',
    message: lines.join('\n'), url, price, count, cutoff, deadlines, timed: Number.isFinite(cancel),
  }
}
