function enabled(value) {
  return value === true || value === 1 || value === '1' || value === 'true'
}

export function listingPaymentSettings(saved = {}) {
  const deposit = enabled(saved.deposit_enabled ?? saved.deposit?.enabled ?? saved.site_deposit_enabled ?? true)
  return {
    ...(enabled(saved.full_online_disabled) ? { full_online_disabled: true } : {}),
    deposit_enabled: deposit,
    site_deposit_enabled: deposit,
    online_payment_enabled: true,
    site_online_enabled: true,
    cash_on_arrival: enabled(saved.cash_on_arrival),
    site_cash_enabled: enabled(saved.site_cash_enabled),
    deposit_amount: saved.deposit?.amount ?? saved.deposit_amount ?? 0,
    site_deposit_amount: saved.site_deposit_amount ?? 0,
  }
}

export function listingPaymentPayload(settings, canManageFees) {
  const payment = listingPaymentSettings(settings)
  const shared = {
    deposit_enabled: payment.deposit_enabled,
    site_deposit_enabled: payment.site_deposit_enabled,
    online_payment_enabled: true,
    site_online_enabled: true,
  }
  if (!canManageFees) return shared
  return {
    ...shared,
    cash_on_arrival: payment.cash_on_arrival,
    site_cash_enabled: payment.site_cash_enabled,
    deposit_amount: Number(payment.deposit_amount) || 0,
    site_deposit_amount: Number(payment.site_deposit_amount) || 0,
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

export function paymentExample(price, commission, websiteFees = {}, fixedDeposit = 0, siteFixedDeposit = 0, currency = '') {
  const isReal = Number.isFinite(Number(price)) && Number(price) > 0
  const factor = currencyFactor(currency)
  const totalMinor = Math.round((isReal ? Number(price) : 100) * factor)
  const total = totalMinor / factor
  const feePct = Math.max(0, Math.min(100, Number(commission) || 0))
  const sitePct = Math.max(0, Math.min(100, websiteCommissionRate(feePct, websiteFees)))
  const feeMinor = Math.round(totalMinor * feePct / 100)
  const siteFeeMinor = Math.round(totalMinor * sitePct / 100)
  const siteFixed = Math.max(0, Number(siteFixedDeposit) || 0)
  const fixed = Math.max(0, Number(fixedDeposit) || 0)
  const deposit = fixed > 0 ? Math.min(totalMinor, Math.round(fixed * factor)) : feeMinor
  const siteDeposit = siteFixed > 0 ? Math.min(totalMinor, Math.round(siteFixed * factor)) : siteFeeMinor
  return {
    total, isReal, feePct, sitePct, fixedDeposit: fixed, siteFixedDeposit: siteFixed,
    fee: feeMinor / factor, share: (totalMinor - feeMinor) / factor,
    siteFee: siteFeeMinor / factor, siteShare: (totalMinor - siteFeeMinor) / factor,
    marketplaceDeposit: deposit / factor, marketplaceArrival: (totalMinor - deposit) / factor,
    siteDep: siteDeposit / factor, siteRest: (totalMinor - siteDeposit) / factor,
  }
}
