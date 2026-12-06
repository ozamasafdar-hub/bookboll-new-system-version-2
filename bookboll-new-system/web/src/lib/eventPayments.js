/** Preview only: checkout always uses the event's server-side payment snapshot. */
export function eventSpotAmounts(price, mode = 'full_online', factor = 100) {
  const scale = Number(factor) > 0 ? Number(factor) : 100
  const total = Math.max(0, Math.round((Number(price) || 0) * scale))
  const rate = mode === 'deposit' ? 30 : 20
  const fee = Math.round(total * rate / 100)
  return { price: total / scale, rate, platformFee: fee / scale,
    onlineDue: (mode === 'deposit' ? fee : total) / scale,
    arrivalDue: (mode === 'deposit' ? total - fee : 0) / scale,
    hostCredit: (mode === 'deposit' ? 0 : total - fee) / scale }
}
export function eventPaymentSummary(game) {
  if (!game || !(Number(game.payment_model_version) === 2 || game.charge?.policyVersion === 'event_join_v2')) return null
  const summary = game.payment_summary || game.charge || {}
  const mode = summary.paymentMode || game.payment_mode
  if (!['full_online', 'deposit'].includes(mode)) return null
  return { ...summary, mode, currency: game.currency || summary.currency || '',
    onlineDue: Number(summary.onlineDue || 0), arrivalDue: Number(summary.arrivalDue || 0),
    platformFee: Number(summary.platformFee || 0), hostCredit: Number(summary.hostCredit || 0),
    nonRefundable: Number(summary.onlineDue || 0) > 0 }
}
