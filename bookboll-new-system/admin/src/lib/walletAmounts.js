import { equivalentLabel, entryQuote, earningsQuote } from './settlementEstimates.js'
import { walletMoney } from './walletDirectory.js'

const sameCurrencyQuote = (original, wallet, factor) => original && original === wallet
  ? { currency: wallet, factor: Number(factor), originalMinor: 1, audMinor: 1 } : null

export function walletEntryQuote(entry, currency, factor = 100) {
  if (!entry || ['payout', 'payout_return'].includes(entry.kind)) return null
  // A credit purchase has its own checkout; its funding receipt can have a different rate.
  if (entry.metadata?.credit_use_id) return entry.statement_conversion || null
  return entryQuote(entry, currency) || sameCurrencyQuote(
    entry.statement_conversion?.currency || entry.metadata?.original_currency || entry.payment?.currency, currency, factor)
}

export function walletEarningsQuote(row) {
  if (!row) return null
  if (row.statement_conversion) return row.statement_conversion
  const meta = row.metadata || {}
  if (meta.credit_use_id) return null
  if (/^[A-Z]{3}$/i.test(meta.original_currency) && meta.conversion?.amount_minor > 0 && meta.original_amount_minor > 0)
    return {currency: meta.original_currency, factor: currencyFactor(meta.original_currency),
      originalMinor: meta.original_amount_minor, audMinor: meta.conversion.amount_minor}
  return earningsQuote(row) || sameCurrencyQuote(row.original_currency, row.currency, row.original_factor)
}

function currencyFactor(currency) {
  return 10 ** new Intl.NumberFormat('en', {style: 'currency', currency}).resolvedOptions().maximumFractionDigits
}

export function walletAmountLabels({minor, currency = 'AUD', factor = 100, quote, recordedMinor, allocatedMinor, signed = false}) {
  if (minor == null || minor === '' || !Number.isSafeInteger(Number(minor)))
    return {primary: '—', secondary: '', explanation: 'Amount unavailable'}
  const wallet = (signed && Number(minor) > 0 ? '+' : '') + walletMoney(minor, currency, factor)
  // Original sale metadata can remain positive after a refund. It is not the
  // original-currency value of a negative net movement; use its conversion instead.
  const directionMatches = value => value != null && value !== '' && Number.isSafeInteger(Number(value)) &&
    Math.sign(Number(value)) === Math.sign(Number(minor))
  recordedMinor = directionMatches(recordedMinor) ? recordedMinor : undefined
  allocatedMinor = directionMatches(allocatedMinor) ? allocatedMinor : undefined
  // Historical entries can have settlement amounts without checkout metadata.
  if (quote && (!/^[A-Z]{3}$/i.test(quote.currency) || !Number.isInteger(Math.log10(quote.factor)) || quote.factor < 1 || quote.factor > 1e6)) quote = null
  const same = quote?.currency === currency
  // Same-currency records need no conversion or approximation, including net amounts.
  let original = same ? wallet : equivalentLabel(minor, quote, recordedMinor, allocatedMinor)
  if (!same && original && signed && Number(minor) > 0)
    original = original.startsWith('≈ ') ? original.replace('≈ ', '≈ +') : '+' + original
  return {
    primary: original || wallet,
    secondary: original ? wallet : '',
    explanation: !original ? 'Recorded wallet amount' : same || recordedMinor != null
      ? 'Original checkout currency' : 'Estimated in checkout currency using this transaction’s recorded conversion',
  }
}

export function walletAmountTone(minor, signed = false) {
  if (minor == null || minor === '' || !Number.isSafeInteger(Number(minor))) return 'neutral'
  return Number(minor) < 0 ? 'debit' : signed && Number(minor) > 0 ? 'credit' : 'neutral'
}

// Use the displayed financial state, which can differ from the source payment's
// status (a completed adjustment may still point to a pending payment).
export function walletStatusTone(state) {
  const value = String(state || '').toLowerCase().replaceAll('_', ' ')
  if (/failed|needs (review|attention)|bounced|disputed/.test(value)) return 'danger'
  if (/pending|processing|under process|awaiting|confirmation|held|on hold/.test(value)) return 'warning'
  if (/refund|reversed|adjusted|returned/.test(value)) return 'reversed'
  if (/completed|sent|paid|cleared|available|succeeded/.test(value)) return 'success'
  return 'neutral'
}
