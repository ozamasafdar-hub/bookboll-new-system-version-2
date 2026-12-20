/** Preview only: checkout always uses the event's server-side payment snapshot. */
export function eventSpotAmounts(price, mode = 'full_online', factor = 100, deposit = null, feeRate = 10) {
  const scale = Number(factor) > 0 ? Number(factor) : 100
  const total = Math.max(0, Math.round((Number(price) || 0) * scale))
  const rate = Math.max(0, Math.min(100, Number(feeRate) || 0))
  const fee = Math.round(total * rate / 100)
  const online = mode === 'deposit' ? (deposit == null || deposit === '' ? fee : Math.round(Number(deposit) * scale)) : total
  return { price: total / scale, rate, platformFee: fee / scale,
    onlineDue: online / scale,
    arrivalDue: (total - online) / scale,
    hostCredit: (online - fee) / scale }
}
export function eventPaymentSummary(game) {
  if (!game || !(Number(game.payment_model_version) === 2 || game.charge?.policyVersion === 'event_join_v2')) return null
  const summary = game.payment_summary || game.charge || {}
  const mode = summary.paymentMode || game.payment_mode
  if (!['full_online', 'deposit'].includes(mode)) return null
  return { ...summary, ...(game.serviceRules ? { serviceRules: game.serviceRules } : {}), mode, currency: summary.currency || game.currency || '',
    ...(game.leaving_terms ? { leavingTerms: game.leaving_terms } : {}),
    onlineDue: Number(summary.onlineDue || 0), arrivalDue: Number(summary.arrivalDue || 0),
    platformFee: Number(summary.platformFee || 0), hostCredit: Number(summary.hostCredit || 0),
    nonRefundable: Number(summary.onlineDue || 0) > 0 }
}

/** Whole-unit suggestion; manual contributions have no Bookboll fee and are forecasts only. */
export function suggestedSpotPrice(cost, spots, mode = 'full_online', factor = 100, feeRate = 10, manualContributors = 0) {
  const scale = Number(factor) > 0 ? Number(factor) : 100
  const publicCount = Math.max(0, Math.floor(Number(spots) || 0))
  const manualCount = Math.max(0, Math.floor(Number(manualContributors) || 0))
  const rate = Math.max(0, Math.min(100, Number(feeRate) || 0))
  const units = publicCount * (1 - rate / 100) + manualCount
  if (units <= 0) return 0
  const target = Math.ceil(Math.max(0, Number(cost) || 0) * scale)
  let price = Math.ceil(target / scale / units)
  while ((price * scale - Math.round(price * scale * rate / 100)) * publicCount + price * scale * manualCount < target) price++
  return price
}
