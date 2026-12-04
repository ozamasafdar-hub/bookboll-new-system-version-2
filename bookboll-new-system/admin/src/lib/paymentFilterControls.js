import { allocationTypes, methodOptions, paymentSources, salesOrigins, statusOptions } from './paymentReport.js'

const options = pairs => pairs.map(([value, label]) => ({ value, label }))

export const collectionKinds = options([
  ['online_full', 'Full online payment'], ['online_deposit', 'Online deposit'],
  ['online_balance', 'Balance paid online'], ['arrival_balance', 'Balance on arrival'],
  ['direct', 'Direct payment'], ['wallet_adjustment', 'Wallet adjustment'], ['other', 'Other recorded type'],
])
const refundOrigins = options([['provider', 'Provider request'], ['bookboll', 'Bookboll decision'], ['unrecorded', 'Requester unrecorded']])
const scopeOptions = options([
  ['all', 'All recipients and records'], ['bookboll', 'Bookboll’s share'], ['provider', 'Provider’s share'],
  ['fee_split', 'Missing historical split'], ['review', 'Needs review'],
])
const mixedStatuses = options([['partially_paid', 'Partly collected'], ['partially_refunded', 'Partly refunded'], ['mixed', 'Mixed statuses']])

const matchesBusiness = (item, businessIds) => !businessIds.length || !Array.isArray(item.business_ids) ||
  (item.business_ids || []).some(id => businessIds.includes(String(id)))
const matchesVenue = (item, venueIds) => !venueIds.length || venueIds.includes(String(item.venue_id))
const includesPurpose = (filters, purpose) => !filters.source.length || filters.source.includes(purpose)

const bookbollTypes = new Set(['deposit_fee', 'online_booking_fee', 'provider_membership_fee', 'owned_platform_fee',
  'event_fee', 'offline_fee', 'offline_membership_fee', 'retained_refund_fee', 'owned_online', 'owned_onsite', 'owned_unallocated'])
const providerTypes = new Set(['booking_online_share', 'membership_online_share', 'offline_membership_collection', 'event_online_share', 'provider_arrival', 'provider_manual'])

export function filterChoices(filters, data, platform) {
  const businesses = platform ? filters.business_id : []
  const listed = items => items.filter(item => matchesBusiness(item, businesses) && matchesVenue(item, filters.location_id))
    .map(item => ({...item, value:String(item.value), label: [item.label, item.venue_name].filter(Boolean).join(' · ')}))
  const allocation = allocationTypes.filter(({value}) => {
    if (filters.scope === 'bookboll') return bookbollTypes.has(value)
    if (filters.scope === 'provider') return providerTypes.has(value)
    if (filters.scope === 'fee_split') return value === 'owned_unallocated'
    if (filters.scope === 'review') return value === 'unclassified'
    return true
  })
  const collection = collectionKinds.filter(({ value }) => {
    if (platform) return true
    if (Array.isArray(data.collection_kinds)) return data.collection_kinds.includes(value)
    return value !== 'online_deposit'
  })
  return {
    source: paymentSources, status: platform ? statusOptions : [...statusOptions, ...mixedStatuses],
    method: methodOptions, allocation_type: allocation, sales_origin: salesOrigins,
    scope: platform ? scopeOptions : scopeOptions.filter(s => ['all','review'].includes(s.value)),
    collection_kind: collection, refund_for: refundOrigins,
    business_id: data.businesses || [], location_id: (data.venues || []).filter(item => matchesBusiness(item, businesses)),
    listing_id: includesPurpose(filters, 'venue') || includesPurpose(filters, 'event') ? listed(data.listings || []) : [],
    program_id: includesPurpose(filters, 'subscription') ? listed(data.programs || []) : [],
    currency: (data.currencies || []).map(value => ({ value, label:value })),
  }
}

export function reconcileFilterChoices(filters, data, platform, changed) {
  const keep = (key, choices) => {
    const available = new Set(choices.map(o => String(o.value)))
    const valid = filters[key].filter(v => available.has(String(v)))
    if (valid.length !== filters[key].length) filters[key] = valid
  }
  if (changed === 'scope') keep('allocation_type', filterChoices(filters, data, platform).allocation_type)
  if (!['source','business_id','location_id'].includes(changed)) return
  if (changed === 'business_id') keep('location_id', filterChoices(filters, data, platform).location_id)
  const choices = filterChoices(filters, data, platform)
  keep('listing_id', choices.listing_id)
  keep('program_id', choices.program_id)
}

export const advancedFields = ['status','method','collection_kind','refund_for','sales_origin','scope','allocation_type',
  'business_id','location_id','listing_id','program_id','amount_min','amount_max']

export function appliedCriteria(filters, choices) {
  const labels = {search:'Search', source:'Purpose', status:'Status', method:'Method', collection_kind:'Collection',
    refund_for:'Refund origin', sales_origin:'Origin', scope:'Records', allocation_type:'Allocation', business_id:'Business',
    location_id:'Venue', listing_id:'Booking listing', program_id:'Membership', amount_min:'Minimum', amount_max:'Maximum',
    currency:'Currency'}
  return Object.entries(labels).flatMap(([key, title]) => {
    const raw = filters[key]
    if (raw === undefined || raw === null || raw === '' || (key === 'scope' && raw === 'all')) return []
    return (Array.isArray(raw) ? raw : [raw]).map(value => {
      const name = choices[key]?.find(o => String(o.value) === String(value))?.label || String(value)
      return {key, value, label:title+' · '+name}
    })
  })
}

export function quickView(filters) {
  if (filters.scope === 'review' && !filters.status.length) return 'review'
  if (filters.scope !== 'all') return ''
  if (!filters.status.length) return 'all'
  return filters.status.length === 1 ? filters.status[0] : ''
}

export function selectQuickView(filters, key) {
  filters.scope = key === 'review' ? 'review' : 'all'
  filters.status = ['pending', 'refunded'].includes(key) ? [key] : []
}
