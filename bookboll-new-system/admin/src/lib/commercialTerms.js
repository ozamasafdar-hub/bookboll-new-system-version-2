const storeChannels = [
  ['marketplace', 'Bookboll marketplace'],
  ['website', 'Your website'],
  ['collection', 'Online collection'],
  ['offline', 'Offline payment'],
]

export function percent(value) {
  return Number.isFinite(value) ? value.toLocaleString('en', { maximumFractionDigits: 2 }) + '%' : '—'
}

export function sourceName(source, venue, module) {
  switch (source) {
    case 'listing': return module === 'memberships' ? 'Membership exception' : 'Listing exception'
    case 'venue': return 'Venue exception'
    case 'business': return 'Business exception'
    case 'city': return venue.city ? 'City · ' + venue.city : 'City rate'
    case 'country': return venue.country ? 'Country · ' + venue.country : 'Country rate'
    case 'global': return 'Platform default'
    case 'no_fee': return 'No commission'
    default: return 'Source unavailable'
  }
}

export function catalogue(venue, module) {
  return venue[module === 'events' ? 'bookings' : module]
}

export function exceptions(venue, module) {
  return catalogue(venue, module).items.filter(item =>
    Object.entries(item.rates).some(([key, entry]) =>
      (module !== 'events' || key === 'marketplace') && entry.source === 'listing'))
}

// Read the channel's quote from checkout. A zero is a valid exception, even if
// it matches the inherited rate. Never infer a rate from the customer deposit.
export function rateRows(venue, module, item) {
  const defaults = catalogue(venue, module).rates
  const current = item ? item.rates : defaults
  const channels = module === 'events'
    ? [['marketplace', 'Venue booking'], ['event', 'Paid player spot']]
    : storeChannels
  return channels.map(([key, label]) => {
    const quote = key === 'event' ? venue.event : current[key]
    const parent = quote.source === 'listing' ? defaults[key] : null
    return {
      key, label, source: sourceName(quote.source, venue, module), rate: percent(quote.rate),
      exception: ['listing','venue','business'].includes(quote.source),
      inherited: parent && sourceName(parent.source, venue, module) + ' · ' + percent(parent.rate),
    }
  })
}
