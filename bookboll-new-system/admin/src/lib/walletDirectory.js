export const walletCurrency = 'AUD'

export function walletMoney(minor, currency = walletCurrency, factor = 100) {
  return new Intl.NumberFormat(undefined, { style: 'currency', currency, currencyDisplay: 'code' })
    .format(Number(minor || 0) / factor)
}

export function businessAudWallets(data, businessId) {
  return (data?.wallets || []).filter(wallet =>
    wallet.currency === walletCurrency && String(wallet.business_id) === String(businessId))
}

export const payoutHelp = {
  current: 'Your cleared share after Bookboll fees, processing costs and refunds. Only payments matched to a successful automatic Stripe bank payout are included. Provider payout requests are created after each payout period closes.',
  next: 'Your share is still clearing or awaiting the automatic Stripe transfer. Wednesday amounts are expected from Stripe’s availability dates; only a confirmed successful transfer adds them to the available balance.',
  pending: 'Money already set aside for a payout. The request is waiting for approval or the bank transfer is underway.',
  sent: 'Money sent to your bank, after any returned transfers. Your bank determines when it reaches your account.',
  bank: 'Awaiting approval and processing are current payout requests. Sent to bank covers all payout periods, after returned transfers. Your bank determines when sent funds reach your account.',
}

// An empty business selection means all businesses for payout administrators only.
export function walletBusinessSelection(data, query = {}) {
  const businesses = data?.businesses || []
  if (!data?.can_manage_payouts) return String(businesses[0]?.id || '')
  const requested = businesses.find(b => String(b.id) === String(query.business || ''))
  if (requested) return String(requested.id)
  if (!query.business && query.wallet) {
    const wallet = data.wallets?.find(w => String(w.id) === String(query.wallet))
    if (wallet && businesses.some(b => String(b.id) === String(wallet.business_id))) return String(wallet.business_id)
  }
  return ''
}

export function walletDirectoryRows(data) {
  return (data?.businesses || []).flatMap(business => {
    const wallets = businessAudWallets(data, business.id)
    const pendingFees = (data.pending_debts || []).filter(d => String(d.business_id) === String(business.id)).length
    const pendingSettlements = (data.pending_settlements || []).filter(p => String(p.business_id) === String(business.id)).length
    return (wallets.length ? wallets : [null]).map(wallet => ({ business, wallet, pendingFees, pendingSettlements }))
  })
}

export function walletCurrencyTotals(rows) {
  const groups = new Map()
  for (const { wallet } of rows) {
    if (!wallet) continue
    const factor = Number(wallet.minor_factor || 100)
    const key = `${wallet.currency}:${factor}`
    if (!groups.has(key)) groups.set(key, { key, currency: wallet.currency, factor, monthEnd: 0, nextMonth: 0, inProgress: 0 })
    const group = groups.get(key), balance = wallet.balances || {}
    // Each wallet has already calculated its own eligibility; one business's debt
    // must never reduce another business's payout.
    group.monthEnd += Math.max(0, Number(balance.month_end_minor || 0))
    group.nextMonth += Number(balance.under_process_minor || 0)
    group.inProgress += Number(balance.awaiting_payout_minor || 0)
  }
  return [...groups.values()].sort((a, b) => a.currency.localeCompare(b.currency))
}

export function sortWalletDirectory(rows, key = 'business', direction = 'asc') {
  const sign = direction === 'desc' ? -1 : 1
  const fields = ['month_end_minor', 'under_process_minor', 'awaiting_payout_minor']
  return [...rows].sort((a, b) => {
    let order = 0
    if (fields.includes(key)) {
      // Unsettled businesses have no balance; do not present them as zero.
      if (!a.wallet !== !b.wallet) return a.wallet ? -1 : 1
      order = (Number(a.wallet?.balances?.[key] || 0) / Number(a.wallet?.minor_factor || 100)
        - Number(b.wallet?.balances?.[key] || 0) / Number(b.wallet?.minor_factor || 100)) * sign
    } else order = a.business.name.localeCompare(b.business.name, undefined, { sensitivity: 'base', numeric: true }) * sign
    return order || a.business.name.localeCompare(b.business.name) || Number(a.business.id) - Number(b.business.id) || Number(a.wallet?.id || 0) - Number(b.wallet?.id || 0)
  })
}
