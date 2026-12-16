// All values are supplied by the payout guard. Never infer bank cash from the ledger.
export function payoutStatus(review, manual = false, attempted = false) {
  if (review.blocked_reason) return 'Payout on hold'
  if (manual) return 'Verify bank funds manually'
  if (review.bank_minor == null) return attempted ? 'Bank balance unavailable' : 'Bank check needed'
  if (review.max_debit_minor === 0) return 'No funds available for payout'
  return review.debit_minor ? 'Payout covered at review' : 'Bank funds checked'
}

export function payoutLines(review) {
  const verified = review.bank_minor != null
  const sign = verified ? -1 : 1
  return [
    ...(verified ? [['Wise sandbox balance', review.bank_minor]] : []),
    ['Protected customer credit', sign * review.credit_minor],
    ['Bookboll transfers on hold', sign * review.company_held_minor],
    ['Provider transfers on hold', sign * review.provider_held_minor],
    ...(review.debit_minor ? [['This payout', sign * review.debit_minor]] : []),
    ...(verified ? [[review.debit_minor ? 'Free cash after payout' : 'Free bank cash', review.remaining_minor]] : []),
  ].map(([label, value]) => [label, value || 0])
}
