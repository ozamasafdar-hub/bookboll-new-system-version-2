import { toMinutes } from '../../lib/slots.js'

// All dates and times are local to the venue. Parallel units share elapsed
// time, but each one has its own price and will get a booking reference.
export function reviewDays(quote) {
  let number = 0
  return quote.perDay.map(day => {
    let through = 0
    const lines = day.lines.map(line => {
      const start = toMinutes(line.start)
      const end = toMinutes(line.end)
      const overnight = end <= start || end >= 1440
      const gap = through ? Math.max(0, start - through) : 0
      through = Math.max(through, end <= start ? end + 1440 : end)
      return { ...line, overnight, gap, units: line.slotTotals.map(amount => ({ number: ++number, amount })) }
    })
    return { date: day.date, lines, subtotal: day.subtotal }
  })
}
