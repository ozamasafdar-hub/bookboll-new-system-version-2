export const eventPaymentModes = [
  ['full_online', 'Full online · 20%'], ['deposit', 'Deposit · 30% fee'], ['legacy', 'Earlier payment terms'],
]

export function eventPaymentTerms(event) {
  const policy = event?.payment_policy || {}
  const mode = Number(event?.payment_model_version) >= 2 && ['full_online', 'deposit'].includes(event?.payment_mode)
    ? event.payment_mode : 'legacy'
  return {
    mode,
    label: mode === 'full_online' ? 'Full online' : mode === 'deposit' ? 'Deposit + on arrival' : 'Earlier payment terms',
    rate: Number(policy.eventFeeRate || (mode === 'full_online' ? 20 : mode === 'deposit' ? 30 : 0)),
    currency: policy.currency || event?.currency || '',
    price: Number(policy.spotPrice ?? event?.price_per_person ?? 0),
    online: Number(policy.onlineDue || 0), arrival: Number(policy.arrivalDue || 0),
    platform: Number(policy.platformFee || 0), credit: Number(policy.hostCredit || 0),
    minimum: Number(policy.minimumSpotPrice || 0),
  }
}

/** Sum only receipt-backed server totals, preserving currency and integer units. */
export function eventFinancialTotals(events) {
  const groups = new Map(), seen = new Set()
  const fields = ['online_collected','online_refunded','online_disputed','online_net','refund_pending','platform_fee','host_credit','arrival_due']
  for (const event of events) {
    for (const row of event.payment_totals || []) {
      const key = `${event.id}|${row.currency}`
      if (!row.currency || seen.has(key)) continue
      seen.add(key)
      const result = groups.get(row.currency) || {currency:row.currency, paid_spots:0, refunded_spots:0, pending_payments:0,refund_pending_spots:0}
      for (const field of fields) result[field+'_minor'] = (result[field+'_minor'] || 0) + Number(row[field+'_minor'] || 0)
      for (const field of ['paid_spots','refunded_spots','pending_payments','refund_pending_spots']) result[field] += Number(row[field] || 0)
      groups.set(row.currency,result)
    }
  }
  return [...groups.values()].sort((a,b) => a.currency.localeCompare(b.currency))
}

export function eventMoney(value, currency, minor = false) {
  const format = new Intl.NumberFormat(undefined, {style:'currency',currency:currency || 'USD',currencyDisplay:'code'})
  const factor = 10 ** format.resolvedOptions().maximumFractionDigits
  return format.format(Number(value || 0) / (minor ? factor : 1))
}
