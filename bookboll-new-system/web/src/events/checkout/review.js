import { toMinutes } from '../../lib/slots.js'

// All dates and times are local to the venue. Parallel units share elapsed
// time, but each one has its own price and will get a booking reference.
export function reviewDays(quote) {
  let number = 0
  return quote.perDay.map(day => {
    let through = 0
    // Keep simultaneous courts independent, including a shorter session next
    // to a longer one. Equal spans can share a heading in the review.
    const spans = new Map()
    for (const session of day.sessions || []) {
      const key = session.start + '|' + session.end
      if (!spans.has(key)) spans.set(key, {start:session.start,end:session.end,slotTotals:[],savings:[],count:0,total:0})
      const span = spans.get(key)
      span.slotTotals.push(session.total)
      span.savings.push(session.saved)
      span.total += session.total
      span.count++
    }
    const lines = (day.sessions ? [...spans.values()] : day.lines).map(line => {
      const start = toMinutes(line.start)
      const end = toMinutes(line.end)
      const overnight = end <= start || end >= 1440
      const gap = through ? Math.max(0, start - through) : 0
      through = Math.max(through, end <= start ? end + 1440 : end)
      return { ...line, overnight, gap, units: line.slotTotals.map((amount,i) => ({ number: ++number, amount, ...(line.savings ? { saved:line.savings[i] } : {}) })) }
    })
    return { date: day.date, lines, subtotal: day.subtotal }
  })
}
