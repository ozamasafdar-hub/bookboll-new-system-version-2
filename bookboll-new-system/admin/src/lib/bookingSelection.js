import { applySpecialDayPrice, dayWindows, slotsForWindows } from './specialDays.js'
import { slotAvailability } from './slots.js'

export const slotKey = s => `${s.booking_date}:${s.start_time}:${s.end_time}`
export const MAX_BATCH_SIZE = 100
export const countBookings = picks => picks.reduce((sum, p) => sum + p.quantity, 0)

export function scheduledSlots(listing, date, data, picks = []) {
  listing = { ...listing, ...data.listing }
  const schedule = dayWindows({ date, listing, hoursRows: data.listing_hours || [], specialRows: data.special_days || [] })
  if (schedule.closed) return []
  const dow = new Date(`${date}T12:00:00`).getDay()
  return slotsForWindows(listing, schedule.windows, date).map(slot => {
    const cell = (data.pricing_cells || []).find(c => Number(c.day_of_week) === dow && c.slot_time?.slice(0,5) === slot.start_time.slice(0,5))
    const group = (data.pricing_groups || []).find(g => String(g.id) === String(cell?.pricing_group_id))
    const price = Number(cell?.direct_price ?? group?.price ?? listing.base_price ?? 0)
    const dated = { ...slot, booking_date: date }
    const remaining = slotAvailability(dated, listing, data.existing_bookings, picks)
    return { ...dated, price: applySpecialDayPrice(price, schedule, slot.start_time), remaining, blocked: remaining === 0 }
  })
}

// Local calendar dates avoid a UTC offset moving a recurrence to the previous day.
export function weeklyDates(start, weekdays, weeks) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(start) || !Number.isInteger(weeks) || weeks < 1 || weeks > 12) return []
  const dates = []
  for (let i = 0; i < weeks * 7; i++) {
    const d = new Date(`${start}T12:00:00`)
    d.setDate(d.getDate() + i)
    if (weekdays.includes(d.getDay())) dates.push(`${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,'0')}-${String(d.getDate()).padStart(2,'0')}`)
  }
  return dates
}
