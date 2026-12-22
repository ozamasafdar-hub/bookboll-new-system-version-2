// The server supplies the same role-scoped column groups to the report and the filter picker.
const numbers = new Set(['players','price','extras_total','discount','loyalty','tax','total','paid','refund'])
const ids = new Set(['id','customer_id','business_id','listing_id','venue_id','payments','payer','wallet','entries','treasury','treasury_entries'])
const dates = new Set(['date','created_date'])
const times = new Set(['start','end','created_time'])

export function filterKind(field) {
  if (ids.has(field)) return 'id'
  if (numbers.has(field)) return 'number'
  if (dates.has(field)) return 'date'
  if (times.has(field)) return 'time'
  return 'text'
}

export const choices = {
  creator: ['Platform','Provider','Customer','System','Unknown'],
  kind: ['Venue','Event'],
  status: ['confirmed','completed','cancelled','no_show','pending'],
  channel: ['admin','marketplace','site','auto','unknown'],
  purpose: ['Booking','Provider slot block','Needs review'],
  payment_status: ['Paid','Part paid','Pending','Deposit paid','Unpaid','Refunded','Refunded / adjusted','Needs review','Skipped','Cancelled'],
}

export function operators(field) {
  switch (filterKind(field)) {
    case 'number': return {eq:'Equals',min:'At least',max:'At most'}
    case 'date':
    case 'time': return {eq:'Is',min:'On or after',max:'On or before'}
    case 'id': return {eq:'Is'}
    default: return choices[field] ? {eq:'Is'} : {contains:'Contains',eq:'Is exactly'}
  }
}

export function newRule(field) {
  return {field, op:Object.keys(operators(field))[0], value:''}
}

export function appliedRules(rules) {
  return rules.map(({ field, op, value }) => ({ field, op, value:String(value ?? '').trim() }))
    .filter(rule => rule.field && rule.value)
}

export function readRules(input) {
  if (!input) return []
  try {
    const parsed = JSON.parse(input)
    if (Array.isArray(parsed) && parsed.length <= 48 && parsed.every(r => typeof r?.field === 'string' &&
      /^[a-z_]+$/.test(r.field) && !Object.hasOwn(Object.prototype,r.field) && typeof r.value === 'string' && r.value.trim() &&
      r.value.length <= 200 && typeof r.op === 'string' && Object.hasOwn(operators(r.field),r.op))) return parsed
  } catch {}
  return null
}

export function ruleError(rules) {
  for (const {field, value} of appliedRules(rules)) {
    if (filterKind(field) === 'id' && !/^[1-9]\d{0,18}$/.test(value)) return 'Enter a positive whole number for the ID.'
    if (filterKind(field) === 'number' && !/^-?(?:\d+(?:\.\d*)?|\.\d+)$/.test(value)) return 'Enter a valid number.'
  }
  return ''
}

// Older links with date_basis=created used the first range for the record date.
// Preserve their intersection with any explicit record dates.
export function bookingRanges(from, to, createdFrom, createdTo, basis) {
  if (basis !== 'created') return [from, to, createdFrom, createdTo]
  return ['', '', [from, createdFrom].filter(Boolean).sort().pop() || '', [to, createdTo].filter(Boolean).sort()[0] || '']
}

export function paymentTone(label) {
  const value = String(label || '').toLowerCase()
  if (value.includes('refund') || value.includes('adjusted')) return 'refund'
  if (['paid','fully paid'].includes(value)) return 'paid'
  if (['part paid','deposit paid'].includes(value)) return 'partial'
  if (['pending','unpaid','needs review'].includes(value)) return 'pending'
  if (['failed','cancelled'].includes(value)) return 'cancelled'
  return 'neutral'
}
