// Form dates are local calendar days, not UTC instants.
export function localCalendarDate(date = new Date()) {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`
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
