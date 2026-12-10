import { bookbollFeeTypes } from './bookbollFeeTypes.js'
import { methodOptions, paymentSources, salesOrigins, statusOptions } from './paymentReport.js'

export const paymentFilterDefaults = () => ({ search:'', booking_id:'', currency:[], status:[], method:[], collection_kind:[], refund_for:[], fee_rate:[], allocation_type:[], fee_kind:[], sales_origin:[], source:[], location_id:[], listing_id:[], program_id:[], business_id:[], from_date:'', to_date:'', amount_min:'', amount_max:'', scope:'all' })

const options = pairs => pairs.map(([value, label]) => ({ value, label }))

export const collectionKinds = options([
  ['online_full', 'Full online payment'], ['online_deposit', 'Online deposit'],
  ['online_balance', 'Balance paid online'], ['arrival_balance', 'Balance on arrival'],
  ['direct', 'Paid directly to provider'], ['wallet_adjustment', 'Wallet adjustment'], ['other', 'Other recorded type'],
])
export const refundOrigins = options([['customer', 'Customer request'], ['provider', 'Provider request'], ['bookboll', 'Bookboll decision'], ['unrecorded', 'Requester unrecorded']])
const scopeOptions = options([
  ['all', 'All records'],
  ['fee_split', 'Missing historical split'], ['review', 'Needs review'],
])
const mixedStatuses = options([['partially_paid', 'Partly collected'], ['partially_refunded', 'Partly refunded'], ['mixed', 'Mixed statuses']])

const matchesBusiness = (item, businessIds) => !businessIds.length || !Array.isArray(item.business_ids) ||
  (item.business_ids || []).some(id => businessIds.includes(String(id)))
const matchesVenue = (item, venueIds) => !venueIds.length || venueIds.includes(String(item.venue_id))
const includesPurpose = (filters, purpose) => !filters.source.length || filters.source.includes(purpose)

export const feeStatuses = options([
  ['posted', 'Posted to wallet'], ['assessed', 'Assessed'], ['awaiting_conversion', 'Awaiting wallet conversion'],
])
export const feeMethod = {value:'wallet_system_fee',label:'Wallet system fee'}
const feeTypes = options([
  ['retained_refund_fee','Retained refund fee'],
  ['deposit_fee','Online booking deposit'], ['online_booking_fee','Booking commission'],
  ['provider_membership_fee','Membership commission'], ['owned_platform_fee','Own venue platform fee'],
  ['event_fee','Event fee'], ['offline_fee','Offline booking system fee'],
  ['offline_membership_fee','Offline membership system fee'],
])
const offered = (options, recorded) => Array.isArray(recorded)
  ? recorded.map(String).map(value => options.find(option => option.value === value) || {value,label:value})
      .sort((a,b) => a.label.localeCompare(b.label))
  : options

export function filterChoices(filters, data, platform, feeRegister = false) {
  const businesses = platform ? filters.business_id : []
  const listed = items => items.filter(item => matchesBusiness(item, businesses) && matchesVenue(item, filters.location_id))
    .map(item => ({...item, value:String(item.value), label: [item.label, item.venue_name].filter(Boolean).join(' · ')}))
  const status = feeRegister ? [...statusOptions, ...feeStatuses] : [...statusOptions, ...mixedStatuses]
  const method = feeRegister ? [...methodOptions, feeMethod] : [...methodOptions, {value:'mixed',label:'Multiple methods'}]
  const rates = [...(data.fee_rates || [])].sort((a,b) => a === 'unrecorded' ? 1 : b === 'unrecorded' ? -1 : Number(a)-Number(b))
  return {
    source: offered(platform && !feeRegister ? [...paymentSources, {value:'mixed',label:'Multiple purposes'}] : paymentSources,data.sources), status: offered(status, data.statuses), method: offered(method, data.methods),
    allocation_type: feeRegister ? offered(feeTypes, data.fee_types) : [],
    fee_kind: bookbollFeeTypes,
    fee_rate: rates.map(value => ({value:String(value), label:value === 'unrecorded' ? 'Rate unrecorded' : value+'%'})),
    sales_origin: offered([...salesOrigins,{value:'mixed',label:'Multiple origins'}],data.sales_origins), scope: platform ? scopeOptions : scopeOptions.filter(s => ['all','review'].includes(s.value)),
    collection_kind: offered(collectionKinds.filter(o => platform || Array.isArray(data.collection_kinds) || o.value !== 'online_deposit'), data.collection_kinds),
    refund_for: refundOrigins,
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
  if (!['source','business_id','location_id'].includes(changed)) return
  if (changed === 'business_id') keep('location_id', filterChoices(filters, data, platform).location_id)
  const choices = filterChoices(filters, data, platform)
  keep('listing_id', choices.listing_id)
  keep('program_id', choices.program_id)
}

// Older browser history can contain controls from the allocation-based register.
export function restoreRegisterFilters(filters, feeRegister) {
  if (feeRegister) {
    filters.scope = 'all'
    filters.collection_kind = []
    filters.refund_for = []
    filters.allocation_type = filters.allocation_type.filter(value => feeTypes.some(option => option.value === value))
  } else {
    filters.allocation_type = []
    filters.fee_rate = []
    if (!scopeOptions.some(option => option.value === filters.scope)) filters.scope = 'all'
  }
}

export const advancedFields = ['status','method','collection_kind','refund_for','sales_origin','scope','allocation_type','fee_kind','fee_rate',
  'business_id','location_id','listing_id','program_id','amount_min','amount_max']

export function appliedCriteria(filters, choices) {
  const labels = {search:'Search', source:'Purpose', status:'Status', method:'Method', collection_kind:'Collection',
    refund_for:'Refund origin', sales_origin:'Origin', scope:'Records', allocation_type:'Recorded allocation', fee_kind:'Fee type', fee_rate:'Fee rate', business_id:'Business',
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
  if (filters.status.length === 2 && filters.status.includes('refunded') && filters.status.includes('partially_refunded')) return 'refunded'
  return filters.status.length === 1 ? filters.status[0] : ''
}

export function selectQuickView(filters, key, feeRegister = false) {
  filters.scope = key === 'review' ? 'review' : 'all'
  filters.status = ['paid', 'pending', 'refunded'].includes(key) ? [key] : []
  if (key === 'refunded' && !feeRegister) filters.status.push('partially_refunded')
}
