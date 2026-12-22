// The order limit applies across dates. One slot is one reservation regardless
// of how many people play, or how long that time lasts.
export const MAX_ORDER_SLOTS = 100

export function slotCount(slot) {
  const count = Number(slot?.slot_count)
  return Number.isInteger(count) && count > 0 && count <= MAX_ORDER_SLOTS ? count : 1
}

// Reuse the exact same windows and counts for discounts, tax and payment.
export function checkoutSlots(selectionByDate, players = 1) {
  return Object.keys(selectionByDate || {}).sort().flatMap(date =>
    [...(selectionByDate[date] || [])]
      .sort((a, b) => String(a.start_time).localeCompare(String(b.start_time)))
      .map(slot => ({
        date,
        start_time: String(slot.start_time).slice(0, 5),
        end_time: String(slot.end_time).slice(0, 5),
        quantity: Math.max(1, players || 1),
        slot_count: slotCount(slot),
      }))
  )
}

export function checkoutAddonIds(addons) {
  return (addons || []).filter(a => a.qty > 0).flatMap(a => Array(a.qty).fill(a.id))
}
