import { periodDates } from './paymentReport.js'

const dateText = (iso, year) => new Date(iso + 'T00:00:00Z').toLocaleDateString('en-GB', {
  day: 'numeric', month: 'short', year: year ? 'numeric' : undefined, timeZone: 'UTC',
})

export function homeDateLabel(from, to, year = false) {
  if (!from || !to) return ''
  if (from === to) return dateText(from, year)
  const start = from.slice(0, 7) === to.slice(0, 7)
    ? String(Number(from.slice(-2))) : dateText(from, from.slice(0, 4) !== to.slice(0, 4))
  return start + ' – ' + dateText(to, year || from.slice(0, 4) !== to.slice(0, 4))
}

// Match the reports' local, inclusive month-to-date convention. Weeks start on Monday.
export function homePeriods(now = new Date()) {
  const offset = (now.getDay() + 6) % 7
  const day = delta => periodDates('today', new Date(now.getFullYear(), now.getMonth(), now.getDate() + delta))[0]
  return [
    ['all', 'All time', '', ''],
    ['week', 'This week', day(-offset), day(0)],
    ['last_week', 'Past week', day(-offset - 7), day(-offset - 1)],
    ['month', 'This month', ...periodDates('month', now)],
    ['last_month', 'Past month', ...periodDates('last_month', now)],
  ].map(([key, label, from, to]) => ({ key, label, from, to }))
}
