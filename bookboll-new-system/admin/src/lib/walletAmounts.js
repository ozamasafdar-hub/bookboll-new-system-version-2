import { equivalentLabel, entryQuote, earningsQuote } from './settlementEstimates.js'
import { walletMoney } from './walletDirectory.js'

const sameCurrencyQuote = (original, wallet, factor) => original === wallet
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
  if (meta.conversion?.amount_minor > 0 && meta.original_amount_minor > 0)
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
