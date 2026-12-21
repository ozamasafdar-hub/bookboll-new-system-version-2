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

export function revenueFigures(row, platform) {
  const amount = key => row ? row[key] ?? null : 0
  return {
    sales: amount('collected_sales'),
    refunds: amount('customer_refunded'),
    fees: amount('commission_fees'),
    bank: amount(platform ? 'bank_charges' : 'provider_bank_charges'),
    host: amount('event_host_credits'),
    net: amount(platform ? 'current_sales_net' : 'current_provider_sales_net'),
    provisional: !!(row?.[platform ? 'bank_charges_incomplete' : 'provider_bank_charges_incomplete'] || row?.owned_unallocated > 0),
  }
}

export const currentFeeOptions = options => options.filter(({value}) =>
  !['retained_refund_fee', 'offline_system_fee', 'offline_fee', 'offline_membership_fee', 'wallet_system_fee'].includes(value)
)
