import { billingDate, datedTermPricing, prepaidAccess } from './membershipBilling.js'

export function membershipCancellation(m) {
  if (m.auto_status === 'trialing' || (m.trial && m.status === 'active')) {
    return 'Cancelling ends your free trial immediately. You won’t be charged.'
  }
  if (m.payment_option === 'monthly' && m.package_cancel === 'term_end') {
    return 'All agreed instalments remain due through the end of the term.'
  }
  if (datedTermPricing(m) && m.payment_option === 'monthly') {
    return 'Future instalments stop. Access ends after your paid month or on ' + billingDate(m.term_ends_on) + ', whichever comes first.'
  }
  if (m.package_months && m.package_cancel === 'period_end' && m.payment_option === 'monthly') {
    return 'Future instalments stop. Access ends after your current paid month.'
  }
  if (prepaidAccess(m)) return 'Access ends immediately. Any unused visits are lost.'
  if (m.billing_mode === 'automatic' && m.commitment_ends_on) {
    return 'Cancellation takes effect on the first allowed date after the minimum term ending ' + billingDate(m.commitment_ends_on) + '.'
  }
  if (m.cancel_mode === 'period_end' && (m.billing_mode === 'automatic' || m.status === 'active')) {
    return 'Cancellation takes effect at the end of your paid period.'
  }
  return 'Cancellation ends access immediately.'
}

export function leaveEventMessage(request, mode, now = Date.now()) {
  if (request.payment_status !== 'paid') return 'Your spot will open for another player.'
  if ((request.paid_mode || mode) === 'deposit') return 'You will lose your deposit if you leave.'
  if (!Number.isFinite(Date.parse(request.credit_deadline))) return 'No refund deadline is available. Check with Bookboll before leaving.'
  if (Date.parse(request.credit_deadline) < now) return 'The refund deadline has passed. You won’t receive a refund.'
  return (request.leaving_terms || 'You qualify for a full refund.') + ' Check My Wallet after cancellation.'
}

export function eventMarketplacePath({ path, query = {}, hash = '' }) {
  if (!/^\/(?:ar\/)?(?:games(?:\/[a-z0-9-]+(?:\/requests)?)?|my-games)\/?$/i.test(path)) return ''
  const keep = new URLSearchParams()
  for (const key of ['invite', 'chat', 'payment']) {
    if (typeof query[key] === 'string' && query[key]) keep.set(key, query[key])
  }
  // A private invitation must remain in the fragment, never in a request URL.
  return path + (keep.size ? '?' + keep : '') + (hash.startsWith('#player=') ? hash : '')
}

export function formatServiceMoney(value, currency) {
  if (!/^[A-Z]{3}$/.test(currency || '')) return 'Amount unavailable'
  return new Intl.NumberFormat(undefined, { style: 'currency', currency, currencyDisplay: 'code' }).format(Number(value))
}
