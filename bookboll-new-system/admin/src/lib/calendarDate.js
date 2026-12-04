// Form dates are local calendar days, not UTC instants.
export function localCalendarDate(date = new Date()) {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`
}

// Group only consecutive selections so skipped days stay visible in a schedule preview.
export function groupCalendarDates(dates) {
  const months = new Map()
  for (const date of [...new Set(dates)].sort()) {
    const key = date.slice(0, 7)
    const day = Number(date.slice(8))
    if (!months.has(key)) months.set(key, [])
    const ranges = months.get(key)
    const previous = ranges.at(-1)
    if (previous && previous.end + 1 === day) previous.end = day
    else ranges.push({ start: day, end: day })
  }
  return Array.from(months, ([key, ranges]) => ({
    key,
    label: new Date(key + '-01T12:00:00').toLocaleDateString('en-US', { month: 'long', year: 'numeric' }),
    days: ranges.map(({ start, end }) => start === end ? String(start) : `${start}–${end}`).join(', '),
  }))
}

// Include the adjacent days that complete the first and last calendar weeks.
export function calendarMonth(year, month) {
  const first = new Date(year, month, 1)
  const last = new Date(year, month + 1, 0)
  const count = Math.ceil((first.getDay() + last.getDate()) / 7) * 7
  return Array.from({ length: count }, (_, index) => {
    const day = new Date(year, month, 1 - first.getDay() + index)
    return { date: localCalendarDate(day), inMonth: day.getMonth() === first.getMonth() }
  })
}
