import { toMinor, toMajor, percentOf } from '../lib/money.js'
import { slotCount } from '../lib/slotSelection.js'
/**
 * booking.js — customer-side facility booking, reusing the SAME engine as the
 * admin dashboard: slot generation/conflicts from lib/slots.js, the pricing-cell →
 * pricing-group → base_price resolution, and the bookings/booking_payments/
 * booking_addons tables. Customer web bookings are created with origin
 * 'bookboll_web' (a recognised admin origin) and payment pending (pay at venue).
 */
const PER_SPACE = new Set(['per_space', 'court'])
export function isPerPerson(listing) {
  const t = listing?.listing_type
  return !!t && !PER_SPACE.has(t)
}

// ── Slot holds ("reserved while you check out") ─────────────────────────────────
// A hold temporarily reserves a slot for THIS device so other users can't grab it,
// and the atomic RPC guarantees capacity is never exceeded. Everything degrades
// gracefully: if the bb_hold_* functions / slot_holds table aren't deployed yet,
// holds are skipped and booking behaves exactly as before.

// Stable per-device token used as the hold owner (works for guests, not just signed-in).
export function extensionSlotPrice(listing, fullPrice) {
  const mode = listing?.extension_pricing || 'none'
  const val = Number(listing?.extension_value) || 0
  if (mode === 'flat') return Math.max(0, val)
  if (mode === 'percent') return Math.max(0, Number(fullPrice) * (1 - val / 100))
  return Number(fullPrice) || 0   // 'none' → extra slots at full price
}
export function extensionsEnabled(listing) {
  return (listing?.extension_pricing === 'percent' || listing?.extension_pricing === 'flat') && Number(listing?.extension_value) > 0
}

// Only the first extension in each contiguous run is discounted.
export function isExtensionIndex(listing, index) {
  return index === 1 && extensionsEnabled(listing)
}

/**
 * The next slot the customer can be *offered* as a discounted extension: the
 * available slot immediately after the end of their current selection. Returns
 * null if extensions are off, nothing's selected, or there's no free next slot.
 */
/** Minutes one slot lasts, from its own times; the listing's slot_duration only when they are unreadable. */
export function slotMinutes(slot, listing) {
  const read = t => { const m = /^(\d{1,2}):(\d{2})/.exec(String(t || '')); return m ? Number(m[1]) * 60 + Number(m[2]) : null }
  const a = read(slot?.start_time), b = read(slot?.end_time)
  if (a == null || b == null) return Number(listing?.slot_duration) || 60
  return b > a ? b - a : b + 24 * 60 - a   // 00:00 or an earlier end crosses midnight
}

function groupBlocks(sortedSlots) {
  const blocks = []
  for (const s of sortedSlots) {
    const last = blocks[blocks.length - 1]
    if (last && last[last.length - 1].end_time === s.start_time) last.push(s)
    else blocks.push([s])
  }
  return blocks
}

// Add-ons are simple products: line charge = quantity × price, charged once for the whole
// booking (no per-hour / per-slot scaling). Extra args are ignored (legacy callers).
export function addonAmount(addon, qty) {
  return (qty || 0) * Number(addon.price || 0)
}

// ── Payment model ──────────────────────────────────────────────────────────────
// Bookboll-owned venue (location has no owner_user_id) → full ONLINE payment (all the
// money is Bookboll's). Provider venue → DEPOSIT (the platform fee, paid online) +
// remaining paid to the provider ON ARRIVAL. A Bookboll admin may also switch a
// provider listing to CASH (all on arrival) via cash_on_arrival.
/**
 * Resolve the payment options that apply for the current SURFACE.
 *  - 'marketplace' (default): the listing's standard options, unchanged.
 *  - 'site' (provider's own white-label site): the provider-customizable `site_*`
 *    options. The server resolves online availability from the business wallet
 *    or the legacy connection and returns it in `providerHasPayout`.
 * Returns an object shaped like a listing_payment_options row, so paymentPlan/checkout
 * consume it unchanged.
 */
export function effectivePaymentOptions(po, { surface = 'marketplace', providerHasPayout = false } = {}) {
  if (surface !== 'site') return po
  // Offer only the methods configured for this site and its quoted deposit.
  return {
    requireConfiguredMethods: true,
    deposit_enabled: !!po?.site_deposit_enabled,
    online_payment_enabled: !!po?.site_online_enabled && !!providerHasPayout,
    cash_on_arrival: !!po?.site_cash_enabled,
    deposit_percentage: Number(po?.site_deposit_percentage) || 0,
    ...(po?.site_deposit_floor_pct != null ? { deposit_floor_pct: po.site_deposit_floor_pct } : {}),
    deposit_amount: Number(po?.site_deposit_amount) || 0,
  }
}

export function paymentPlan(location, paymentOptions) {
  const bookbollOwned = !location?.owner_user_id
  const o = paymentOptions
  const depositPct = Number(o?.deposit_percentage) || 0
  const depositAmount = Number(o?.deposit_amount) || 0
  // A deposit needs a figure to charge — a fixed amount OR a percentage. There is no
  // house default: PaymentService computes the deposit from the listing's own
  // payment_options, so offering one that is merely "enabled" would promise a number
  // at checkout and then collect nothing.
  const hasDeposit = depositAmount > 0 || depositPct > 0
  if (o) {
    // Whatever the admin enabled — any combination; the customer picks if >1.
    const methods = []
    if (o.online_payment_enabled) methods.push('online')
    if (o.deposit_enabled && hasDeposit && !(Number(o.deposit_floor_pct) > 70)) methods.push('deposit')
    if (o.cash_on_arrival) methods.push('cash')
    if (methods.length || o.requireConfiguredMethods || Number(o.deposit_floor_pct) > 70) return { bookbollOwned, methods, depositPct, depositAmount, ...(o.deposit_floor_pct != null ? { depositFloorPct: Number(o.deposit_floor_pct) } : {}) }
  }
  // Nothing usable configured → ownership decides. A provider listing takes the money
  // on arrival rather than inventing a deposit it cannot charge.
  return bookbollOwned
    ? { bookbollOwned, methods: ['online'], depositPct: 0, depositAmount: 0 }
    : { bookbollOwned, methods: ['cash'], depositPct: 0, depositAmount: 0 }
}
// Checkout normally calls this for each priced slot. Round in checkout currency
// before adding the deposits so a cheaper slot keeps its own 70% ceiling.
export function paymentSplit(method, total, depositPct = 0, depositAmount = 0, bookingCount = 1, currency = '', floorPct = 0) {
  total = Number(total) || 0
  if (method === 'online') return { method: 'online', online: total, arrival: 0, deposit: 0, total }
  if (method === 'cash')   return { method: 'cash', online: 0, arrival: total, deposit: 0, total }
  const amt = Number(depositAmount) || 0
  const pct = Number(depositPct) || 0
  const n = Math.max(1, Number(bookingCount) || 1)
  const minor = toMinor(total, currency)
  const fee = percentOf(minor, floorPct)
  const target = amt > 0 ? toMinor(amt, currency) * n : percentOf(minor, pct)
  const due = Math.min(Math.floor(minor * 70 / 100), Math.max(fee, target))
  const deposit = toMajor(due, currency)
  return { method: 'deposit', online: deposit, arrival: toMajor(minor - due, currency), deposit, total }
}

// Badge text for the deposit line, following the SAME rule as paymentSplit above.
// A fixed-amount deposit has no percentage to quote (the listing sends
// `percentage: "0"` with it), so claiming "0%" next to a QAR 25 charge is wrong —
// the amount is already shown on the row, so the tag just reads "deposit".
export function depositTag(depositPct = 0, depositAmount = 0, bookingCount = 1) {
  const amt = Number(depositAmount) || 0
  if (amt > 0) {
    const n = Math.max(1, Number(bookingCount) || 1)
    return n > 1 ? `deposit \u00b7 ${n} \u00d7 ${amt}` : 'deposit'
  }
  const pct = Number(depositPct) || 0
  return pct > 0 ? `deposit \u00b7 ${pct}%` : 'deposit'
}
// Pure pricing only — this file computes quotes and payment splits and takes no money.
// The actual charge happens server-side: customer/apiBooking.js posts to
// /customer/payments/create-checkout-session and the customer is redirected to Stripe.
export function quoteBooking(listing, selectedSlots, addonsSelected = [], players = 1) {
  const slots = [...(selectedSlots || [])].sort((a, b) => a.start_time.localeCompare(b.start_time))
  const perPerson = isPerPerson(listing)
  const ppl = perPerson ? Math.max(1, players) : 1
  // Track adjacent times independently for each simultaneous reservation.
  // For 2 at 9 and 3 at 10, only two 10 o'clock slots are extensions.
  const previous = []
  const sessions = []
  // Match CustomerBookingQuoteService's two-decimal, per-reservation rounding.
  const roundPrice = value => Math.round((value + value * Number.EPSILON) * 100) / 100
  const blocks = groupBlocks(slots).map(block => {
    const lines = block.map(s => {
      const count = slotCount(s)
      let hasExtension = false
      const slotTotals = Array.from({ length: count }, (_, copy) => {
        const last = previous[copy]
        const index = last && last.end === s.start_time ? last.index + 1 : 0
        const extension = isExtensionIndex(listing, index)
        if (extension) hasExtension = true
        const price = extension ? extensionSlotPrice(listing, s.price) : Number(s.price) || 0
        const cost = roundPrice(price * ppl)
        const session = index ? last.session : { start:s.start_time, total:0, saved:0 }
        if (!index) sessions.push(session)
        session.end = s.end_time
        session.total = roundPrice(session.total + cost)
        if (extension) session.saved = roundPrice(Math.max(0, roundPrice(Number(s.price) * ppl) - cost))
        previous[copy] = { end: s.end_time, index, session }
        return cost
      })
      const total = roundPrice(slotTotals.reduce((sum, value) => sum + value, 0))
      return { slots: [s], start: s.start_time, end: s.end_time, count, slotTotals, total, hasExtension }
    })
    const slotTotals = lines.flatMap(line => line.slotTotals)
    const total = roundPrice(slotTotals.reduce((sum, value) => sum + value, 0))
    return { slots: block, lines, slotTotals, start: block[0].start_time, end: block[block.length - 1].end_time, total }
  })
  const slotsTotal = roundPrice(blocks.reduce((n, b) => n + b.total, 0))
  const totalSlots = slots.reduce((n, s) => n + slotCount(s), 0)
  const fullTotal = slots.reduce((n, s) => n + (Number(s.price) || 0) * slotCount(s), 0) * ppl
  // Each slot's own length: a custom-slot listing sells 60- and 90-minute
  // slots side by side, so "slots × slot_duration" would misstate the time.
  const totalMinutes = slots.reduce((n, s) => n + slotMinutes(s, listing), 0)
  const totalHours = totalMinutes / 60
  const pricedAddons = (addonsSelected || []).map(a => ({ ...a, amount: addonAmount(a, a.qty, totalHours) }))
  const addonsTotal = pricedAddons.reduce((n, a) => n + a.amount, 0)
  return { blocks, sessions, slotsTotal, addonsTotal, total: slotsTotal + addonsTotal, totalHours, totalMinutes, totalSlots, pricedAddons, savings: Math.max(0, roundPrice(fullTotal - slotsTotal)) }
}

/**
 * Create bookings for a multi-slot selection. Contiguous runs become one booking
 * each (spanning the run); non-contiguous selections become separate bookings in
 * the same checkout. Add-ons are charged once and attached to the first booking.
 * Payment is pending (pay at the venue). Same tables as the admin.
 */
