// The same service names, order and colours identify people and payments.
export const services = [
  { key:'venue', label:'Venue bookings', customers:'venue_bookers', people:'Venue bookers', color:'#3878e9' },
  { key:'subscription', label:'Memberships', customers:'membership_customers', people:'Membership customers', color:'#8b65d8' },
  { key:'event', label:'Events', customers:'event_joiners', people:'Event joiners', color:'#109889' },
]

export function share(value, total) {
  if (!Number.isFinite(value) || !(total > 0)) return '—'
  const pct = value / total * 100
  if (pct > 0 && pct < 0.1) return '<0.1%'
  return pct.toLocaleString('en', { maximumFractionDigits:1 }) + '%'
}

// Use the API’s scoped figures including its rounding, refund and fee rules.
// Preserve null for unknown charges. Only missing service groups have zero sales.
export function serviceRevenue(groups, currency, platform) {
  const rows = new Map(groups.map(g => [g.key, g.summary.find(s => s.currency === currency)]))
  const keys = [...services]
  for (const [key, row] of rows) {
    if (row && !keys.some(service => service.key === key)) {
      keys.push({ key, label:'Other sales', color:'#8092ac' })
    }
  }
  return keys.map(service => ({ ...service, ...revenueFigures(rows.get(service.key),platform) }))
}

// The report already apportions each payment to venues. Match the selected
// currency and perspective in Payment summary, without counting pending sales.
export function venuePerformance(groups, currency, platform) {
  const venues = []
  const names = new Set()
  const duplicates = new Set()
  for (const group of groups) {
    const summary = group.summary.find(row => row.currency === currency)
    if (!summary) continue
    const key = String(group.key ?? '')
    const assigned = !!key && key !== 'unassigned' && key !== '0'
    const name = group.label?.trim()
    const label = !assigned ? 'No venue' : !name || name === '—' ? 'Venue #' + key : name
    if (names.has(label)) duplicates.add(label)
    names.add(label)
    venues.push({ key, assigned, label, figures:revenueFigures(summary, platform) })
  }

  function rank(metric) {
    // Keep losses and unattributed amounts for reconciliation, never as pie
    // slices or candidates for the highest-earning venue.
    const rows = venues.map(({ key, assigned, label, figures }) => ({
      key, assigned, value:figures[metric],
      label:assigned && duplicates.has(label) ? label + ' (#' + key + ')' : label,
    })).sort((a,b) => (b.value ?? -Infinity) - (a.value ?? -Infinity) || a.label.localeCompare(b.label))
    return {
      rows,
      leader: rows.find(row => row.assigned && row.value > 0) ?? null,
      provisional: metric === 'net' && venues.some(row => row.figures.provisional),
    }
  }
  return { sales:rank('sales'), revenue:rank('net') }
}

// Keep the existing QAR default. Amounts in different currencies have no common scale.
export function orderedCurrencies(summary) {
  return [...summary].sort((a,b) => Number(b.currency === 'QAR') - Number(a.currency === 'QAR')
    || a.currency.localeCompare(b.currency))
}

export function reportCurrency(summary, previous, included = []) {
  const available = new Set(summary.map(row => row.currency))
  if (available.has(previous)) return previous
  return included.find(code => available.has(code)) || orderedCurrencies(summary)[0]?.currency || ''
}

export function revenueFigures(row, platform) {
  const amount = key => row ? row[key] ?? null : 0
  const historical = Number(row?.system_fees || 0)
  const recordedNet = amount(platform ? 'sales_net_revenue' : 'provider_sales_net_revenue')
  const bank = amount(platform ? 'bank_charges' : 'provider_bank_charges')
  const fees = amount('commission_fees') ?? (row.platform_fees == null ? null : row.platform_fees - historical)
  return {
    sales: amount('collected_sales'),
    refunds: amount('customer_refunded'),
    fees,
    bank,
    host: amount('event_host_credits'),
    net: amount(platform ? 'current_sales_net' : 'current_provider_sales_net')
      ?? (recordedNet == null ? null : Number(recordedNet) + historical),
    provisional: bank == null || fees == null || !!(row?.[platform ? 'bank_charges_incomplete' : 'provider_bank_charges_incomplete'] || row?.owned_unallocated > 0),
  }
}

export const currentFeeOptions = options => options.filter(({value}) =>
  !['retained_refund_fee', 'offline_system_fee', 'offline_fee', 'offline_membership_fee', 'wallet_system_fee'].includes(value)
)
