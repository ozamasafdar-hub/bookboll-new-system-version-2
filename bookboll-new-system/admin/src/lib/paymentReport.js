export const paymentCategories = [
  ['provider_booking_fee', 'Booking commission platform fee'], ['owned_platform_fee', 'Booking commission platform fee'], ['provider_membership_fee', 'Membership commission platform fee'], ['event_fee', 'Events fee'], ['event_host_credit', 'Host booking credit'],
  ['owned_online', 'Own venue share · online'], ['owned_onsite', 'Own venue share · on site'], ['owned_unallocated', 'Bookboll receipt · fee split missing'], ['provider_online', 'Provider share of online payments'],
  ['provider_arrival', 'Provider · arrival payment'], ['provider_manual', 'Provider · manual booking'], ['cancelled_uncollected', 'Cancelled · no money received'], ['unclassified', 'Needs review'],
].map(([value, label]) => ({ value, label }))
export const channelOptions = [['marketplace', 'Bookboll marketplace'], ['site', 'Business website'], ['admin', 'Staff-entered booking'], ['dashboard', 'Dashboard payment link or QR'], ['unknown', 'Not recorded']].map(([value, label]) => ({ value, label }))
export const salesOrigins = [
 ['marketplace','Bookboll marketplace'], ['site','Provider website'], ['platform_dashboard','Platform staff dashboard'],
 ['provider_dashboard','Provider dashboard'], ['dashboard_unspecified','Dashboard · staff role unrecorded'], ['auto','System generated'], ['unknown','Origin unrecorded'],
].map(([value,label])=>({value,label}))
export const allocationTypes = [
 ['deposit_fee','Booking commission platform fee'], ['online_booking_fee','Booking commission platform fee'], ['provider_membership_fee','Membership commission platform fee'],
 ['owned_platform_fee','Booking commission platform fee'], ['event_fee','Events fee'], ['offline_fee','Offline booking system fee'], ['offline_membership_fee','Offline membership system fee'], ['offline_membership_collection','Offline membership collection'],
 ['retained_refund_fee','Retained refund fee'], ['booking_online_share','Provider · online venue booking'], ['membership_online_share','Provider · online membership'],
 ['event_online_share','Provider · online event'], ['event_host_credit','Host · non-withdrawable booking credit'], ...paymentCategories.filter(p=>['owned_online','owned_onsite','owned_unallocated','provider_arrival','provider_manual','unclassified','cancelled_uncollected'].includes(p.value)).map(p=>[p.value,p.label]),
].map(([value,label])=>({value,label}))
export function shortPaymentRef(row) {
  if (row.member_receipt_id) return "MR-"+String(row.member_receipt_id).padStart(6,"0")
  if (/^PAY-\d+$/.test(row.display_reference || '')) return row.display_reference
  const id=row.anchor?.source_payment_id ?? row.anchor?.id ?? row.source_payment_id ?? row.sort_id ?? row.id
  return /^\d+$/.test(String(id)) ? 'PAY-'+String(id).padStart(6,'0') : 'Reference unavailable'
}
export const methodOptions = [['online', 'Online payment'], ['account_credit', 'Booking credit'], ['cash', 'Cash'], ['card', 'Card at venue'], ['cheque', 'Cheque'], ['wire_transfer', 'Bank transfer'], ['wallet', 'Online wallet'], ['other','Other offline method']].map(([value, label]) => ({ value, label }))
// Wallet clearing/payout states are separate from the payment ledger.
export const statusOptions = [['paid', 'Paid'], ['pending', 'Pending'], ['refunded', 'Refunded'], ['disputed', 'Disputed / refund pending'], ['cancelled', 'Cancelled'], ['voided','Voided']].map(([value, label]) => ({ value, label }))
export const paymentSources = [
  { value: 'venue', label: 'Venue bookings', singular: 'Venue booking' },
  { value: 'subscription', label: 'Memberships', singular: 'Membership' },
  { value: 'event', label: 'Events', singular: 'Event' },
  { value: 'unknown', label: 'Unspecified', singular: 'Unspecified' },
]
export function paymentPurpose(row) {
  if (row.source === 'mixed') return 'Multiple purposes'
  return paymentSources.find(option => option.value === row.source)?.singular || 'Unspecified'
}
export function paymentTitle(row) {
  const purpose = paymentPurpose(row)
  if (row.allocation_type==='offline_fee' || row.allocation_type==='offline_membership_fee') return purpose + ' · System fee'
  if (row.member_receipt_id) return row.method === 'account_credit' ? 'Membership · Bookboll credit' : 'Membership · Offline payment'
  if (row.provider_payment) return purpose + ' · ' + row.title
  if (['online_group', 'remaining_group', 'receipt_group'].includes(row.row_kind)) {
    const children = row.bookings?.flatMap(booking => booking.allocations) || []
    if (row.partial && children.length && children.every(child => child.category === children[0].category)) return paymentTitle(children[0])
    return purpose + ' · ' + row.title
  }
  const allocation = {
    provider_online: 'Provider share', provider_membership_fee: 'Bookboll fee',
    provider_booking_fee: 'Bookboll fee', owned_platform_fee: 'Bookboll fee',
  }[row.category] || labelFor(paymentCategories, row.category)
  return purpose + ' · ' + allocation
}
export function memberLocation(row) {
  if (row.source !== 'subscription' || !row.member_id) return null
  return { path: '/subscriptions', query: { member: String(row.member_id), ...(row.program_id ? { program: String(row.program_id) } : {}) } }
}
export function listingsForVenues(listings, venueIds = []) {
  const selected = new Set(venueIds.map(String))
  return listings.filter(listing => !selected.size || selected.has(String(listing.venue_id)))
}
export function keepAvailableListings(selectedIds, listings) {
  const available = new Set(listings.map(listing => String(listing.value)))
  return selectedIds.filter(id => available.has(String(id)))
}
export function labelFor(options, value) {
  const aliases = { credit_card:'card', paid_card:'card', paid_credit_card:'card', wire:'wire_transfer', paid_wire:'wire_transfer', paid_wire_transfer:'wire_transfer', paid_cash:'cash', paid_cheque:'cheque' }
  const key = options === methodOptions ? aliases[value] || value : value
  return options.find(option => option.value === key)?.label || value || 'Not recorded'
}
export const money = (amount, currency) => {
  if (amount === null || amount === undefined || !Number.isFinite(Number(amount))) return '—'
  try { return new Intl.NumberFormat('en', { style: 'currency', currency, currencyDisplay: 'code', maximumFractionDigits: 3 }).format(Number(amount)) }
  catch { return `${currency || 'Currency missing'} ${Number(amount).toLocaleString('en', { minimumFractionDigits: 2, maximumFractionDigits: 3 })}` }
}
const localDate = d => `${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,'0')}-${String(d.getDate()).padStart(2,'0')}`
export function periodDates(period, now = new Date()) {
  if (period === 'all') return ['', '']
  if (period === 'last_year') return [localDate(new Date(now.getFullYear()-1, 0, 1)), localDate(new Date(now.getFullYear()-1, 11, 31))]
  if (period === 'last_month') return [localDate(new Date(now.getFullYear(), now.getMonth()-1, 1)), localDate(new Date(now.getFullYear(), now.getMonth(), 0))]
  const from = new Date(now.getFullYear(), now.getMonth(), now.getDate())
  if (period === 'year') from.setMonth(0, 1)
  if (period === 'month') from.setDate(1)
  if (period === '7') from.setDate(from.getDate()-6)
  if (period === '30') from.setDate(from.getDate()-29)
  return [localDate(from), localDate(now)]
}
export function filterError(f) {
  if (f.from_date && f.to_date && f.from_date > f.to_date) return 'End date must be on or after the start date.'
  if (f.amount_min !== '' && Number(f.amount_min) < 0) return 'Minimum amount cannot be negative.'
  if (f.amount_max !== '' && Number(f.amount_max) < 0) return 'Maximum amount cannot be negative.'
  if (f.amount_min !== '' && f.amount_max !== '' && Number(f.amount_min) > Number(f.amount_max)) return 'Maximum amount must be at least the minimum.'
  return ''
}
export function queryFilters(filters) {
  return Object.fromEntries(Object.entries(filters).map(([k,v]) => [k, Array.isArray(v) ? v.join(',') : v]).filter(([,v]) => v !== '' && v !== null && v !== undefined))
}
/** Legacy records remain inspectable but are never presented as verified earnings. */
export function legacyPaymentRows(data) {
  const find = (list,id) => (list || []).find(x => String(x.id) === String(id))
  const rows = data.payments?.data || (Array.isArray(data.payments) ? data.payments : [])
  return rows.map(p => {
    const b = find(data.bookings,p.booking_id)
    return { ...p, category:'unclassified', recipient_kind:'unknown', recipient_label:p.recipient || 'Not recorded',
      customer_name:find(data.customers,b?.customer_id)?.full_name || '—', venue_name:find(data.locations,b?.location_id)?.name || '—',
      listing_name:find(data.listings,b?.listing_id)?.name || '', booking_ref:b?.booking_id || (p.booking_id ? `#${p.booking_id}` : ''),
      channel:'unknown', row_kind:'allocation', can_collect:false, payment_date:(p.paid_at || p.created_at || '').slice(0,10),
      review_reason:'This server has not provided the recipient allocation and historical booking context yet.' }
  })
}

// Use the payment ledger’s reporting zone for a consistent calendar day on every dashboard.
const paymentClock = new Intl.DateTimeFormat('en-GB', {
  timeZone: 'Asia/Qatar', day: 'numeric', month: 'short', year: 'numeric',
  hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23', timeZoneName: 'shortOffset',
})

export function paymentCreationTime(value) {
  if (typeof value !== 'string' || !/T\d{2}:\d{2}.*(?:Z|[+-]\d{2}:\d{2})$/.test(value)) return null
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? null : paymentClock.format(date)
}
