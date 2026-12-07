// Ratios use minor units on both sides, including zero- and three-decimal checkout currencies.
function transactionQuote(currency, factor, originalMinor, audMinor) {
  if (currency === 'AUD' || !/^[A-Z]{3}$/.test(currency || '') || ![1, 100, 1000].includes(Number(factor))) return null
  return { currency, factor: Number(factor), originalMinor: Number(originalMinor), audMinor: Number(audMinor) }
}

export function paymentQuote(cost, currency, factor) {
  if (cost?.status !== 'confirmed' || cost.settlement_currency !== 'AUD' || !cost.balance_transaction_id) return null
  if (cost.currency && cost.currency !== currency) return null
  if (cost.charge_amount_minor > 0 && cost.settlement_amount_minor > 0)
    return transactionQuote(currency, factor, cost.charge_amount_minor, cost.settlement_amount_minor)
  return transactionQuote(currency, factor, cost.payment_amount_minor, cost.settlement_payment_minor)
}

export function entryQuote(entry, walletCurrency) {
  if (!entry || walletCurrency !== 'AUD' || ['payout', 'payout_return'].includes(entry.kind)) return null
  if (entry.statement_conversion) return entry.statement_conversion.currency === 'AUD' ? null : entry.statement_conversion
  const meta = entry.metadata || {}
  const currency = meta.original_currency || entry.payment?.currency
  const factor = entry.original_minor_factor
  if (entry.kind === 'offline_fee' && meta.original_currency)
    return transactionQuote(currency, factor, meta.original_amount_minor, meta.amount_minor)
  const source = paymentQuote(entry.payment?.processing_cost, currency, factor)
  if (source?.audMinor > 0 && source.originalMinor > 0) return source
  if (entry.kind === 'payment' && meta.balance_transaction_id)
    return transactionQuote(currency, factor, meta.original_amount_minor, entry.gross_minor)
  return null
}

export function originalEntryFee(entry) {
  const amount = entry?.metadata?.original_amount_minor
  if (entry?.kind !== 'offline_fee' || amount == null) return null
  return (entry.amount_minor > 0 ? 1 : -1) * amount
}

export function originalPlatformFee(entry) {
  if (entry?.statement_conversion) return null
  const meta = entry?.metadata
  const fee = meta?.original_fee_minor ?? (meta?.membership_reference ? entry.payment?.financial_context?.net_fee_minor : null)
  return fee == null ? null : -fee
}

export function processingEquivalent(entry) {
  if (entry?.statement_conversion) return null
  const cost = entry?.payment?.processing_cost
  if (cost?.status !== 'confirmed' || cost.amount_minor == null || -entry.processing_minor !== cost.settlement_fee_minor) return null
  return -cost.amount_minor
}

export function netEquivalent(entry) {
  if (entry?.kind !== 'payment' || entry.statement_conversion) return null
  const gross = entry.metadata?.original_amount_minor
  const platform = originalPlatformFee(entry)
  const processing = processingEquivalent(entry)
  if (gross == null || platform == null || processing == null ||
      entry.amount_minor !== entry.gross_minor + entry.platform_minor + entry.processing_minor) return null
  return Number(gross) + platform + processing
}

export function earningsQuote(row) {
  if (!row?.stripe_transaction || row.currency !== 'AUD' || row.gross_minor == null) return null
  return transactionQuote(row.original_currency, row.original_factor, row.original_minor, row.gross_minor)
}

export function equivalentLabel(minor, quote, recordedMinor, allocatedMinor) {
  if (minor == null || minor === '' || !Number.isSafeInteger(Number(minor)) || !quote) return ''
  let value = recordedMinor ?? allocatedMinor
  if (value == null) {
    if (!(quote.originalMinor > 0 && quote.audMinor > 0)) return ''
    value = Math.sign(minor) * Math.round(Math.abs(minor) * quote.originalMinor / quote.audMinor)
  }
  if (value === '' || !Number.isSafeInteger(Number(value))) return ''
  const digits = Math.log10(quote.factor)
  const amount = new Intl.NumberFormat(undefined, {style: 'currency', currency: quote.currency,
    currencyDisplay: 'code', minimumFractionDigits: digits, maximumFractionDigits: digits}).format(Number(value) / quote.factor)
  return recordedMinor == null ? '≈ ' + amount : amount
}
