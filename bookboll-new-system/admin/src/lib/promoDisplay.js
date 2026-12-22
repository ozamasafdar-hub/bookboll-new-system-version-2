// Dates in the dashboard response are ISO days. Compare the same way as
// isCodeLive, without shifting date-only values into the viewer's time zone.
export function promoStatus(code, today = new Date().toISOString().slice(0, 10)) {
  if (code.valid_to && code.valid_to < today) return 'Expired'
  if (code.status !== 'active') return 'Inactive'
  if (code.valid_from && code.valid_from > today) return 'Scheduled'
  if (Number(code.usage_limit) > 0 && Number(code.usage_count) >= Number(code.usage_limit)) return 'Fully used'
  return 'Active'
}

export function promoAmount(amount, currency) {
  const value = Number(amount).toLocaleString(undefined, { maximumFractionDigits: 3 })
  return currency ? `${currency} ${value}` : value
}

export function promoValue(code) {
  return code.discount_type === 'percentage'
    ? `${promoAmount(code.discount_value)}%`
    : promoAmount(code.discount_value, code.currency)
}

// A percentage code can be used in multiple currencies. Never label the sum
// with the first redemption's currency or assume a currency for legacy rows.
export function redemptionTotals(rows) {
  const totals = new Map()
  for (const row of rows) {
    const currency = (row.currency || '').trim().toUpperCase()
    if (!totals.has(currency)) totals.set(currency, { currency, orders: 0, discounts: 0 })
    const total = totals.get(currency)
    total.orders += Number(row.order_amount || 0)
    total.discounts += Number(row.discount_amount || 0)
  }
  return Array.from(totals.values())
}
