function enabled(value) {
  return value === true || value === 1 || value === '1' || value === 'true'
}

export function listingPaymentSettings(saved = {}) {
  const deposit = enabled(saved.deposit_enabled ?? saved.deposit?.enabled ?? saved.site_deposit_enabled ?? true)
  const pct = Object.hasOwn(saved,'online_deposit_pct') ? saved.online_deposit_pct : saved.site_online_deposit_pct ?? null
  const fixed = saved.deposit?.amount ?? saved.deposit_amount ?? saved.site_deposit_amount ?? 0
  const mode = saved.deposit_mode ?? (pct == null && Number(fixed) > 0 ? 'fixed' : 'percentage')
  return {
    shared_deposit: true,
    ...(enabled(saved.full_online_disabled) ? { full_online_disabled: true } : {}),
    deposit_enabled: deposit,
    site_deposit_enabled: deposit,
    online_payment_enabled: true,
    site_online_enabled: true,
    cash_on_arrival: enabled(saved.cash_on_arrival),
    site_cash_enabled: enabled(saved.site_cash_enabled),
    online_deposit_pct: pct,
    site_online_deposit_pct: pct,
    deposit_mode: mode,
    site_deposit_mode: mode,
    deposit_amount: fixed,
    site_deposit_amount: fixed,
  }
}

export function listingPaymentPayload(settings, canManageFees) {
  const payment = listingPaymentSettings(settings)
  const shared = {
    shared_deposit: true,
    deposit_enabled: payment.deposit_enabled,
    site_deposit_enabled: payment.site_deposit_enabled,
    online_payment_enabled: true,
    site_online_enabled: true,
  }
  for (const prefix of ['', 'site_']) {
    const mode = payment[prefix + 'deposit_mode']
    shared[prefix + 'deposit_mode'] = mode
    const percentage = payment[prefix + 'online_deposit_pct']
    shared[prefix + 'online_deposit_pct'] = mode === 'percentage' && percentage !== '' ? percentage : null
    shared[prefix + 'deposit_amount'] = mode === 'fixed' ? payment[prefix + 'deposit_amount'] : 0
  }
  if (!canManageFees) return shared
  return {
    ...shared,
    cash_on_arrival: payment.cash_on_arrival,
    site_cash_enabled: payment.site_cash_enabled,
  }
}

// Display/validation helpers only. Laravel must resolve and charge this policy.
export function websiteCommissionRate(commission, websiteFees = {}) {
  const configured = websiteFees.site
  return configured != null ? Number(configured) : 10
}
// The same minor units used by checkout's Money::split, including KWD and JPY.
function currencyFactor(currency) {
  if (['BHD','IQD','JOD','KWD','LYD','OMR','TND'].includes(currency)) return 1000
  if (['BIF','CLP','DJF','GNF','JPY','KMF','KRW','MGA','PYG','RWF','UGX','VND','VUV','XAF','XOF','XPF'].includes(currency)) return 1
  return 100
}

export function fixedDepositBounds(price, rate, currency) {
  const factor = currencyFactor(currency)
  const base = Math.max(0, Math.round(Number(price || 0) * factor))
  return {
    min: Math.max(1, Math.ceil(base * Math.round(rate * 100) / 10000)) / factor,
    max: Math.floor(base * 70 / 100) / factor,
    step: 1 / factor,
  }
}

export function depositError(payment, prefix, price, rate, currency) {
  const label = payment.shared_deposit ? 'Customer' : prefix ? 'Website' : 'Marketplace'
  if (payment[prefix + 'deposit_mode'] === 'fixed') {
    if (!(price > 0)) return 'Set a listing base price to use a fixed deposit.'
    const { min, max, step } = fixedDepositBounds(price, rate, currency)
    const value = Number(payment[prefix + 'deposit_amount'])
    if (min > max) return label + ' deposits are unavailable at this price and platform fee. Choose percentage and leave it blank.'
    if (!(value >= min && value <= max) || Math.round(value * currencyFactor(currency)) / currencyFactor(currency) !== value)
      return label + ' deposit must be between ' + currency + ' ' + min + ' and ' + currency + ' ' + max + ', in increments of ' + step + '.'
  } else {
    const value = payment[prefix + 'online_deposit_pct']
    if (value != null && value !== '' && (!(Number(value) >= rate && Number(value) <= 70) || Math.round(Number(value) * 100) / 100 !== Number(value)))
      return label + ' deposit must be between ' + rate + '% and 70%, with up to two decimal places.'
  }
  return ''
}

export function paymentExample(price, commission, websiteFees = {}, fixedDeposit = 0, siteFixedDeposit = 0, currency = '', depositPct = null, siteDepositPct = null, shared = false) {
  const isReal = Number.isFinite(Number(price)) && Number(price) > 0
  const factor = currencyFactor(currency)
  const totalMinor = Math.round((isReal ? Number(price) : 100) * factor)
  const total = totalMinor / factor
  const feePct = Math.max(0, Math.min(100, Number(commission) || 0))
  const sitePct = Math.max(0, Math.min(100, websiteCommissionRate(feePct, websiteFees)))
  const feeMinor = Math.round(totalMinor * feePct / 100)
  const siteFeeMinor = Math.round(totalMinor * sitePct / 100)
  const siteFixed = siteDepositPct != null && siteDepositPct !== '' ? 0 : Math.max(0, Number(siteFixedDeposit) || 0)
  const fixed = depositPct != null && depositPct !== '' ? 0 : Math.max(0, Number(fixedDeposit) || 0)
  const floorRate = shared ? Math.max(feePct, sitePct) : feePct
  const marketDepositRate = Math.min(70, Math.max(floorRate, Number(depositPct) || 0))
  const siteDepositRate = shared ? marketDepositRate : Math.min(70, Math.max(sitePct, Number(siteDepositPct) || 0))
  const cap = Math.floor(totalMinor * 70 / 100)
  const deposit = Math.min(cap, Math.max(Math.round(totalMinor * floorRate / 100), fixed > 0 ? Math.round(fixed * factor) : Math.round(totalMinor * marketDepositRate / 100)))
  const siteDeposit = shared ? deposit : Math.min(cap, Math.max(siteFeeMinor, siteFixed > 0 ? Math.round(siteFixed * factor) : Math.round(totalMinor * siteDepositRate / 100)))
  return {
    total, isReal, feePct, sitePct, fixedDeposit: fixed, siteFixedDeposit: siteFixed,
    fee: feeMinor / factor, share: (totalMinor - feeMinor) / factor,
    siteFee: siteFeeMinor / factor, siteShare: (totalMinor - siteFeeMinor) / factor,
    marketplaceDeposit: deposit / factor, marketplaceArrival: (totalMinor - deposit) / factor,
    siteDep: siteDeposit / factor, siteRest: (totalMinor - siteDeposit) / factor,
  }
}
