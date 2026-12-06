export const datedFormats = ['course', 'camp', 'time_pass', 'pack', 'drop_in']

export function isCalendarDate(value) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value || '')) return false
  const day = new Date(value + 'T12:00:00Z')
  return Number.isFinite(day.getTime()) && day.toISOString().slice(0, 10) === value
}

export function calendarDateLabel(value, options = { day:'numeric', month:'short', year:'numeric' }) {
  return isCalendarDate(value) ? new Date(value + 'T12:00:00Z').toLocaleDateString(undefined, { ...options, timeZone:'UTC' }) : ''
}

// Stripe keeps the original UTC day and clamps it in a shorter billing month.
export function finalInstalmentDate(anchor, count, timezone) {
  if (!Number.isInteger(count) || count < 2 || count > 24) return ''
  const final = new Date(anchor)
  if (!Number.isFinite(final.getTime())) return ''
  const day = final.getUTCDate()
  final.setUTCDate(1)
  final.setUTCMonth(final.getUTCMonth() + count - 1)
  const monthEnd = new Date(Date.UTC(final.getUTCFullYear(), final.getUTCMonth() + 1, 0))
  final.setUTCDate(Math.min(day, monthEnd.getUTCDate()))
  return new Intl.DateTimeFormat('sv-SE', {timeZone:timezone, year:'numeric', month:'2-digit', day:'2-digit'}).format(final)
}

export function termDateLabel(terms) {
  if (!isCalendarDate(terms.term_starts_on) || !isCalendarDate(terms.term_ends_on)) return 'Choose the start and end dates.'
  if (terms.term_starts_on === terms.term_ends_on) return calendarDateLabel(terms.term_starts_on)
  return calendarDateLabel(terms.term_starts_on) + ' – ' + calendarDateLabel(terms.term_ends_on)
}

export function termIssue(terms) {
  if (terms.access_window !== 'fixed') return ''
  if (!isCalendarDate(terms.term_starts_on) || !isCalendarDate(terms.term_ends_on)) return 'Choose the first and last date of this membership.'
  return terms.term_ends_on < terms.term_starts_on ? 'The last access date must be on or after the first date.' : ''
}

export function chronologicalSessions(rows) {
  return [...(rows || [])].sort((a,b) => String(a.date || '').localeCompare(String(b.date || '')) || String(a.start_time || '').localeCompare(String(b.start_time || '')))
}

export function datedScheduleIssue(rows, weekly, terms) {
  const validTime = /^(?:[01]\d|2[0-3]):[0-5]\d$/
  const byDate = new Map()
  for (const row of rows || []) {
    if (!isCalendarDate(row.date)) return 'Choose a valid date for each class.'
    if (!validTime.test(row.start_time) || !validTime.test(row.end_time) || row.start_time >= row.end_time) return 'Choose an end time after the start time for each class.'
    if (terms.access_window === 'fixed' && (row.date < terms.term_starts_on || row.date > terms.term_ends_on)) return 'Move the class on ' + calendarDateLabel(row.date) + ' inside the membership dates.'
    const weekday = new Date(row.date + 'T12:00:00Z').getUTCDay() || 7
    const sameDay = byDate.get(row.date) || []
    const overlaps = other => row.start_time < other.end_time && row.end_time > other.start_time
    if (sameDay.some(overlaps) || (weekly || []).some(slot => Number(slot.weekday) === weekday && overlaps(slot))) return 'Two classes overlap on ' + calendarDateLabel(row.date) + '. Choose separate times.'
    sameDay.push(row)
    byDate.set(row.date, sameDay)
  }
  return ''
}

export function classesOnDate(date, dated, weekly, terms = {}) {
  if (!isCalendarDate(date) || (terms.access_window === 'fixed' && (date < terms.term_starts_on || date > terms.term_ends_on))) return []
  const weekday = new Date(date + 'T12:00:00Z').getUTCDay() || 7
  return [...(dated || []).filter(row => row.date === date).map(row => ({...row, source:row, weekly:false})),
    ...(weekly || []).filter(row => Number(row.weekday) === weekday && row.start_time && row.end_time)
      .map(row => ({...row, date, source:row, weekly:true}))].sort((a,b) => a.start_time.localeCompare(b.start_time))
}

export function addDatedClasses(existing, dates, start, end, weekly, terms, editing = null) {
  const rows = existing.filter(row => row !== editing)
  for (const date of [...new Set(dates)].sort()) {
    if (!rows.some(row => row.date === date && row.start_time === start && row.end_time === end)) rows.push({date, start_time:start, end_time:end})
  }
  if (!dates.length) return {error:'Select at least one date.'}
  if (rows.length > 60) return {error:'A listing can have up to 60 individual classes. Select fewer dates.'}
  const error = datedScheduleIssue(rows, weekly, terms)
  return error ? {error} : {rows:chronologicalSessions(rows)}
}
