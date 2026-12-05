const DAY_INDEX = {
  sun: 0, sunday: 0, mon: 1, monday: 1, tue: 2, tues: 2, tuesday: 2,
  wed: 3, weds: 3, wednesday: 3, thu: 4, thur: 4, thurs: 4, thursday: 4,
  fri: 5, friday: 5, sat: 6, saturday: 6,
}

// Older listings store comma-separated day indices. API-created groups can use weekday names.
export function groupDays(group) {
  const values = Array.isArray(group?.days) ? group.days : String(group?.days ?? '').split(',')
  const days = values.map(value => String(value).trim().toLowerCase())
    .map(day => /^[0-6]$/.test(day) ? Number(day) : DAY_INDEX[day])
    .filter(Number.isInteger)
  return [...new Set(days)].sort((a, b) => a - b)
}

export function missingPricingSetup({ enabled, groups = [], form }) {
  const base = Number(form.base_price)
  const hasCustomPrice = enabled && groups.some(group => {
    const price = Number(group?.price)
    return Number.isFinite(price) && price > 0 && price !== base && groupDays(group).length > 0
  })
  const discount = Number(form.extension_value)
  const hasExtension = discount > 0 && (
    (form.extension_pricing === 'percent' && discount < 100) ||
    (form.extension_pricing === 'flat' && discount < base)
  )
  return [...(!hasCustomPrice ? ['dynamic'] : []), ...(!hasExtension ? ['extension'] : [])]
}

// A skip applies only to the current editor session. Opening another listing resets it.
export function pricingSetupGate() {
  const dismissed = new Set()
  return {
    missing: features => features.filter(feature => !dismissed.has(feature)),
    skip: features => features.forEach(feature => dismissed.add(feature)),
    reset: () => dismissed.clear(),
  }
}

export const pricingRecommendations = {
  dynamic: { title: 'Dynamic pricing', description: 'Set a different price for peak hours or quieter days.' },
  extension: { title: 'Session extension discount', description: 'Offer a discount when customers book the next available slot.' },
}
