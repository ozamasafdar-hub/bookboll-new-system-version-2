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
    const wallets = (data.wallets || []).filter(w => String(w.business_id) === String(business.id))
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
    if (!groups.has(key)) groups.set(key, { key, currency: wallet.currency, factor, monthEnd: 0, held: 0, inProgress: 0 })
    const group = groups.get(key), balance = wallet.balances || {}
    // Each wallet has already calculated its own eligibility; one business's debt
    // must never reduce another business's estimated payout.
    group.monthEnd += Math.max(0, Number(balance.month_end_minor || 0))
    group.held += Number(balance.on_hold_minor || 0)
    group.inProgress += Number(balance.awaiting_payout_minor || 0)
  }
  return [...groups.values()].sort((a, b) => a.currency.localeCompare(b.currency))
}
