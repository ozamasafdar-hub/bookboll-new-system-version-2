<script setup>
import { t, arabic } from '../../events/account/labels.js'
import RewardHint from '../components/RewardHint.vue'
import BookingPolicyNotice from '../components/BookingPolicyNotice.vue'
import { toMinor, toMajor, percentOf } from '../../lib/money.js'
import { ref, onMounted, onBeforeUnmount, watch, computed, nextTick } from 'vue'
import { useRoute, useRouter, onBeforeRouteLeave } from 'vue-router'
import { selectedCountry, customer, isCustomer } from '../../lib/customerSession.js'
import { ensureSignedIn } from '../../lib/authGate.js'
import { setCheckoutSession, clearCheckoutSession, checkoutSession } from '../../customer/bookingSession.js'
import { useSeo, productLd } from '../../lib/seo.js'
import { facilityPath } from '../../lib/cityPages.js'
import { hostDraft, saveHostDraft } from '../../customer/hostDraft.js'
import { loadListing } from '../../customer/data.js'
import { quoteBooking, isPerPerson, extensionsEnabled, extensionSlotPrice, addonAmount, paymentPlan, paymentSplit, depositTag, effectivePaymentOptions } from '../../customer/booking.js'
import { loadDayAvailability, buildDaySlots, dayScheduleInfo, quoteBookingTax, createCustomerBookingsMulti, holdSlots, releaseSlot, releaseHolds, holdToken, loadMonthAvailability, cheapestAvailableForDay, PAY_MAP } from '../../customer/apiBooking.js'
import { MAX_ORDER_SLOTS, slotCount, checkoutSlots, checkoutAddonIds } from '../../lib/slotSelection.js'
import { validatePromo } from '../../lib/promocodes.js'
import CheckoutRewards from '../components/CheckoutRewards.vue'
import ProviderPoints from '../components/ProviderPoints.vue'
import CheckoutTax from '../components/CheckoutTax.vue'
import BookingCredit from '../components/BookingCredit.vue'
import { clearCustomerLoyaltyCache } from '../../lib/customerSession.js'
import { isWhiteLabel, isPreviewEnvironment } from '../../lib/brand.js'
import { getPrefillPhone, saveCustomerPhone } from '../../customer/customerPhones.js'
import { phoneProblem, dialForIso } from '../../customer/phone.js'
import { fmt12, dayPeriod, toMinutes, endMinutes, durationLabel } from '../../lib/slots.js'
import DateField from '../components/DateField.vue'
import PhoneInput from '../components/PhoneInput.vue'
import { ArrowLeft, ArrowRight, ArrowDown, MapPin, Clock, Building2, Check, Plus, Minus, Navigation, CalendarCheck, Calendar, ShieldCheck, User, Mail, Phone, Loader, Sparkles, X, Trophy, MousePointerClick, Tag, Info, Expand, Sun, Moon } from 'lucide-vue-next'
import Lightbox from '../components/Lightbox.vue'
import BrowseBreadcrumb from '../components/BrowseBreadcrumb.vue'
import ExpandableDescription from '../components/ExpandableDescription.vue'
import MoreVenueListings from '../components/MoreVenueListings.vue'
import CheckoutHeader from '../../events/checkout/CheckoutHeader.vue'
import OrderReview from '../../events/checkout/OrderReview.vue'
import BookingConfirmation from '../../events/checkout/BookingConfirmation.vue'
import { identifyAttempt } from '../../events/checkout/attempt.js'
import { browseReturnPath } from '../../lib/browseCatalog.js'
import { trackStorefrontEvent } from '../../lib/storefrontEvents.js'

const route = useRoute()
const router = useRouter()
const data = ref(null)
// Whether a slot advertises how many spaces are left. Absent means show it,
// so an older server behaves exactly as before. Presentation only — capacity
// is still enforced and a full slot still stops selling either way.
const showSpacesLeft = computed(() => data.value?.listing?.show_slot_capacity !== false)
const loading = ref(true)
let listingLoad = 0

// Listing photo gallery (first = cover). activePhoto drives the hero; thumbnails switch it.
const activePhoto = ref(0)
const gallery = computed(() => data.value?.photos?.length ? data.value.photos : (data.value?.photo ? [data.value.photo] : []))
const heroPhoto = computed(() => gallery.value[activePhoto.value] || gallery.value[0] || '')
const lightbox = ref(false)   // full-screen photo viewer

// "Select mode": opened from the game host wizard. The host picks a date + time here
// (reusing the normal booking selection), then "Use this for my game" stashes the
// court + date + slots and returns to the wizard's Contact step.
const selectMode = computed(() => ['game', 'tournament', 'event'].includes(route.query.host))

// Reveal availability when a customer starts booking on any screen size.
// Desktop replaces the booking/directions cards in place; mobile focuses the picker.
const bookingOpen = ref(false)
const bookingHeading = ref(null)
async function openBooking(scroll = false) {
  bookingOpen.value = true
  await nextTick()
  const header = typeof document !== 'undefined' && document.getElementById('court-title')
  if (header && !selectMode.value) {
    header.focus({ preventScroll:true })
    window.scrollTo({ top:0, behavior:window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' })
    return
  }
  if (scroll === true || window.matchMedia('(max-width: 760px)').matches) bookingHeading.value?.scrollIntoView({ block: 'start', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' })
  bookingHeading.value?.focus({ preventScroll: true })
}
const selectKind = computed(() => route.query.host === 'tournament' ? 'match' : route.query.host === 'event' ? 'event' : 'game')
// Host select mode (game / hangout / tournament match) reuses the NORMAL multi-slot
// picker — the event/match length is whatever slots the host books (no fixed block).
async function useForGame() {
  const sel = (selectedByDate.value[date.value] || []).slice().sort((a, b) => String(a.start_time).localeCompare(String(b.start_time)))
  if (!sel.length) return
  // Event setup has a 20-minute hold, separate from ordinary booking checkout.
  // so nobody grabs them while the host finishes setting up, and pass the deadline back so
  // the wizard can show a countdown. Best-effort: degrades to no-hold if holds aren't live.
  let holdExpiresAt = 0
  try {
    const held = await holdSlots(l.value, date.value, sel.map(s => ({ start_time: s.start_time, end_time: s.end_time })), { purpose: 'event' })
    if (held && held.ok === false) { err.value = 'That time was just taken — please pick another slot.'; loadDay(); return }
    if (held?.expiresAt) holdExpiresAt = new Date(held.expiresAt).getTime()
  } catch { /* holds unavailable — proceed without a reservation */ }
  saveHostDraft({
    type: route.query.host || 'game',
    selectedCourtId: route.params.id,
    gameDate: date.value,
    gameSlots: sel.map(s => ({ start_time: s.start_time, end_time: s.end_time, price: Number(s.price) || 0 })),
    pickHoldExpiresAt: holdExpiresAt,
  })
  router.push('/host-game')
}
function cancelSelect() { router.push('/host-game') }

function ymd(d) { const z = n => String(n).padStart(2, '0'); return `${d.getFullYear()}-${z(d.getMonth() + 1)}-${z(d.getDate())}` }
const date = ref(ymd(new Date()))
let suppressDateWatch = false   // set during load() so setting date.value doesn't double-fetch
const slots = ref([])
const loadingSlots = ref(false)
// Special-day / weekly-schedule info for the shown date — drives the
// "Closed — <name>" and "Special hours" notices above the slot grid.
const daySched = ref(null)
const oneGame = typeof location !== 'undefined' && isPreviewEnvironment(location.hostname)
const changeDayDialog = ref(null)
const proposedDay = ref('')
function dayName(value) {
  return new Date(value + 'T00:00:00').toLocaleDateString(arabic.value ? 'ar' : 'en-GB', { weekday:'short', month:'short', day:'numeric' })
}
function sameDaySlot(slot) {
  const end = String(slot.end_time).slice(0,5)
  return end === '00:00' || end > String(slot.start_time).slice(0,5)
}
function chooseDay(next) {
  if (!next || next === date.value || selectionPending.value || saving.value || suppressDateWatch) return
  if (oneGame && !selectMode.value && selected.value.length) {
    proposedDay.value = next
    changeDayDialog.value.showModal()
    return
  }
  date.value = next
}
async function changeDay() {
  if (selectionPending.value || saving.value) return
  const generation = listingLoad, next = proposedDay.value
  selectionPending.value = true
  try {
    await dropHolds()
    if (generation !== listingLoad) return
    clearCheckoutSession()
    selectedByDate.value = {}
    removePromo()
    err.value = ''
    date.value = next
    changeDayDialog.value?.close()
  } finally {
    if (generation === listingLoad) selectionPending.value = false
  }
}

const selectedByDate = ref({})     // { 'YYYY-MM-DD': [{start_time,end_time,price,slot_count}] }
const players = ref(1)
const addonQty = ref({})
const saving = ref(false)
const err = ref('')
const success = ref(null)
const guest = ref({ name: '', email: '', phone: '' })
const phone = ref('')   // checkout phone (per-country; prefilled + saved). Used for guest & signed-in.
// The venue rings this number, so checkout requires a COMPLETE one — the API only
// asks for `nullable|string|min:5`, which "+974 5" satisfies. Surface the problem
// once the shopper has left the field or tried to pay, not while they're typing.
const phoneTouched = ref(false)
const phoneErr = computed(() => phoneProblem(phone.value, dialForIso(selectedCountry.value?.iso_code)))
const showPhoneErr = computed(() => phoneTouched.value && !!phoneErr.value)
const step = ref(1)   // 1 = time picker, 'review' = itemised schedule, 2 = payment
const stage = computed(() => step.value === 1 ? 0 : step.value === 'review' ? 1 : 2)
function focusStage() {
  nextTick(() => {
    if (typeof document === 'undefined') return
    document.getElementById('court-title')?.focus({ preventScroll: true })
    window.scrollTo({ top: 0, behavior: 'instant' })
  })
}

// ── Slot hold countdown ("reserved for 9:58…") ───────────────────────────────
const holdExpiresAt = ref(0)     // epoch ms; 0 = no active hold
const holdRemaining = ref(0)     // seconds left
const holdActive = ref(false)    // true once a real (non-degraded) hold is in place
const holdExpiredMsg = ref(false)
let holdTimer = null
const holdMMSS = computed(() => {
  const s = Math.max(0, holdRemaining.value)
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`
})
function stopHoldTimer() { if (holdTimer) { clearInterval(holdTimer); holdTimer = null } }
function startHoldTimer(expEpoch) {
  holdExpiresAt.value = expEpoch
  holdActive.value = true
  stopHoldTimer()
  const tick = () => {
    holdRemaining.value = Math.max(0, Math.round((holdExpiresAt.value - Date.now()) / 1000))
    if (holdRemaining.value <= 0) onHoldExpired()
  }
  tick()
  holdTimer = setInterval(tick, 1000)
}
async function onHoldExpired() {
  stopHoldTimer()
  holdActive.value = false
  if (saving.value || checkoutSession.value?.paymentSessionId) return
  holdExpiresAt.value = 0
  await releaseHolds(l.value)
  clearCheckoutSession()
  selectedByDate.value = {}
  step.value = 1
  holdExpiredMsg.value = true
  loadDay()
}
async function dropHolds() {
  stopHoldTimer()
  holdActive.value = false
  holdExpiresAt.value = 0
  await releaseHolds(l.value)
}
// Each hold sets the absolute count for one window. A removed window needs an
// explicit unlock even when the shopper is keeping other times in the cart.
async function syncHolds({ changed, removed, day } = {}) {
  if (selectMode.value) return { ok: true }   // host-game picker doesn't reserve
  const generation = listingLoad, listing = l.value
  const selection = { ...selectedByDate.value }
  const dates = Object.keys(selection).filter(d => selection[d]?.length)
  if (!dates.length) { await dropHolds(); clearCheckoutSession(); return { ok: true } }
  if (removed) {
    if (selection[day]?.length) await Promise.all(removed.map(slot => releaseSlot(listing, day, slot)))
    else await releaseHolds(listing, day)
  }
  // A +/- tap should only update its own hold. Keep the earlier expiry of any
  // other holds. Revalidate every window on resume and before checkout.
  const onlyChanged = changed && holdActive.value
  let earliest = onlyChanged && (dates.length > 1 || selection[day].length > 1) ? holdExpiresAt.value : null
  for (const d of onlyChanged ? [day] : dates) {
    const held = await holdSlots(listing, d, onlyChanged ? [changed] : selection[d])
    if (generation !== listingLoad || selection[d] !== selectedByDate.value[d]) return { ok: false, stale: true }
    if (!held.ok) return { ok: false, date: d, start_time: held.start_time, reason: held.reason }
    if (held.expiresAt) { const t = new Date(held.expiresAt).getTime(); earliest = earliest ? Math.min(earliest, t) : t }
  }
  if (earliest) { startHoldTimer(earliest); writeCheckoutSession(earliest) }   // real holds → live countdown + resumable session (degraded → neither)
  return { ok: true }
}

// A short "when" label for the floating resume card (first day + time, "+N days" if multiple).
function sessionWhenLabel() {
  const pd = fullQuote.value.perDay
  if (!pd.length) return ''
  const d0 = pd[0], b0 = d0.blocks[0]
  let lbl = `${fmtDate(d0.date)}${b0 ? ', ' + fmtTime(b0.start) : ''}`
  const extra = fullQuote.value.dates.length - 1
  if (extra > 0) lbl += ` +${extra} day${extra > 1 ? 's' : ''}`
  return lbl
}
// Persist the in-progress checkout so the hold survives navigation/refresh (resume card).
function writeCheckoutSession(expEpoch, overrides = {}) {
  const previous = checkoutSession.value
  setCheckoutSession({
    attempt: previous?.listingId === route.params.id ? previous.attempt : undefined,
    currentDate: date.value,
    listingId: route.params.id,
    listingName: l.value.name || 'Venue',
    locationName: loc.value?.name || '',
    currency: cur.value,
    total: fullQuote.value.total,
    slotCount: fullQuote.value.totalSlots,
    players: players.value,
    addonQty: { ...addonQty.value },
    whenLabel: sessionWhenLabel(),
    selectionByDate: JSON.parse(JSON.stringify(selectedByDate.value)),
    expiresAt: expEpoch,
    holdToken: holdToken(),
    ...overrides,
  })
}

// Live grid: when anyone else holds/releases/books a slot on this listing, refresh the
// day the customer is viewing so taken times grey out in real time. No-op if Realtime
// isn't enabled on the project (subscription just never fires).
let reloadDebounce = null
function setupRealtime(_listingId) {
  teardownRealtime()
}
function teardownRealtime() {
  clearTimeout(reloadDebounce)
}

const l = computed(() => data.value?.listing || {})
const loc = computed(() => data.value?.location || null)
/* The currency the VENUE charges in — not the one the visitor is browsing from.
   This read selectedCountry (the storefront's country picker), so someone browsing
   with Pakistan selected saw "PKR 250" on a Qatar pitch priced at 250 QAR: same
   number, wrong money, on a real checkout. /fetch-time-slots now names the venue's
   currency, resolved server-side exactly as the booking is charged; the old chain
   stays as the fallback for the first paint, before any day has loaded. */
const serverCurrency = ref('')
const cur = computed(() => serverCurrency.value
  || loc.value?.currency
  || loc.value?.currency_override
  || selectedCountry.value?.currency_code
  || '')
const slotMins = computed(() => l.value.slot_duration || 60)
const perPerson = computed(() => isPerPerson(l.value))
const maxPlayers = computed(() => Math.max(1, l.value.capacity || 1))
const canExtend = computed(() => extensionsEnabled(l.value))

const selected = computed(() => selectedByDate.value[date.value] || [])           // current day
const selectedSet = computed(() => new Set(selected.value.map(s => s.start_time)))
const dayQuote = computed(() => quoteBooking(l.value, selected.value, [], players.value))   // current day blocks

// discounted price per slot on the CURRENT day: extension slots within a selected
// run, plus the next free slot after EACH run (the per-block offer).
const slotPriceMap = computed(() => {
  const m = {}
  if (!canExtend.value) return m
  for (const b of dayQuote.value.blocks) {
    b.slots.forEach((s, i) => {
      const disc = b.lines[i].hasExtension
      m[s.start_time] = disc ? { price: extensionSlotPrice(l.value, s.price), disc: true } : { price: Number(s.price), disc: false }
    })
    if (b.slots.length === 1) {
      const next = slots.value.find(x => x.start_time === b.end && x.available && !selectedSet.value.has(x.start_time))
      if (next) { const ext = extensionSlotPrice(l.value, Number(next.price)); m[next.start_time] = { price: ext, disc: ext < Number(next.price) } }
    }
  }
  return m
})
function priceFor(s) { return slotPriceMap.value[s.start_time]?.price ?? s.price }
function isDisc(s) { return !!slotPriceMap.value[s.start_time]?.disc }

// Hide times that have already passed today — they're never bookable and just
// clutter the grid (booked/full FUTURE slots are still shown so the user can see
// what's taken and pick an adjacent time).
const visibleSlots = computed(() => {
  const selectedLines = new Map(dayQuote.value.blocks.flatMap(block => block.lines).map(line => [line.start, line]))
  return slots.value.filter(s => !s.past && (!oneGame || sameDaySlot(s))).map(s => {
    const line = selectedLines.get(s.start_time)
    const count = line?.count || 0
    const available = availableForTime(s)
    const limit = Math.min(available, s.slotCountLimit ?? s.capacity ?? 1, MAX_ORDER_SLOTS - fullQuote.value.totalSlots + count)
    const adjustable = !selectMode.value && !!count && (count > 1 || limit > 1)
    // A time can include a mixture of extension and standard rates.
    const rates = new Map()
    for (const price of line?.slotTotals || []) rates.set(price, (rates.get(price) || 0) + 1)
    const playersPerSlot = !selectMode.value && perPerson.value && count && players.value > 1 ? players.value : 0
    const limitReason = fullQuote.value.totalSlots >= MAX_ORDER_SLOTS ? `${MAX_ORDER_SLOTS} per order`
      : count > limit ? 'Choose fewer slots' : available <= count ? 'No more left' : 'Maximum per time'
    const overnight = toMinutes(s.end_time) <= toMinutes(s.start_time) || toMinutes(s.end_time) >= 1440
    return { ...s, count, limit, adjustable, limitReason, overnight, total: line?.total, rates, playersPerSlot, remaining: Math.max(0, available - count) }
  })
})
const hasMultipleSlots = computed(() => !selectMode.value && visibleSlots.value.some(s => s.available && s.limit > 1))

// Price heat-map for the day: green = cheapest tier, amber = mid, red = priciest.
// Ranked over the day's DISTINCT prices so all three colours show even when prices
// cluster. Discounted (extension) slots are always green (best value).
const dayPrices = computed(() =>
  [...new Set(slots.value.filter(s => s.available).map(s => Number(s.price) || 0))].sort((a, b) => a - b)
)
function tierClass(s) {
  if (isDisc(s)) return 'tier-low'
  const ps = dayPrices.value
  if (ps.length < 2) return ''
  const frac = ps.indexOf(Number(s.price) || 0) / (ps.length - 1)   // 0 cheapest → 1 priciest
  return frac <= 0.34 ? 'tier-low' : frac <= 0.67 ? 'tier-mid' : 'tier-high'
}

// One offer per contiguous run on the current day (handles gaps → multiple offers).
const offers = computed(() => {
  if (!canExtend.value) return []
  const out = []
  for (const b of dayQuote.value.blocks) {
    if (b.slots.length > 1) continue   // this run already hit its discount cap
    const next = visibleSlots.value.find(x => x.start_time === b.end && x.available && x.limit > 0 && !x.count)
    if (next) { const full = Number(next.price), ext = extensionSlotPrice(l.value, full); out.push({ slot: next, fullPrice: full, extPrice: ext, savings: Math.max(0, full - ext), savePct: full > 0 ? Math.round((1 - ext / full) * 100) : 0 }) }
  }
  return out
})

const selectedAddons = computed(() => (data.value?.addons || []).map(a => ({ ...a, qty: addonQty.value[a.id] || 0 })).filter(a => a.qty > 0))

// Aggregate across ALL selected days (the real checkout).
const fullQuote = computed(() => {
  const dates = Object.keys(selectedByDate.value).filter(d => (selectedByDate.value[d] || []).length).sort()
  let slotsTotal = 0, savings = 0, totalSlots = 0, totalMinutes = 0
  const combine = typeof location !== 'undefined' && isPreviewEnvironment(location.hostname) && !perPerson.value
  const perDay = dates.map(d => {
    const q = quoteBooking(l.value, selectedByDate.value[d], [], players.value)
    slotsTotal += q.slotsTotal; savings += q.savings; totalSlots += q.totalSlots; totalMinutes += q.totalMinutes
    // A continuous range becomes ambiguous when more than one reservation
    // starts at a particular time. Show each time and its own total instead.
    return { date: d, sessions: combine ? q.sessions : null, subtotal: q.slotsTotal, lines: q.blocks.flatMap(b => b.lines), blocks: q.blocks.flatMap(b => b.lines.some(line => line.count > 1) ? b.lines : [b]) }
  })
  // Summed per slot: custom-slot listings mix lengths, so slots × slot_duration would be wrong.
  const totalHours = totalMinutes / 60
  const pricedAddons = selectedAddons.value.map(a => ({ ...a, amount: addonAmount(a, a.qty, totalHours) }))
  const addonsTotal = pricedAddons.reduce((n, a) => n + a.amount, 0)
  const totalBookings = combine ? perDay.reduce((n,day)=>n+day.sessions.length,0) : totalSlots
  return { dates, perDay, totalBookings, slotsTotal, savings, totalSlots, totalMinutes, addonsTotal, pricedAddons, total: slotsTotal + addonsTotal,
    playersPerSlot: perPerson.value ? players.value : 1 }
})

// A restored checkout session or a bot deep-link arrives with slots already selected —
// skip the details intro and land straight in the picker.
watch(() => fullQuote.value.totalSlots, (n) => { if (n > 0) bookingOpen.value = true }, { immediate: true })
watch([players, addonQty, date], () => {
  if (holdActive.value && !saving.value && !selectionPending.value && !selectMode.value) writeCheckoutSession(holdExpiresAt.value)
}, { deep: true })

// ── Promo code ────────────────────────────────────────────────────────────────
const promoInput = ref('')
const promo = ref(null)        // { code(row), discount } once applied
const promoError = ref('')
const promoBusy = ref(false)
const promoDiscount = computed(() => Math.min(Number(promo.value?.discount || 0), fullQuote.value.total))
const payableTotal = computed(() => Math.max(0, fullQuote.value.total - promoDiscount.value))
async function applyPromo() {
  promoError.value = ''
  if (!requirePaymentMethod()) return
  promoBusy.value = true
  // Preview only — the server re-validates and applies the discount at booking time.
  const res = await validatePromo(promoInput.value, {
    amount: fullQuote.value.total,
    locationId: loc.value?.id || null,
    listingId: l.value?.id || route.params.id,
    paymentMethod: PAY_MAP[payMethod.value],
    surface: surface.value, bookingCount: bookingCount.value,
    slots: checkoutSlots(selectedByDate.value, players.value),
    addOns: checkoutAddonIds(selectedAddons.value),
  })
  promoBusy.value = false
  if (!res.ok) { promo.value = null; promoError.value = res.reason; return }
  promo.value = { code: res.code, discount: res.discount, fundingName: res.fundingName, platformFunded: res.platformFunded, depositDue: res.depositDue }
}
function removePromo() { promo.value = null; promoInput.value = ''; promoError.value = '' }

// Payment: bookboll-owned → online; provider → deposit (+ cash if admin-enabled).
// Surface decides WHICH options apply: the provider's own white-label site uses their
// customizable `site_*` options (full online gated on a connected payout method); the
// Bookboll marketplace uses the standard options.
const surface = computed(() => (isWhiteLabel.value ? 'site' : 'marketplace'))
const providerHasPayout = computed(() => !!data.value?.providerHasPayout)
const bookingTerms = ref(null)
const payMethod = ref('')
const paymentAttempted = ref(false)
const paymentMethods = ref(null)
const slotSubtotals = computed(() => fullQuote.value.perDay.flatMap(day => day.sessions?.map(row=>row.total) ?? day.blocks.flatMap(block => block.slotTotals))
  .map((price, i) => price + (i === 0 ? fullQuote.value.addonsTotal : 0)))
const plan = computed(() => {
  const options = effectivePaymentOptions(data.value?.paymentOptions, { surface: surface.value, providerHasPayout: providerHasPayout.value })
  const available = paymentPlan(loc.value, options)
  if (!available.methods.includes('deposit')) return available
  const fits = slotSubtotals.value.every(price => {
    const minor = toMinor(price, cur.value)
    return percentOf(minor, available.depositFloorPct || 0) <= Math.floor(minor * 70 / 100)
  })
  return fits ? available : { ...available, methods: available.methods.filter(method => method !== 'deposit') }
})
const paymentSelected = computed(() => plan.value.methods.includes(payMethod.value))
const bookingUnavailable = computed(() => !!data.value && !selectMode.value && !plan.value.methods.length)
const unavailableMessage = 'Online booking is currently unavailable for this listing. Please contact the venue.'
const paymentError = computed(() => bookingUnavailable.value ? unavailableMessage : paymentAttempted.value && !paymentSelected.value ? 'Please choose a payment method to continue.' : '')
// A fixed deposit is charged once per booking, and the server books one slot per booking.
const bookingCount = computed(() => fullQuote.value.totalBookings || 1)
// cur is the VENUE's currency, so the deposit rounds to the same minor unit the server bills in.
const tax = ref(null), taxBusy = ref(false), taxError = ref(''), taxRetry = ref(0)
const paySplit = computed(() => {
  if (!paymentSelected.value) return null
  if (tax.value) {
    const { total_minor, online_minor } = tax.value
    const online = toMajor(online_minor, cur.value)
    return { method: payMethod.value, online, deposit: online, total: toMajor(total_minor, cur.value), arrival: toMajor(total_minor - online_minor, cur.value) }
  }
  const funded = Number(promo.value?.platformFunded) || 0
  const split = paymentSplit(payMethod.value, payableTotal.value + funded, plan.value.depositPct, plan.value.depositAmount, bookingCount.value, cur.value, plan.value.depositFloorPct)
  if (payMethod.value === 'deposit' && promo.value?.depositDue != null) return { ...split, online: promo.value.depositDue, deposit: promo.value.depositDue, arrival: Math.max(0, payableTotal.value - promo.value.depositDue), total: payableTotal.value }
  if (payMethod.value === 'deposit' && !promo.value) {
    const prices = discountedSlots(slotSubtotals.value, providerSelection.value?.amount, cur.value)
    const due = prices.reduce((sum, price) => sum + paymentSplit('deposit', price,
      plan.value.depositPct, plan.value.depositAmount, 1, cur.value, plan.value.depositFloorPct).online, 0)
    const online = toMajor(toMinor(due, cur.value), cur.value)
    const total = payableTotal.value - (providerSelection.value?.amount || 0)
    return { ...split, total, online, deposit: online, arrival: toMajor(toMinor(total - online, cur.value), cur.value) }
  }
  if (payMethod.value === 'cash') return { ...split, total: payableTotal.value, arrival: payableTotal.value }
  return { ...split, online: Math.max(0, split.online - funded), deposit: Math.max(0, split.deposit - funded), total: payableTotal.value }
})
watch(fullQuote, () => { if (promo.value) { promo.value = null; promoError.value = 'Booking changed. Apply your promo code again.' } })
watch(payMethod, () => { if (promo.value) { promo.value = null; promoError.value = 'Payment method changed. Apply your promo code again.' } })
const depositLabel = computed(() => depositTag(plan.value.depositPct, plan.value.depositAmount, bookingCount.value))
function solePaymentMethod() { return data.value && plan.value.methods.length === 1 ? plan.value.methods[0] : '' }
watch(plan, (p, previous) => {
  if (p.methods.length === 1) payMethod.value = solePaymentMethod()
  else if (previous?.methods.length === 1 || !p.methods.includes(payMethod.value)) payMethod.value = ''
})
// Only a sole available method is automatic. Multiple options require a fresh choice.
watch(step, (value, previous) => {
  if (value === 2 && previous !== 2) { payMethod.value = solePaymentMethod(); paymentAttempted.value = false }
})
watch(payMethod, () => {
  paymentAttempted.value = false
  // Payment-specific promos must be checked again for the newly chosen method.
  if (promo.value) { promo.value = null; promoError.value = 'Payment method changed. Apply your promo code again.' }
})
function requirePaymentMethod() {
  if (paymentSelected.value) return true
  paymentAttempted.value = true
  nextTick(() => {
    paymentMethods.value?.scrollIntoView({ block: 'center', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' })
    paymentMethods.value?.querySelector('input')?.focus({ preventScroll: true })
  })
  return false
}
const PAY_LABEL = { deposit: 'Deposit + on arrival', cash: 'Pay on arrival', online: 'Pay online' }
const PAY_NOTE = { deposit: 'Deposit secures your booking; pay the balance at the venue.', cash: 'No prepayment — pay when you arrive.', online: 'Pay securely online.' }
const PAY_DESC = {
  deposit: 'Pay a small deposit now to lock in your booking — the deposit is non-refundable. The rest is paid in person at the venue when you arrive.',
  online: 'Pay the full amount now. There is nothing left to pay at the venue.',
  cash: 'Pay nothing now — pay the full amount in person when you arrive.',
}

// Only a server-confirmed quote reduces the online amount; arrival payment stays intact.
const rewardSelection = ref(null)
const rewardsControl = ref(null)
const rewardsCountryId = computed(() => loc.value?.country_id || l.value?.country_id || null)
const rewardsCheckout = computed(() => ({
  listing_id: l.value?.id, venue_id: loc.value?.id, surface: surface.value,
  slots: checkoutSlots(selectedByDate.value, players.value), add_ons: checkoutAddonIds(selectedAddons.value),
  payment_method: PAY_MAP[payMethod.value], promocode: promo.value?.code?.code || null,
}))
const providerSelection = ref(null), providerActive = ref(false)
function providerStatus(active) {
  providerActive.value = active
  if (active) rewardSelection.value = null
}
const rewardAmount = computed(() => providerSelection.value?.amount || rewardSelection.value?.amount || 0)
const useBookingCredit = ref(false)
const bookingCreditAmount = ref(0)
const bookingCreditQuote = ref(null)
const customerTotal = computed(() => tax.value ? toMajor(tax.value.total_minor, cur.value) : payableTotal.value - rewardAmount.value)
const beforeCredit = computed(() => tax.value ? paySplit.value?.online || 0 : Math.max(0,(paySplit.value?.online ?? 0) - (payMethod.value === 'deposit' && providerSelection.value ? 0 : rewardAmount.value)))

// Match the server's largest-remainder distribution before rounding each slot's deposit.
function discountedSlots(prices, discount, currency) {
  if (!discount) return prices
  const weights = prices.map(p => toMinor(p, currency))
  const sum = weights.reduce((a,b) => a+b, 0)
  const amount = toMinor(discount, currency)
  if (!sum) return prices
  const parts = weights.map(w => Math.floor(amount*w/sum))
  const extra = amount - parts.reduce((a,b) => a+b, 0)
  const order = weights.map((w,i) => ({i, rem:amount*w%sum})).sort((a,b) => b.rem-a.rem)
  for (const {i} of order.slice(0,extra)) parts[i]++
  return weights.map((w,i) => toMajor(w-parts[i],currency))
}
const chargeNow = computed(() => Math.max(0,beforeCredit.value - (useBookingCredit.value ? bookingCreditAmount.value : 0)))

const hoursLabel = computed(() => durationLabel(fullQuote.value.totalMinutes))
// Confirm button states the amount actually charged today.
const confirmLabel = computed(() => {
  if (saving.value) return 'Booking…'
  if (bookingUnavailable.value) return 'Booking unavailable'
  if (!paymentSelected.value) return 'Continue'
  if (paySplit.value.method === 'cash') return 'Confirm booking'
  if (chargeNow.value === 0 && useBookingCredit.value) return 'Confirm with booking credit'
  return `Pay ${cur.value} ${Number(chargeNow.value).toLocaleString()} & confirm`
})

const dateLabel = computed(() => new Date(date.value + 'T00:00:00').toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric' }))
function fmtDate(d) { return new Date(d + 'T00:00:00').toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' }) }
function fmtTime(t) { return fmt12(t) }

// Calendar "From {price}" labels = cheapest AVAILABLE slot per day (so booked-out cheap
// slots don't mislead). Loaded per viewed month, on demand, and cached.
const monthPrices = ref({})          // { 'YYYY-MM-DD': cheapest available price | null }
const loadedMonths = new Set()       // 'y-m' already fetched
let lastMonthView = new Date()
function priceForDate(ds) { const v = monthPrices.value[ds]; return v === undefined ? null : v }
async function ensureMonthPrices(viewDate, force = false) {
  if (!data.value || selectMode.value) return
  const generation = listingLoad
  const listing = l.value
  lastMonthView = viewDate
  const y = viewDate.getFullYear(), m = viewDate.getMonth()
  const key = `${y}-${m}`
  if (loadedMonths.has(key) && !force) return
  loadedMonths.add(key)
  const z = n => String(n).padStart(2, '0')
  const days = new Date(y, m + 1, 0).getDate()
  const from = `${y}-${z(m + 1)}-01`, to = `${y}-${z(m + 1)}-${z(days)}`
  const month = await loadMonthAvailability(listing, from, to)
  if (generation !== listingLoad) return
  const next = { ...monthPrices.value }
  for (let d = 1; d <= days; d++) { const ds = `${y}-${z(m + 1)}-${z(d)}`; next[ds] = cheapestAvailableForDay(listing, ds, month, holdToken()) }
  monthPrices.value = next
}
function onCalMonth(viewDate) { ensureMonthPrices(viewDate) }

async function load() {
  const generation = ++listingLoad
  loading.value = true
  const detail = await loadListing(route.params.id)
  if (generation !== listingLoad) return
  data.value = detail
  if (detail?.listing?.id) trackStorefrontEvent('ViewContent', { kind: 'listing', id: detail.listing.id,
    value: Number(detail.startPrice), currency: detail.location?.currency || detail.listing.currency })
  activePhoto.value = 0
  loading.value = false
  if (isCustomer.value) guest.value = { name: customer.value.full_name || '', email: customer.value.email || '', phone: '' }
  phone.value = getPrefillPhone(selectedCountry.value?.id)   // this country's number, else the account's
  if (!selectMode.value) setupRealtime(data.value?.listing?.id)   // live grid updates
  // All date.value mutations below are followed by a single loadDay() at the end — mute the
  // date watcher so we don't fire two or three overlapping availability fetches (and a
  // loading flash) on one page open.
  suppressDateWatch = true
  const confirmedId = Number(route.query.confirmed_booking)
  if (!selectMode.value && Number.isSafeInteger(confirmedId) && confirmedId > 0) {
    suppressDateWatch = false
    success.value = { bookingIds: [confirmedId] }
    return
  }
  const sess = checkoutSession.value
  const active = sess && Number(sess.expiresAt) > Date.now()
  const sameListing = !selectMode.value && sess?.listingId === route.params.id
  if (sameListing && sess.paymentSessionId) {
    suppressDateWatch = false
    return router.replace({ path: '/payment/cancel', query: { checkout_session: sess.paymentSessionId } })
  }
  const resumed = sameListing && (active || sess.recheck)
  const savedDays = Object.keys(sess?.selectionByDate || {}).filter(day => sess.selectionByDate[day]?.length)
  if (resumed && oneGame && (savedDays.length > 1 || savedDays.some(day => !sess.selectionByDate[day].every(sameDaySlot)))) {
    await dropHolds()
    if (generation !== listingLoad) return
    clearCheckoutSession()
    err.value = t('Your previous selection covered more than one day. Please select times for one date per checkout.', 'كان اختيارك السابق يشمل أكثر من يوم. اختر مواعيد ليوم واحد في كل عملية حجز.')
  } else if (resumed) {
    selectedByDate.value = JSON.parse(JSON.stringify(sess.selectionByDate || {}))
    players.value = perPerson.value ? Math.max(1, Math.min(maxPlayers.value, Number(sess.players) || 1)) : 1
    addonQty.value = { ...sess.addonQty }
    const firstDate = (oneGame && savedDays[0]) || sess.currentDate || Object.keys(selectedByDate.value).sort()[0]
    if (firstDate) date.value = firstDate
    if (active) startHoldTimer(Number(sess.expiresAt))
    selectionPending.value = true
    const held = await syncHolds()
    if (generation !== listingLoad) return
    selectionPending.value = false
    if (!held.ok && !held.stale) {
      date.value = held.date || date.value
      err.value = availabilityMessage(held)
    } else if (sess.recheck) {
      step.value = 'review'
    }
  }
  // Deep link from the WhatsApp booking bot (…?d=YYYY-MM-DD&t=HH:MM): jump to that day and
  // pre-select the slot. Skipped for host-select mode, when resuming THIS listing, and — most
  // importantly — when a live checkout exists on a DIFFERENT listing (auto-holding here would
  // release that cart's slots and overwrite the session).
  const preT = (!selectMode.value && !resumed && !(active && sess.listingId !== route.params.id))
    ? prefillTarget() : null
  if (preT) date.value = preT.d
  await loadDay()                                      // the single availability fetch for the resolved day
  if (generation !== listingLoad) return
  suppressDateWatch = false
  if (preT) {
    const slot = (slots.value || []).find(s => String(s.start_time).slice(0, 5) === preT.t && s.available)
    if (slot) await toggleSlot(slot, false)            // selects + places the hold
  }
  ensureMonthPrices(new Date(date.value + 'T00:00:00'))   // prefetch the current month's "from" prices
}
// Parse + validate the bot deep-link query into a { d, t } target, or null.
function prefillTarget() {
  const qd = String(route.query.d || ''), qt = String(route.query.t || '')
  if (!/^\d{4}-\d{2}-\d{2}$/.test(qd) || !qt) return null
  const dt = new Date(qd + 'T00:00:00')
  if (isNaN(dt.getTime()) || ymd(dt) !== qd) return null      // reject impossible dates (e.g. 2026-99-99)
  // Allow ~1 day of slack: the bot reckons "today" in the venue timezone, so a link opened on a
  // device ahead of that tz near midnight must still land instead of being silently dropped.
  const y = new Date(); y.setDate(y.getDate() - 1)
  if (qd < ymd(y)) return null
  return { d: qd, t: qt.slice(0, 5) }
}
// When scheduling a TOURNAMENT match, the other matches in the same draft aren't real
// bookings yet — so buildDaySlots (DB-only) can't know they've claimed a slot on this
// court/date. Grey those windows out here so the host can't put two games on one court
// at the same time. Returns the slots unchanged for the game/hangout flow (single pick).
function excludeSiblingDraftSlots(built) {
  if (route.query.host !== 'tournament' || !Array.isArray(hostDraft.games)) return built
  const myId = route.params.id, d = date.value
  const taken = hostDraft.games.filter(g =>
    g && g.slot && g.listing_id === myId && g.date === d &&
    !(g.round === hostDraft.matchRound && g.index === hostDraft.matchIndex)
  )
  if (!taken.length) return built
  return built.map(s => {
    const ss = toMinutes(s.start_time), se = endMinutes(s.end_time)
    // How many sibling matches already use a slot overlapping this one. A court can host
    // up to its capacity per slot, so only block once the siblings fill the remaining space.
    const used = taken.filter(g => ss < endMinutes(g.slot.end_time) && toMinutes(g.slot.start_time) < se).length
    if (!used) return s
    const spacesLeft = Math.max(0, (s.spacesLeft || 0) - used)
    const available = spacesLeft > 0 && !s.past
    return { ...s, spacesLeft, available, booked: !available && !s.past, siblingTaken: !available }
  })
}
async function loadDay() {
  if (!data.value) return
  const generation = listingLoad
  const listing = l.value
  const day = date.value
  loadingSlots.value = true
  const avail = await loadDayAvailability(listing, day)
  if (generation !== listingLoad || day !== date.value) return
  // Only AFTER the stale check: a slow reply for another listing or day must not
  // relabel the price of the one actually on screen.
  if (avail?.currency) serverCurrency.value = avail.currency
  daySched.value = dayScheduleInfo(listing, day, avail)
  slots.value = excludeSiblingDraftSlots(buildDaySlots(listing, day, avail, holdToken()))
  loadingSlots.value = false
}
onMounted(load)
function checkBrowserReturn(event) {
  if (event.persisted && checkoutSession.value?.paymentSessionId) window.location.reload()
}
onMounted(() => window.addEventListener('pageshow', checkBrowserReturn))
onBeforeUnmount(() => window.removeEventListener('pageshow', checkBrowserReturn))
// Switching between two listings REUSES this component (param-only route change), so clear
// the previous listing's selection + local hold UI before load() restores any session for the new one.
watch(() => route.params.id, () => {
  selectedByDate.value = {}; step.value = 1; selectionPending.value = false
  bookingOpen.value = false; lightbox.value = false; success.value = null
  payMethod.value = ''; paymentAttempted.value = false
  addonQty.value = {}; players.value = 1; err.value = ''; removePromo()
  slots.value = []; daySched.value = null
  monthPrices.value = {}; loadedMonths.clear()
  stopHoldTimer(); holdActive.value = false; holdExpiresAt.value = 0; holdExpiredMsg.value = false
  load()
})
watch(date, (nd, od) => {
  // The host picker has no holds. Customer holds are released only after confirmation.
  if (selectMode.value && od && nd !== od) selectedByDate.value = {}
  if (suppressDateWatch) return   // load() sets the date + loads the grid itself; don't double-fetch
  loadDay()
})

useSeo(() => {
  if (!data.value) return { path: route.path, noindex: !loading.value }
  const venue = loc.value?.name
  const price = Number(data.value.startPrice) || 0
  return {
    title: `${l.value.name}${venue ? ' · ' + venue : ''}`,
    description: `Book ${l.value.name}${venue ? ' at ' + venue : ''}${price ? ' from ' + cur.value + ' ' + price.toLocaleString() : ''} by the hour on Bookboll.`,
    image: heroPhoto.value,
    path: route.path,
    type: 'product',
    jsonLd: productLd({
      name: `${l.value.name}${venue ? ' — ' + venue : ''}`, description: l.value.description,
      image: heroPhoto.value, price: price || undefined, currency: cur.value,
      url: `https://bookboll.com${route.path}`,
    }),
  }
})

function availabilityMessage(result) {
  const when = result.date && result.start_time ? fmtDate(result.date) + ' · ' + fmtTime(result.start_time) + ' — ' : ''
  return when + (result.reason || 'Availability changed. Choose fewer slots or another time.')
}
async function goCheckout() {
  if (selectionPending.value || saving.value) return
  err.value = ''
  if (bookingUnavailable.value) { err.value = unavailableMessage; return }
  holdExpiredMsg.value = false
  if (oneGame && fullQuote.value.dates.length > 1) { err.value = 'Choose one booking date per checkout.'; return }
  if (!fullQuote.value.dates.length) { err.value = 'Please pick at least one time slot.'; return }
  if (selectMode.value) { step.value = 2; return }   // host-game flow doesn't book here
  // Mandatory: must have a Bookboll account before checking out.
  if (!isCustomer.value && !(await ensureSignedIn())) return
  if (isCustomer.value) guest.value = { name: customer.value.full_name || '', email: customer.value.email || '', phone: '' }
  // Signing in happens right above, so this is the first moment the account's
  // number is known. Only fill a field the shopper has left empty.
  if (!phone.value.trim()) phone.value = getPrefillPhone(selectedCountry.value?.id)
  // Slots are already held from selection; refresh/re-validate before showing checkout.
  saving.value = true
  const res = await syncHolds()
  saving.value = false
  if (res.stale) return
  if (!res.ok) {
    err.value = availabilityMessage(res)
    backToSelection(res.date)
    return
  }
  step.value = step.value === 'review' ? 2 : 'review'
  focusStage()
}
function backToSelection(day) {
  if (saving.value || selectionPending.value) return
  step.value = 1
  bookingOpen.value = true
  if (day && day !== date.value) date.value = day
  else loadDay()
  focusStage()
}
function backToReview() {
  if (saving.value || selectionPending.value) return
  step.value = 'review'
  focusStage()
}

function setDay(day, arr) {
  const next = { ...selectedByDate.value }
  if (arr.length) next[day] = arr
  else delete next[day]
  selectedByDate.value = next
}
// Day/night glyph per slot — 7:00 vs 19:00 at a glance (AM/PM trips people up).
const periodIcon = (t) => (dayPeriod(t) === 'day' ? Sun : Moon)

const selectionPending = ref(false)
// The API excludes this device's holds. Deduct the peak number of *other*
// reservations overlapping this window, including simultaneous copies.
function availableForTime(slot) {
  const start = toMinutes(slot.start_time)
  const end = toMinutes(slot.end_time)
  const finish = end > start ? end : end + 1440
  const changes = new Map()
  for (const pick of selected.value) {
    if (pick.start_time === slot.start_time) continue
    const from = toMinutes(pick.start_time)
    const until = toMinutes(pick.end_time)
    const enters = Math.max(start, from)
    const leaves = Math.min(finish, until > from ? until : until + 1440)
    if (enters >= leaves) continue
    changes.set(enters, (changes.get(enters) || 0) + slotCount(pick))
    changes.set(leaves, (changes.get(leaves) || 0) - slotCount(pick))
  }
  let used = 0, peak = 0
  for (const [, change] of [...changes].sort(([a], [b]) => a - b)) {
    used += change
    peak = Math.max(peak, used)
  }
  return Math.max(0, (slot.spacesLeft ?? 1) - peak)
}
function selectionUsesLastSpace(slot) {
  return !selectedSet.value.has(slot.start_time) && (slot.remaining ?? availableForTime(slot)) < 1
}
async function toggleSlot(s, userAction = true) {
  if (oneGame && !sameDaySlot(s)) return
  if ((!s.available && !selectedSet.value.has(s.start_time)) || saving.value || selectionPending.value || selectionUsesLastSpace(s)) return
  if (bookingUnavailable.value) { err.value = unavailableMessage; return }
  if (!selectMode.value && !selectedSet.value.has(s.start_time) && fullQuote.value.totalSlots >= MAX_ORDER_SLOTS) {
    err.value = `You can book up to ${MAX_ORDER_SLOTS} slots in one order.`
    return
  }
  selectionPending.value = true
  const generation = listingLoad, selectedDay = date.value
  const item = { kind: 'listing', id: l.value.id, currency: loc.value?.currency || serverCurrency.value }
  try {
    err.value = ''; holdExpiredMsg.value = false
    const cartBefore = fullQuote.value.total
    const arr = selected.value
    const i = arr.findIndex(x => x.start_time === s.start_time)
    if (i >= 0) {
      setDay(date.value, arr.filter((_, idx) => idx !== i))
      await syncHolds({ day: selectedDay, removed: [s] })
    } else {
      const changed = { start_time: s.start_time, end_time: s.end_time, price: s.price, slot_count: 1 }
      setDay(date.value, [...arr, changed])
      item.value = Math.max(0, fullQuote.value.total - cartBefore)
      const res = await syncHolds({ day: selectedDay, changed })
      if (generation !== listingLoad || res.stale) return
      if (!res.ok) {                  // someone just took it between render and tap
        setDay(selectedDay, arr)
        err.value = res.reason || 'That time was just taken — please choose another.'
        loadDay()
      } else if (userAction && !selectMode.value) {
        trackStorefrontEvent('AddToCart', item)
      }
    }
  } finally { if (generation === listingLoad) selectionPending.value = false }
}
async function stepSlot(s, delta) {
  if (selectMode.value || selectionPending.value || saving.value || bookingUnavailable.value) return
  const generation = listingLoad, day = date.value
  const before = selected.value
  const pick = before.find(item => item.start_time === s.start_time)
  if (!pick || !s.adjustable || slotCount(pick) !== s.count) return
  const count = s.count + delta
  if (count < 1 || (delta > 0 && count > s.limit)) return
  const cartBefore = fullQuote.value.total
  selectionPending.value = true
  err.value = ''
  const changed = { ...pick, slot_count: count }
  setDay(day, before.map(item => item === pick ? changed : item))
  try {
    const res = await syncHolds({ day, changed })
    if (generation !== listingLoad || res.stale) return
    if (!res.ok) {
      setDay(day, before)
      err.value = res.reason || 'Availability changed. Try fewer slots or choose another time.'
      loadDay()
    } else if (delta > 0) {
      trackStorefrontEvent('AddToCart', { kind: 'listing', id: l.value.id, currency: cur.value,
        value: Math.max(0, fullQuote.value.total - cartBefore) })
    }
  } finally { if (generation === listingLoad) selectionPending.value = false }
}
async function addExtension(o) {
  return toggleSlot({ ...o.slot, available: true })
}
function clearDay(day) { return removeBlock(day, { slots: selectedByDate.value[day] }) }
async function removeBlock(day, block) {
  if (saving.value || selectionPending.value) return
  const starts = new Set((block.slots || []).map(s => s.start_time))
  const rest = (selectedByDate.value[day] || []).filter(s => !starts.has(s.start_time))
  setDay(day, rest)
  if (!fullQuote.value.dates.length) step.value = 1   // nothing left to check out → back to selection
  selectionPending.value = true
  const generation = listingLoad
  try {
    const res = await syncHolds({ day, removed: block.slots })
    if (!res.ok && !res.stale) err.value = res.reason || 'Availability changed. Review your selected slots.'
  } finally { if (generation === listingLoad) selectionPending.value = false }
}
function removeAddon(a) { addonQty.value = { ...addonQty.value, [a.id]: 0 } }
function stepAddon(a, d) {
  const next = Math.max(0, Math.min(a.stock != null && a.stock > 0 ? a.stock : 99, (addonQty.value[a.id] || 0) + d))
  addonQty.value = { ...addonQty.value, [a.id]: next }
}
function openMaps() { if (data.value?.mapsUrl) { trackStorefrontEvent('FindLocation', { kind: 'venue' }); window.open(data.value.mapsUrl, '_blank', 'noopener') } }

// Reprice only when the sale changes. Credit is a payment method, never a discount.
function checkoutOptions() {
  return {
    listing: l.value, location: loc.value, selectionByDate: selectedByDate.value,
    addons: selectedAddons.value, players: players.value, surface: surface.value,
    payment: { method: payMethod.value, promocode: promo.value?.code?.code || null,
      rewards: rewardSelection.value, provider_reward: providerSelection.value?.proof },
  }
}
watch(() => step.value === 2 && !success.value && !selectMode.value && paymentSelected.value && isCustomer.value
  ? JSON.stringify([taxRetry.value, l.value.id, selectedByDate.value, selectedAddons.value, players.value, surface.value, checkoutOptions().payment]) : '',
  (key, _, cleanup) => {
    bookingTerms.value = null
    tax.value = null
    taxBusy.value = !!key
    taxError.value = ''
    if (!key) return
    let current = true
    const timer = setTimeout(async () => {
      try {
        const result = await quoteBookingTax(checkoutOptions())
        if (!current) return
        bookingTerms.value = result.booking_terms || null
        tax.value = result.tax || null
        taxError.value = result.error || ''
      } catch {
        if (current) taxError.value = 'Could not check the total.'
      } finally {
        if (current) taxBusy.value = false
      }
    }, 180)
    cleanup(() => { current = false; clearTimeout(timer) })
  }, { immediate: true })

async function confirm() {
  if (saving.value || selectionPending.value || taxBusy.value || taxError.value) return
  err.value = ''
  if (!requirePaymentMethod()) return
  if (rewardSelection.value && !rewardsControl.value?.validate()) { err.value = 'Review your refreshed points discount before confirming.'; return }
  if (oneGame && fullQuote.value.dates.length > 1) { err.value = 'Choose one booking date per checkout.'; return }
  if (!fullQuote.value.dates.length) { err.value = 'Please pick at least one time slot.'; return }
  if (phoneErr.value) {
    phoneTouched.value = true
    err.value = phoneErr.value
    document.querySelector('.ld-phone .pin-num')?.focus()
    return
  }
  saving.value = true
  // A Bookboll account is mandatory: openCheckout() gates step 2 behind
  // ensureSignedIn(), so reaching here signed out means the session expired
  // mid-checkout. The booking API needs a Sanctum token, so stop and re-gate
  // rather than trying to create an identity here.
  if (!isCustomer.value) {
    saving.value = false
    if (!(await ensureSignedIn())) { err.value = 'Please sign in to complete your booking.'; return }
    saving.value = true
  }
  const base = customer.value
  if (!base) { err.value = 'Please sign in to complete your booking.'; saving.value = false; return }
  let cust = base
  cust = { ...cust, phone: phone.value.trim() }   // book with the entered number (validated above)
  // The promo CODE (not the client-side discount) goes to the server — Laravel
  // re-validates it and applies the discount itself, so the charged amount always
  // matches what it computed, and usage_count is incremented there.
  const options = checkoutOptions()
  const generation = listingLoad
  let res
  try {
    res = await createCustomerBookingsMulti({ ...options, customer: cust,
      payment: { ...options.payment, tax_fingerprint: tax.value?.fingerprint, use_booking_credit: useBookingCredit.value,
        booking_credit_quote_id: bookingCreditQuote.value },
      siteCashEnabled: !!data.value?.paymentOptions?.site_cash_enabled,
      requestId: async payload => {
        const attempt = await identifyAttempt(cust.id, payload, checkoutSession.value?.attempt)
        if (generation !== listingLoad) throw new Error('Listing changed')
        writeCheckoutSession(holdExpiresAt.value, { attempt })
        return attempt.id
      },
      onRedirect: paymentSessionId => {
        stopHoldTimer()
        writeCheckoutSession(holdExpiresAt.value, { paymentSessionId, recoverUntil: Date.now() + 86400000 })
      },
    })
  } catch {
    res = { error: 'Could not verify the booking. Check your bookings before trying again.' }
  }
  if (generation !== listingLoad) return
  if (res.redirect) {
    if (res.verify) router.replace({ path: '/thank-you', query: { checkout_session: res.verify } })
    return
  }
  saving.value = false
  if (res.error || !res.bookings?.length) {
    err.value = res.error || 'Check your bookings before trying again.'
    taxRetry.value++
    loadDay()
    return
  }
  stopHoldTimer(); holdActive.value = false; holdExpiresAt.value = 0   // booked → holds released server-side
  clearCheckoutSession()   // checkout complete → dismiss the resume card
  saveCustomerPhone(selectedCountry.value?.id, phone.value)   // remember for this country
  // Points are credited by Laravel on confirmation (the country/global rewards policy) — nothing
  // to award from here. Refresh the cached balance so Rewards reflects the booking.
  clearCustomerLoyaltyCache()
  success.value = { bookingIds: res.bookings }
  const { d, t, ...existing } = route.query
  router.replace({ query: { ...existing, confirmed_booking: res.bookings[0] } })
  window.scrollTo({ top: 0 })
  promo.value = null; promoInput.value = ''
  selectedByDate.value = {}
}
function bookAnother() {
  const { confirmed_booking, ...query } = route.query
  router.replace({ query })
  success.value = null
  addonQty.value = {}
  players.value = 1
  step.value = 1
  loadDay()
}

// Leaving the page no longer releases the hold — the resumable checkout session (bookingSession.js)
// keeps it alive across navigation/refresh and owns its release (resume card Close, expiry, or
// successful booking). We only tear down this page's local timer + realtime subscription here.
onBeforeUnmount(() => { listingLoad++; stopHoldTimer(); teardownRealtime() })
onBeforeRouteLeave(() => { stopHoldTimer(); teardownRealtime() })
</script>

<template>
  <div>
    <button v-if="selectMode" type="button" class="cback cback-btn" @click="cancelSelect"><ArrowLeft :size="16" /> Back to venues</button>
    <BrowseBreadcrumb v-else :venue="loc" :current="l?.name || ''" />
    <div v-if="loading" class="cmsg">Loading…</div>
    <div v-else-if="!data" class="cmsg">Listing not found. <router-link to="/facilities">Browse all listings</router-link></div>

    <div v-else class="ld" :class="{ 'ld-checkout': !success && step === 2 && !selectMode,
      'ld-intro': !success && step === 1 && !selectMode && !bookingOpen,
      'ld-booking': !success && step === 1 && (selectMode || bookingOpen) }">
      <header v-if="!success && ((!bookingOpen && step === 1) || selectMode)" class="listing-heading">
        <span v-if="l.sport_category" class="ld-tag">{{ l.sport_category }}</span>
        <h1>{{ l.name }}</h1>
        <RewardHint v-if="!selectMode" :subject="l.id" kind="bookings" detail />
        <router-link v-if="loc" class="listing-venue-link" :to="{ path: facilityPath(loc.id, loc.name), query: { from: browseReturnPath(route.query.from) } }"><MapPin :size="16" /><span>{{ loc.name }}</span><ArrowRight :size="15" /></router-link>
      </header>

      <BookingConfirmation v-if="success" :booking-ids="success.bookingIds" :listing-id="l.id" @book-more="bookAnother" />

      <template v-else>
        <!-- Host select-mode banner -->
        <div v-if="selectMode" class="ld-selbar">
          <div class="ld-selbar-msg"><Trophy :size="16" /> <span><b>Choose your game time</b><small>Select a date and available slots below.</small></span></div>
          <button type="button" class="ld-selbar-cancel" @click="cancelSelect"><ArrowLeft :size="15" /> Back to venues</button>
        </div>

        <CheckoutHeader v-else-if="bookingOpen || step !== 1" :stage="stage" :count="fullQuote.totalBookings"
          :listing="l.name" :venue="loc?.name" :busy="saving || selectionPending"
          :payment="step === 2 && paymentSelected ? (payMethod === 'deposit' ? 'Deposit selected' : PAY_LABEL[payMethod]) : ''"
          @back="$event === 0 ? backToSelection() : backToReview()" />

        <!-- A hold just expired while the customer was idle -->
        <div v-if="!selectMode && step === 1 && holdExpiredMsg" class="ld-hold-expired">
          <Clock :size="15" /> Your held time slots were released. Please pick your times again.
        </div>

        <!-- Live hold countdown is now shown by the global floating <CheckoutResumeCard>
             (compact timer on this page; full resume card elsewhere). -->

        <!-- ===== STEP 1 — choose date & time (also the host's select-mode screen) ===== -->
        <div v-if="selectMode || step === 1" class="ld-grid"
          :class="{ 'ld-grid-hasbar': (!selectMode && fullQuote.dates.length) || (selectMode && selected.length) }">
          <div class="ld-main">
            <div class="listing-gallery">
      <div class="ld-hero" :class="{ 'has-photo': heroPhoto }" :style="heroPhoto ? { backgroundImage: `url(${heroPhoto})` } : {}"
        :role="heroPhoto ? 'button' : undefined" :aria-label="heroPhoto ? 'View photos full screen' : undefined"
        :tabindex="heroPhoto ? 0 : undefined" @keydown.enter="heroPhoto && (lightbox = true)" @keydown.space.prevent="heroPhoto && (lightbox = true)"
        @click="heroPhoto && (lightbox = true)">
        <div v-if="!heroPhoto" class="ld-hero-fallback"><Building2 :size="52" /></div>
        <span v-if="heroPhoto" class="ld-hero-expand"><Expand :size="15" /> View photos</span>
      </div>
      <!-- Thumbnail strip (only when there are multiple photos) -->
      <div v-if="gallery.length > 1" class="ld-thumbs">
        <button v-for="(p, i) in gallery" :key="i" type="button" class="ld-thumb"
          :class="{ on: i === activePhoto }" :style="{ backgroundImage: `url(${p})` }"
          @click="activePhoto = i" :aria-label="`Photo ${i + 1}`"></button>
      </div>

            </div>
            <div class="listing-facts">
              <button v-if="(bookingOpen || selectMode) && data.mapsUrl" type="button" class="booking-directions" @click="openMaps"><Navigation :size="15" /> Get directions</button>
              <span><Clock :size="19" /><strong>{{ durationLabel(slotMins) }}</strong> per slot</span>
            </div>
            <section v-if="l.description" class="listing-about"><h2>About this listing</h2><ExpandableDescription :text="l.description" id="listing-description" /></section>

            <section v-if="!selectMode && !bookingOpen" class="listing-book-card" aria-label="Book this listing">
              <div class="listing-book-copy"><h2>Ready to book?</h2><p>Choose a date and time to check availability.</p></div>
              <div class="listing-book-action">
                <div class="listing-book-price"><span>From</span> <strong>{{ cur }} {{ Number(data.startPrice || 0).toLocaleString() }}</strong><small>per {{ durationLabel(slotMins) }}</small></div>
                <button type="button" class="ld-book-btn" @click="openBooking">Book Now <ArrowRight :size="17" /></button>
              </div>
            </section>
            <section v-if="loc && !bookingOpen && !selectMode" class="booking-venue" aria-label="Venue and directions">
              <h3>Your venue</h3>
              <router-link :to="{ path: facilityPath(loc.id, loc.name), query: { from: browseReturnPath(route.query.from) } }" class="booking-venue-name">{{ loc.name }} <ArrowRight :size="15" /></router-link>
              <p v-if="loc.address">{{ loc.address }}</p>
              <button v-if="data.mapsUrl" type="button" class="booking-directions" @click="openMaps"><Navigation :size="15" /> Get directions</button>
            </section>

            <button v-if="!selectMode && bookingOpen" type="button" class="ld-backdetails" @click="bookingOpen = false">
              <ArrowLeft :size="14" /> Listing details
            </button>
            <section v-if="selectMode || bookingOpen" class="listing-availability" aria-label="Choose a date and time">
            <h2 ref="bookingHeading" tabindex="-1" class="ld-h2">{{ selectMode ? 'Choose a date & time' : 'Booking date' }}</h2>
            <p v-if="selectMode" class="listing-availability-help">Pick a date, then select one or more available times.</p>
            <p v-else-if="oneGame" class="listing-availability-help">{{ t('All times and courts in this checkout form one game. Book a different date or game separately.', 'تشمل المباراة كل المواعيد والملاعب في هذا الحجز. احجز كل يوم أو مباراة أخرى بشكل منفصل.') }}</p>
            <dialog v-if="oneGame" ref="changeDayDialog" class="change-day" aria-labelledby="change-day-title" :dir="arabic?'rtl':'ltr'" @cancel="selectionPending && $event.preventDefault()">
              <div class="day-choice"><Calendar :size="20"/>{{ dayName(date) }}<ArrowRight :size="16"/>{{ proposedDay && dayName(proposedDay) }}</div>
              <h3 id="change-day-title">{{ t('Change booking date?', 'تغيير تاريخ الحجز؟') }}</h3>
              <p>{{ t('Changing the date releases all your selected times. To keep them, finish this booking first.', 'تغيير التاريخ يلغي اختيارك لكل المواعيد. للاحتفاظ بها، أكمل هذا الحجز أولاً.') }}</p>
              <div class="day-buttons">
                <button type="button" autofocus :disabled="selectionPending" @click="changeDayDialog.close()">{{ t('Keep my times','الاحتفاظ بالمواعيد') }}</button>
                <button type="button" :disabled="selectionPending" @click="changeDay">{{ t('Change date','تغيير التاريخ') }}</button>
              </div>
            </dialog>
            <DateField :model-value="date" @update:model-value="chooseDay" :price-for="priceForDate" :currency="cur" @month="onCalMonth" />

            <div class="ld-time-label">
              {{ selectMode ? `Pick the time(s) to book for your ${selectKind}` : 'Available times' }} <span class="ld-h2-sub">· {{ dateLabel }}</span>
              <span v-if="canExtend && !selectMode" class="ld-ext-hint"><Sparkles :size="13" /> First adjacent slot discounted</span>
            </div>
            <div v-if="selectMode" class="ld-select-hint"><Info :size="13" /> Pick one or more times on this day — your {{ selectKind }}'s length is set by what you book (same day only).</div>
            <p v-if="!loadingSlots && hasMultipleSlots" class="ld-count-hint">Select a time, then use + to book more slots at that same time.</p>
            <p v-if="err" class="ld-err" role="alert">{{ err }}</p>
            <div v-if="loadingSlots" class="ld-slots-msg"><Loader :size="16" class="ld-spin" /> Loading times…</div>
            <div v-else-if="daySched?.closed" class="ld-slots-msg ld-closed-msg">
              <!-- A calendar that is not out yet gets the server's own sentence;
                   only a genuinely closed day reads as closed. -->
              <template v-if="daySched.notice">{{ daySched.notice }}</template>
              <template v-else>Closed on this date<template v-if="daySched.name && daySched.name !== 'Closed'"> — {{ daySched.name }}</template>. Pick another day above.</template>
            </div>
            <div v-else-if="!visibleSlots.length" class="ld-slots-msg">No open times left for this date — pick another day above.</div>
            <!-- Normal booking AND host select (game/hangout/tournament match): free multi-slot picking -->
            <div v-else-if="daySched?.special" class="ld-special-note">
              <Info :size="13" /> Special hours on this date<template v-if="daySched.name && daySched.name !== 'Special schedule'"> — {{ daySched.name }}</template>
            </div>
            <div v-if="!loadingSlots && !daySched?.closed && visibleSlots.length" class="ld-slots">
              <div v-for="s in visibleSlots" :key="s.start_time" class="ld-slot-option" :class="{ adjustable: s.adjustable }">
                <button type="button" class="ld-slot"
                  :class="[{ on: selectedSet.has(s.start_time), taken: (!s.available && !s.count) || selectionUsesLastSpace(s) }, s.available ? tierClass(s) : '']"
                  :disabled="(!s.available && !s.count) || saving || selectionUsesLastSpace(s)" :aria-disabled="selectionPending || undefined" :aria-pressed="selectedSet.has(s.start_time)" @click="toggleSlot(s)">
                  <span class="ld-slot-heading"><span class="ld-slot-time"><component :is="periodIcon(s.start_time)" :size="14" class="ld-slot-sun" :class="`p-${dayPeriod(s.start_time)}`" />{{ fmtTime(s.start_time) }}</span><span class="ld-slot-choice" aria-hidden="true"><Check v-if="selectedSet.has(s.start_time)" :size="13" /></span></span>
                  <span class="ld-slot-endt">to {{ fmtTime(s.end_time) }}<template v-if="s.overnight"> · Next day</template></span>
                  <span v-if="selectionUsesLastSpace(s) && s.available" class="ld-slot-x">Overlaps your selection</span>
                  <template v-else-if="s.available">
                    <small v-if="s.last_minute_discount_pct" class="ld-last-minute">{{ s.last_minute_discount_pct }}% last-minute offer</small>
                    <template v-if="s.count > 1 || s.playersPerSlot">
                      <span class="ld-slot-price"><bdi data-no-translate>{{ cur }} {{ s.total.toLocaleString() }}</bdi></span>
                      <template v-if="s.count > 1">
                        <span v-for="[rate, n] in s.rates" :key="rate" class="ld-slot-rate"><bdi data-no-translate dir="ltr">{{ n }} × {{ cur }} {{ rate.toLocaleString() }}</bdi></span>
                      </template>
                      <span v-if="s.playersPerSlot" class="ld-slot-rate">{{ s.playersPerSlot }} players per slot</span>
                    </template>
                    <span v-else class="ld-slot-price" :class="{ disc: !selectMode && isDisc(s) }">{{ cur }} {{ Number(selectMode ? s.price : priceFor(s)).toLocaleString() }}<s v-if="s.last_minute_discount_pct || (!selectMode && isDisc(s))" class="ld-slot-was">{{ Number(s.original_price || s.price).toLocaleString() }}</s></span>
                    <span class="ld-slot-meta">
                      <span v-if="!selectMode && isDisc(s)" class="ld-slot-discount">↓ Extension</span>
                      <span v-if="s.adjustable && s.count >= s.limit" class="ld-slot-left">{{ s.limitReason || 'Limit reached' }}</span>
                      <template v-else><span v-if="showSpacesLeft && s.capacity > 1" class="ld-slot-left">{{ s.remaining }} left</span></template>
                    </span>
                  </template>
                  <span v-else class="ld-slot-x">{{ s.siblingTaken ? 'In this event' : (s.past ? 'Passed' : (s.capacity > 1 ? 'Full' : 'Booked')) }}</span>
                </button>
                <div v-if="s.adjustable" class="ld-slot-count" role="group" :aria-label="`Slots at ${fmtTime(s.start_time)}`">
                  <span>Slots at this time</span>
                  <div class="ld-count-controls">
                    <button type="button" :aria-label="`Decrease slots at ${fmtTime(s.start_time)}`"
                      :disabled="s.count <= 1 || saving" :aria-disabled="selectionPending || undefined" @click="stepSlot(s, -1)"><Minus :size="17" /></button>
                    <output aria-live="polite" aria-atomic="true"><bdi>{{ s.count }}</bdi><span class="ld-count-sr"> slots at {{ fmtTime(s.start_time) }}, {{ cur }} {{ s.total.toLocaleString() }}</span></output>
                    <button type="button" :aria-label="`Increase slots at ${fmtTime(s.start_time)}`"
                      :disabled="s.count >= s.limit || saving" :aria-disabled="selectionPending || undefined" @click="stepSlot(s, 1)"><Plus :size="17" /></button>
                  </div>
                </div>
              </div>
            </div>

            <div v-for="gone in selected.filter(item => !loadingSlots && !visibleSlots.some(s => s.start_time === item.start_time))"
              :key="gone.start_time" class="ld-err">
              {{ fmtTime(gone.start_time) }} is no longer listed.
              <button type="button" class="checkout-edit" :disabled="selectionPending || saving" @click="removeBlock(date, { slots: [gone] })">Remove time</button>
            </div>
            <!-- Booking extras (offers / players / add-ons) — not shown when a host is just picking a court -->
            <template v-if="!selectMode">
            <!-- Extension offers (one per contiguous run) -->
            <button v-for="(o, i) in offers" :key="'o'+i" type="button" class="ld-offer" :disabled="selectionPending" @click="addExtension(o)">
              <div class="ld-offer-ico"><Sparkles :size="20" /></div>
              <div class="ld-offer-txt">
                <div class="ld-offer-title">Make it longer<span v-if="o.savePct > 0"> &amp; save {{ o.savePct }}%</span></div>
                <div class="ld-offer-sub">Add {{ fmtTime(o.slot.start_time) }}–{{ fmtTime(o.slot.end_time) }} for <b>{{ cur }} {{ Number(o.extPrice).toLocaleString() }}</b><s v-if="o.savings > 0"> {{ cur }} {{ Number(o.fullPrice).toLocaleString() }}</s></div>
              </div>
              <span class="ld-offer-add"><Plus :size="16" /> Add</span>
            </button>

            <template v-if="perPerson && maxPlayers > 1">
              <h2 class="ld-h2">{{ hasMultipleSlots ? 'How many players per slot?' : 'How many players?' }}</h2>
              <div class="ld-stepper">
                <button @click="players = Math.max(1, players - 1)" :disabled="players <= 1"><Minus :size="16" /></button>
                <span>{{ players }} <span class="ld-step-note">· priced per player (max {{ maxPlayers }})</span></span>
                <button @click="players = Math.min(maxPlayers, players + 1)" :disabled="players >= maxPlayers"><Plus :size="16" /></button>
              </div>
            </template>

            <template v-for="g in (data.addons.length ? [{kind:'product',items:data.addons.filter(a=>a.kind==='product')},{kind:'service',items:data.addons.filter(a=>a.kind==='service')},{kind:'rental',items:data.addons.filter(a=>a.kind==='rental')}].filter(x=>x.items.length) : [])" :key="g.kind">
              <h2 class="ld-h2">{{ {product:'Products',service:'Services',rental:'Rentals'}[g.kind] }}</h2>
              <div class="ld-addons">
                <div v-for="a in g.items" :key="a.id" class="ld-addon">
                  <div class="ld-addon-info">
                    <div class="ld-addon-name">{{ a.name }}</div>
                    <div class="ld-addon-price">{{ cur }} {{ Number(a.price || 0).toLocaleString() }} <span class="ld-addon-unit">each</span><span v-if="a.description"> · {{ a.description }}</span></div>
                  </div>
                  <div class="ld-stepper sm">
                    <button @click="stepAddon(a, -1)" :disabled="!(addonQty[a.id] > 0)"><Minus :size="14" /></button>
                    <span>{{ addonQty[a.id] || 0 }}</span>
                    <button @click="stepAddon(a, 1)"><Plus :size="14" /></button>
                  </div>
                </div>
              </div>
            </template>
            </template>

            </section>

            <!-- Mobile intro: one calm CTA — details above, slot picker on tap -->
            <div v-if="!selectMode && !bookingOpen" class="ld-booknow">
              <div class="ld-bn-price"><span>from</span> {{ cur }} {{ Number(data.startPrice || 0).toLocaleString() }} <em>/ {{ durationLabel(slotMins) }}</em></div>
              <button type="button" class="ld-book-btn ld-bn-btn" @click="openBooking">Book Now <ArrowRight :size="17" /></button>
            </div>
          </div>

          <!-- sidebar: host select (pick & use) OR normal running cart + continue -->
          <aside class="ld-side" :class="{ 'empty-cart': bookingOpen && !selectMode && !fullQuote.dates.length }">
            <h2 class="booking-card-title">{{ selectMode ? 'Your event booking' : bookingOpen ? 'Your selection' : 'Book this listing' }}</h2>
            <template v-if="selectMode">
              <template v-if="selected.length">
                <div class="ld-sum-h">Your {{ selectKind }} time</div>
                <div class="ld-side-sel">
                  <div class="ld-sel-day">
                    <div class="ld-sel-row"><Calendar :size="14" /> {{ fmtDate(date) }}</div>
                    <div v-for="(b, i) in dayQuote.blocks" :key="i" class="ld-sel-block">
                      <span><Clock :size="13" /> {{ fmtTime(b.start) }}–{{ fmtTime(b.end) }}<span v-if="b.slots.length > 1" class="ld-sel-ext"> ({{ b.slots.length }} slots)</span></span>
                      <span class="ld-sel-bprice">{{ cur }} {{ Number(b.total).toLocaleString() }}</span>
                    </div>
                  </div>
                </div>
                <div class="ld-side-action ld-side-action-sm"><button type="button" class="ld-book-btn" @click="useForGame">Use this venue &amp; time <ArrowRight :size="17" /></button></div>
              </template>
              <button v-else type="button" class="ld-side-hint ld-slot-jump" @click="openBooking(true)"><MousePointerClick :size="17" /> Choose a date &amp; time <ArrowDown :size="16" /></button>
            </template>

            <template v-else>
            <div v-if="!fullQuote.dates.length" class="ld-side-price">
              <span class="ld-sp-from">from</span> {{ cur }} {{ Number(data.startPrice || 0).toLocaleString() }}
              <span class="ld-sp-per">/ {{ durationLabel(slotMins) }}</span>
            </div>

            <div v-if="fullQuote.dates.length" class="ld-side-sel">
              <div v-for="day in fullQuote.perDay" :key="day.date" class="ld-sel-day">
                <div class="ld-sel-row"><Calendar :size="14" /> {{ fmtDate(day.date) }}<button type="button" class="ld-sel-clear" :disabled="selectionPending || saving" :aria-label="`Remove all slots on ${fmtDate(day.date)}`" @click="clearDay(day.date)"><X :size="13" /></button></div>
                <div v-for="(b, i) in day.blocks" :key="i" class="ld-sel-block">
                  <span><Clock :size="13" /> {{ fmtTime(b.start) }}–{{ fmtTime(b.end) }}<strong v-if="b.count > 1" dir="ltr">× {{ b.count }}</strong><span v-else-if="b.slots.length > 1" class="ld-sel-ext"> ({{ b.slots.length }} slots)</span></span>
                  <span class="ld-sel-bprice">{{ cur }} {{ Number(b.total).toLocaleString() }}</span>
                </div>
              </div>
            </div>
            <div v-else-if="bookingOpen" class="empty-hint"><CalendarCheck :size="28" /><p>Select a time to start. Each slot gets its own booking reference.</p></div>
            <template v-else><p class="booking-card-help">Choose your date and time to see the total price.</p><button type="button" class="ld-book-btn booking-jump" @click="openBooking">Check availability <ArrowRight :size="17" /></button></template>

            <div v-if="bookingUnavailable" class="ld-err">{{ unavailableMessage }}</div>
            <div v-if="fullQuote.dates.length" class="ld-side-action">
            <div class="ld-breakdown">
              <div v-if="holdActive" class="ld-bar-timer" :class="{ urgent: holdRemaining <= 180 }"><Clock :size="13" /> {{ holdMMSS }} held</div>
              <div class="ld-bk-row"><span>{{ fullQuote.totalSlots }} slot{{ fullQuote.totalSlots > 1 ? 's' : '' }}<span v-if="fullQuote.dates.length > 1"> · {{ fullQuote.dates.length }} days</span></span><span>{{ cur }} {{ Number(fullQuote.slotsTotal).toLocaleString() }}</span></div>
              <div v-if="fullQuote.savings > 0" class="ld-bk-row ld-bk-save"><span>Extension savings</span><span>− {{ cur }} {{ Number(fullQuote.savings).toLocaleString() }}</span></div>
              <div v-if="fullQuote.addonsTotal > 0" class="ld-bk-row"><span>Add-ons</span><span>{{ cur }} {{ Number(fullQuote.addonsTotal).toLocaleString() }}</span></div>
              <div class="ld-bk-row ld-bk-total"><span>Total</span><strong>{{ cur }} {{ Number(fullQuote.total).toLocaleString() }}</strong></div>
            </div>

            <button type="button" class="ld-book-btn" :disabled="bookingUnavailable || selectionPending || saving" @click="goCheckout">{{ saving ? 'Checking…' : 'Review times' }} <ArrowRight :size="17" /></button>
            </div>
            </template>
          </aside>
        </div>

        <OrderReview v-else-if="step === 'review'" :quote="fullQuote" :currency="cur" :time-zone="loc?.timezone"
          :busy="saving || selectionPending" :remaining="holdActive ? holdMMSS : ''"
          @edit="backToSelection" @continue="goCheckout" />

        <!-- Payment uses the same quote as review. -->
        <div v-else class="ld-grid checkout-grid">
          <div class="ld-main">
            <section class="checkout-section" aria-labelledby="checkout-summary-title">
            <div class="checkout-section-head"><h2 id="checkout-summary-title" class="ld-h2"><CalendarCheck :size="19" /> Your booking</h2><button type="button" class="checkout-edit" @click="backToSelection()">Edit date &amp; time</button></div>
            <p v-if="fullQuote.playersPerSlot > 1" class="ld-count-hint">{{ fullQuote.playersPerSlot }} players per slot</p>
            <div class="ld-cart">
              <div v-for="day in fullQuote.perDay" :key="day.date" class="ld-cart-day">
                <div class="ld-cart-dayhead"><Calendar :size="15" /> {{ fmtDate(day.date) }}</div>
                <div v-for="b in day.blocks" :key="b.start" class="ld-cart-row">
                  <span class="ld-cart-l"><Clock :size="14" /> {{ fmtTime(b.start) }}–{{ fmtTime(b.end) }}<strong v-if="b.count > 1" dir="ltr">× {{ b.count }}</strong><span v-else-if="b.slots.length > 1" class="ld-sel-ext"> · {{ b.slots.length }} slots</span></span>
                  <span class="ld-cart-r">
                    <span class="ld-cart-p">{{ cur }} {{ Number(b.total).toLocaleString() }}</span>
                    <button type="button" class="ld-cart-x" :disabled="selectionPending || saving" @click="removeBlock(day.date, b)" :aria-label="`Remove ${fmtDate(day.date)}, ${fmtTime(b.start)} to ${fmtTime(b.end)}`" title="Remove this time"><X :size="15" /></button>
                  </span>
                </div>
              </div>
              <div v-for="a in fullQuote.pricedAddons" :key="a.id" class="ld-cart-row ld-cart-addon">
                <span class="ld-cart-l"><Plus :size="13" /> {{ a.qty }} × {{ a.name }}</span>
                <span class="ld-cart-r">
                  <span class="ld-cart-p">{{ cur }} {{ Number(a.amount).toLocaleString() }}</span>
                  <button type="button" class="ld-cart-x" @click="removeAddon(a)" :aria-label="`Remove ${a.name}`" title="Remove add-on"><X :size="14" /></button>
                </span>
              </div>
            </div>

            </section>
            <section class="checkout-section" aria-labelledby="checkout-details-title">
            <div class="checkout-section-head"><h2 id="checkout-details-title" class="ld-h2"><User :size="19" /> Contact details</h2></div>
            <div class="checkout-contact">
            <div v-if="isCustomer" class="ld-who">
              <div class="ld-who-ava">{{ (customer.full_name || customer.email || '?').slice(0,1).toUpperCase() }}</div>
              <div class="ld-who-info">
                <div class="ld-who-name">{{ customer.full_name || 'Signed in' }}</div>
                <div class="ld-who-mail">{{ customer.email }}</div>
              </div>
            </div>
            <div class="checkout-phone"><label for="checkout-phone-number">Mobile number</label>
            <PhoneInput input-id="checkout-phone-number" :described-by="showPhoneErr ? 'checkout-phone-error' : 'checkout-phone-hint'" v-model="phone" :default-iso="selectedCountry?.iso_code" placeholder="Phone number"
                        class="ld-phone" :invalid="showPhoneErr" @blur="phoneTouched = true" />
            <p v-if="showPhoneErr" id="checkout-phone-error" class="ld-phone-err" role="alert">{{ phoneErr }}</p>
            <p v-else id="checkout-phone-hint" class="checkout-help">So the venue can reach you about your booking.</p>
            </div></div></section>

            <section class="checkout-section checkout-payment" aria-labelledby="payment-method-title">
            <div class="checkout-section-head"><h2 id="payment-method-title" class="ld-h2"><ShieldCheck :size="19" /> How would you like to pay?</h2></div>
            <fieldset ref="paymentMethods" class="ld-pay" :class="{ 'ld-pay-invalid': paymentError }" aria-labelledby="payment-method-title" :aria-describedby="paymentError ? 'payment-method-error' : plan.methods.length > 1 ? 'payment-method-help' : undefined" :aria-invalid="!!paymentError">
              <p v-if="plan.methods.length > 1" id="payment-method-help" class="ld-pay-help">Select an option to review what’s due now and on arrival.</p>
              <div v-if="plan.methods.length > 1" class="ld-pay-methods wrap">
                <label v-for="m in plan.methods" :key="m" class="ld-pay-opt" :class="{ on: payMethod === m }"><input v-model="payMethod" type="radio" name="listing-payment-method" :value="m" :disabled="saving" required /><span class="checkout-pay-copy"><strong>{{ PAY_LABEL[m] }}</strong><span>{{ PAY_NOTE[m] }}</span></span></label>
              </div>
              <p v-if="paymentError" id="payment-method-error" class="ld-payment-error" role="alert">{{ paymentError }}</p>
              <div v-if="paymentSelected" class="ld-pay-desc"><ShieldCheck :size="16" /> <span>{{ PAY_DESC[payMethod] }}</span></div>
            </fieldset>
            </section>
          </div>

          <!-- sidebar: order total + payment plan + confirm -->
          <aside v-if="selectMode || !bookingOpen || fullQuote.dates.length" class="ld-side checkout-total">
            <h2 class="checkout-total-title">Booking total</h2>
            <div v-if="holdActive" class="payment-timer"><Clock :size="15"/> Held for {{ holdMMSS }}</div>
            <div class="ld-breakdown">
              <div class="ld-bk-row"><span>{{ fullQuote.totalSlots }} slot{{ fullQuote.totalSlots > 1 ? 's' : '' }}<span v-if="hoursLabel"> · {{ hoursLabel }}</span><span v-if="fullQuote.dates.length > 1"> · {{ fullQuote.dates.length }} days</span></span><span>{{ cur }} {{ Number(fullQuote.slotsTotal).toLocaleString() }}</span></div>
              <div v-if="fullQuote.savings > 0" class="ld-bk-row ld-bk-save"><span>Extension savings</span><span>− {{ cur }} {{ Number(fullQuote.savings).toLocaleString() }}</span></div>
              <div v-if="fullQuote.addonsTotal > 0" class="ld-bk-row"><span>Add-ons</span><span>{{ cur }} {{ Number(fullQuote.addonsTotal).toLocaleString() }}</span></div>
              <div v-if="promoDiscount > 0" class="ld-bk-row ld-bk-save"><span>Promo {{ promo.code.code }}</span><span>− {{ cur }} {{ Number(promoDiscount).toLocaleString() }}</span></div>
              <div v-if="rewardAmount" class="ld-bk-row ld-bk-save"><span>Rewards points</span><span>− {{ cur }} {{ rewardAmount.toLocaleString() }}</span></div>
              <CheckoutTax :tax="tax" :currency="cur" />
              <div v-if="taxBusy" role="status" class="ld-bk-row">Checking total…</div>
              <div v-else-if="taxError" role="alert" class="ld-err">{{ taxError }} <button type="button" @click="taxRetry++">Retry</button></div>
              <div v-else class="ld-bk-row ld-bk-total"><span>Total</span><strong>{{ cur }} {{ Number(customerTotal).toLocaleString() }}</strong></div>
            </div>

            <!-- Promo code -->
            <div class="ld-promo">
              <div v-if="promoDiscount > 0" class="ld-promo-on">
                <span class="ld-promo-tag"><Tag :size="13" /> {{ promo.code.code }} applied</span>
                <button type="button" class="ld-promo-x" @click="removePromo">Remove</button>
              </div>
              <small v-if="promoDiscount > 0 && promo.fundingName" class="ld-offer-source">Offer from {{ promo.fundingName }}</small>
              <div v-else class="ld-promo-form">
                <input aria-label="Promo code" v-model="promoInput" type="text" class="ld-promo-input" placeholder="Promo code"
                  @keyup.enter="applyPromo" :disabled="promoBusy" />
                <button type="button" class="ld-promo-btn" :disabled="promoBusy || !promoInput.trim()" @click="applyPromo">{{ promoBusy ? '…' : 'Apply' }}</button>
              </div>
              <div v-if="promoError" class="ld-promo-err">{{ promoError }}</div>
            </div>

            <ProviderPoints v-if="['online','deposit'].includes(payMethod)" v-model="providerSelection" @active="providerStatus" kind="bookings" :subject="String(l.id)" :currency="cur" :total="payableTotal" :disabled="!!promo" :busy="saving" />
            <CheckoutRewards v-if="!isWhiteLabel && !providerActive" ref="rewardsControl" v-model="rewardSelection" kind="listing" :country-id="rewardsCountryId" :currency="cur" :checkout="rewardsCheckout" :total="payableTotal" :due-now="paySplit?.online || 0" />

            <BookingCredit v-if="!isWhiteLabel && paySplit?.online > 0" checkout v-model="useBookingCredit" :currency="cur" :due-now="beforeCredit" @amount="bookingCreditAmount = $event" @quote="bookingCreditQuote = $event" />
            <div v-if="useBookingCredit && bookingCreditAmount > 0" class="ld-plan-row"><span>Paid with booking credit</span><strong>{{ cur }} {{ Number(bookingCreditAmount).toLocaleString() }}</strong></div>
            <div class="ld-sum-h">Payment plan</div>
            <div v-if="paySplit && !taxBusy && !taxError" class="ld-plan">
              <template v-if="paySplit.method === 'deposit'">
                <div class="ld-plan-row now">
                  <div class="ld-plan-info">
                    <div class="ld-plan-lbl">Pay now <span class="ld-plan-tag">{{ depositLabel }}</span> <span class="ld-plan-nr">non-refundable</span></div>
                    <div class="ld-plan-sub">Charged today to secure your booking · non-refundable</div>
                  </div>
                  <strong class="ld-plan-amt">{{ cur }} {{ Number(chargeNow).toLocaleString() }}</strong>
                </div>
                <div class="ld-plan-row later">
                  <div class="ld-plan-info">
                    <div class="ld-plan-lbl">Remaining on arrival</div>
                    <div class="ld-plan-sub">Paid in person{{ loc ? ' at ' + loc.name : ' at the venue' }}</div>
                  </div>
                  <span class="ld-plan-amt2">{{ cur }} {{ Number(paySplit.arrival).toLocaleString() }}</span>
                </div>
              </template>
              <template v-else-if="paySplit.method === 'online'">
                <div class="ld-plan-row now">
                  <div class="ld-plan-info">
                    <div class="ld-plan-lbl">Pay now <span class="ld-plan-tag">full amount</span></div>
                    <div class="ld-plan-sub">Charged today — nothing to pay at the venue</div>
                  </div>
                  <strong class="ld-plan-amt">{{ cur }} {{ Number(chargeNow).toLocaleString() }}</strong>
                </div>
              </template>
              <template v-else>
                <div class="ld-plan-row later">
                  <div class="ld-plan-info">
                    <div class="ld-plan-lbl">Pay at the venue</div>
                    <div class="ld-plan-sub">Nothing charged today — pay the full amount on arrival</div>
                  </div>
                  <strong class="ld-plan-amt">{{ cur }} {{ Number(paySplit.arrival).toLocaleString() }}</strong>
                </div>
              </template>
            </div>

            <p v-else-if="!paymentSelected && !bookingUnavailable" class="ld-pay-prompt">Choose a payment method to see what you’ll pay now and at the venue.</p>
            <BookingPolicyNotice v-if="!bookingUnavailable" :rules="bookingTerms?.rules || data?.serviceRules" :deadlines="bookingTerms?.deadlines" :method="payMethod" :online="paymentSelected && payMethod !== 'cash'" />
            <div v-if="err" class="ld-err">{{ err }}</div>
            <button type="button" class="ld-book-btn" :disabled="saving || selectionPending || bookingUnavailable || taxBusy || !!taxError" @click="confirm">{{ confirmLabel }}</button>
            <div v-if="paymentSelected && payMethod !== 'cash'" class="ld-pay-note"><ShieldCheck :size="14" /> Secure payment by Stripe. Cards are never seen by Bookboll.</div>
            <button type="button" class="ld-map-btn" @click="backToReview"><ArrowLeft :size="16" /> Back to review</button>
          </aside>
        </div>
        <MoreVenueListings v-if="step === 1 && !selectMode && loc?.id" :venue="loc" :listing-id="l.id || route.params.id" :currency="cur" :return-to="browseReturnPath(route.query.from)" />
      </template>
    </div>
    <Lightbox v-if="lightbox" :images="gallery" :start="activePhoto" :alt="l?.name || 'Listing'" @close="lightbox = false" />
  </div>
</template>

<style scoped>
.change-day{margin:auto;background:var(--surface);border:1px solid var(--border);color:var(--text);padding:clamp(18px,4vw,26px);border-radius:20px;width:min(420px,calc(100% - 32px));box-sizing:border-box;text-align:start;box-shadow:0 24px 60px #08173433}
.change-day::backdrop{background:#06163099;backdrop-filter:blur(4px)}
.change-day h3{font-size:1.25rem;margin:18px 0 6px}
.change-day p{font-size:.92rem;line-height:1.55;color:var(--text-secondary);margin:0 0 20px}
.day-choice,.day-buttons{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.day-choice{font-size:.875rem;font-weight:700;color:var(--brand-ink);padding:12px;border-radius:12px;background:color-mix(in srgb,var(--brand-ink) 9%,var(--surface))}
.change-day[dir=rtl] .day-choice svg:last-of-type{transform:scaleX(-1)}
.day-buttons button{flex:1 1 120px;min-height:44px;border:1px solid var(--border);border-radius:12px;background:var(--surface);color:var(--text);font-weight:700;font-size:.9rem;cursor:pointer}
.day-buttons button:last-child{background:var(--brand);color:white;border-color:transparent}
.day-buttons button:focus-visible{outline:2px solid var(--brand-ink);outline-offset:3px}
.cback { display: inline-flex; align-items: center; gap: 6px; color: var(--brand-ink, var(--brand)); text-decoration: none; font-weight: 700; font-size: 14px; margin-bottom: 16px; max-width: 100%; }
.cback-btn { background: none; border: none; cursor: pointer; padding: 0; }
.cmsg { text-align: center; padding: 50px; color: var(--text-light, #94a3b8); }
.ld-hero { height: 260px; border-radius: 20px; background-size: cover; background-position: center; background-color: var(--brand-accent); position: relative; }
.ld-hero.has-photo { cursor: zoom-in; }
.ld-hero-fallback { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; color: rgba(255,255,255,.85); }
.ld-hero-expand { position: absolute; bottom: 10px; inset-inline-end: 10px; width: 32px; height: 32px; border-radius: 10px; background: rgba(8,12,20,.55); color: #fff; display: flex; align-items: center; justify-content: center; pointer-events: none; }
.ld-thumbs { display: flex; gap: 8px; margin-top: 10px; overflow-x: auto; padding-bottom: 2px; }
.ld-thumb { flex: 0 0 auto; width: 72px; height: 54px; border-radius: 10px; background-size: cover; background-position: center; border: 2px solid transparent; cursor: pointer; padding: 0; transition: border-color .15s, opacity .15s; opacity: .75; }
.ld-thumb:hover { opacity: 1; }
.ld-thumb.on { border-color: var(--brand-primary, var(--primary)); opacity: 1; }
.ld-grid { display: grid; grid-template-columns: 1fr 320px; gap: 24px; margin-top: 20px; }
.ld-main h1 { font-size: 28px; font-weight: 900; color: var(--text, #0f172a); margin: 0; }

/* Select mode (host picking this court for a game) */
.ld-selbar { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin: 20px 0; background: var(--brand-tint,#eff6ff); border: 1px solid var(--border,#dbeafe); border-radius: 12px; padding: 16px 18px; }
.ld-selbar-msg { display: flex; align-items: center; gap: 8px; font-size: 14.5px; font-weight: 800; color: var(--brand-ink,var(--brand)); }
.ld-selbar-msg svg{flex-shrink:0}.ld-selbar-msg span{display:grid;gap:4px}.ld-selbar-msg small{font-size:13px;font-weight:400;color:var(--text-muted)}
.ld-selbar-actions { display: flex; align-items: center; gap: 8px; }
.ld-selbar-cancel { display: inline-flex; align-items: center; gap: 5px; background: var(--surface, #ffffff); border: 1.5px solid var(--border, #e2e8f0); color: var(--text-secondary, #334155); font-weight: 700; font-size: 13.5px; padding: 9px 14px; border-radius: 999px; cursor: pointer; }
.ld-selbar-go { display: inline-flex; align-items: center; gap: 6px; background: #b45309; color: #fff; font-weight: 800; font-size: 13.5px; padding: 9px 16px; border-radius: 999px; border: none; cursor: pointer; }
.ld-select-main { margin-top: 18px; max-width: 640px; }
.ld-select-cta { margin-top: 18px; max-width: 360px; }
.ld-tags { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin: 12px 0; }
.ld-tag { font-size: 13px; font-weight: 700; color: var(--brand-ink, var(--brand)); background: color-mix(in srgb, var(--brand) 18%, var(--surface, white)); padding: 4px 12px; border-radius: 999px; text-transform: capitalize; }
.ld-fact { display: flex; align-items: center; gap: 5px; font-size: 13.5px; color: var(--text-muted, #64748b); font-weight: 600; }
.ld-desc { font-size: 15px; color: var(--text-secondary, #334155); line-height: 1.6; margin: 16px 0; }
.ld-h2 { font-size: 18px; font-weight: 800; color: var(--text, #0f172a); margin: 24px 0 12px; }
.ld-h2-sub { font-size: 14px; font-weight: 600; color: var(--text-light, #94a3b8); }
.ld-time-label { font-size: 14px; font-weight: 800; color: var(--text-secondary, #334155); margin: 18px 0 10px; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.ld-ext-hint { display: inline-flex; align-items: center; gap: 4px; font-size: 12px; font-weight: 700; color: var(--warning-ink, #b45309); background: var(--warning-bg, #fef3c7); padding: 3px 9px; border-radius: 999px; }
.ld-select-hint { display: flex; align-items: center; gap: 6px; font-size: 12.5px; color: var(--text-secondary, #475569); background: var(--bg, #f1f5f9); border-radius: 9px; padding: 8px 11px; margin: 0 0 10px; }
.ld-select-hint svg { color: var(--brand-ink, var(--brand)); flex-shrink: 0; }
.ld-slots-msg { display: flex; align-items: center; gap: 8px; color: var(--text-muted, #64748b); font-size: 14px; padding: 8px 0; }
.ld-closed-msg { color: var(--danger-ink, #b91c1c); background: var(--danger-bg, #fef2f2); border: 1px solid var(--danger-border, #fecaca); border-radius: 10px; padding: 10px 14px; font-weight: 600; }
.ld-special-note { display: flex; align-items: center; gap: 6px; color: var(--violet-ink, #4338ca); background: var(--violet-bg, #eef2ff); border: 1px solid var(--violet-border, #c7d2fe); border-radius: 8px; padding: 7px 12px; font-size: 12.5px; font-weight: 600; margin-bottom: 10px; }
.ld-spin { animation: ldspin 1s linear infinite; } @keyframes ldspin { to { transform: rotate(360deg); } }
.ld-slots { display: grid; grid-template-columns: repeat(auto-fill, minmax(100px, 1fr)); gap: 8px; }
.ld-slots.ld-blocks { grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); }
.ld-hblock .ld-slot-time { font-size: 12.5px; }
.ld-hblock .ld-slot-price { color: var(--brand-ink, var(--brand)); font-weight: 800; }
.ld-slot { display: flex; flex-direction: column; align-items: center; gap: 2px; padding: 10px 6px; border: 1.5px solid var(--border, #e2e8f0); border-radius: 10px; background: var(--surface, #ffffff); cursor: pointer; }
.ld-slot:hover:not(:disabled) { border-color: var(--brand-accent); }
.ld-slot.on { border-color: var(--brand); background: var(--brand); }
.ld-slot.on .ld-slot-time, .ld-slot.on .ld-slot-price, .ld-slot.on .ld-slot-left, .ld-slot.on .ld-slot-endt { color: #fff; }
.ld-slot.taken { background: var(--canvas, #f8fafc); cursor: not-allowed; opacity: .7; }
.ld-slot-time { font-size: 14px; font-weight: 800; color: var(--text, #0f172a); }
.ld-slot-endt { font-size: 10.5px; font-weight: 600; color: var(--text-light, #94a3b8); margin-top: -3px; }
.ld-slot-price { font-size: 11.5px; font-weight: 600; color: var(--brand-ink, var(--brand)); }
.ld-slot-price.disc { font-weight: 800; }
.ld-slot-was { font-size: 10px; font-weight: 600; color: var(--text-muted, #64748b); margin-left: 4px; text-decoration: line-through; text-decoration-color: #94a3b8; }
.ld-slot.on .ld-slot-was { color: rgba(255,255,255,.8); text-decoration-color: rgba(255,255,255,.8); }

/* price heat-map (price text only): green cheapest → amber mid → orange priciest */
.ld-slot.tier-low:not(.on) .ld-slot-price { color: var(--success-ink, #16a34a); }
.ld-slot.tier-mid:not(.on) .ld-slot-price { color: var(--warning-ink, #ca8a04); }
.ld-slot.tier-high:not(.on) .ld-slot-price { color: var(--warning-ink, #ea580c); }
.ld-slot-left { font-size: 10.5px; font-weight: 700; color: var(--warning-ink, #b45309); }
.ld-slot.on .ld-slot-left { color: #fde68a; }
.ld-slot-x { font-size: 11px; font-weight: 700; color: #cbd5e1; }
.ld-offer { display: flex; align-items: center; gap: 12px; width: 100%; text-align: left; margin-top: 12px; padding: 12px 14px; border: none; border-radius: 14px; cursor: pointer; background: linear-gradient(135deg, var(--warning-bg, #fffbeb), var(--warning-bg, #fef3c7)); box-shadow: inset 0 0 0 1.5px #fcd34d; transition: transform .1s; }
.ld-offer:hover { transform: translateY(-1px); background: linear-gradient(135deg, var(--warning-bg, #fef3c7), var(--warning-bg, #fde68a)); }
.ld-offer-ico { width: 38px; height: 38px; border-radius: 10px; background: #f59e0b; color: #fff; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
.ld-offer-txt { flex: 1; min-width: 0; }
.ld-offer-title { font-size: 14.5px; font-weight: 800; color: var(--warning-ink, #92400e); }
.ld-offer-sub { font-size: 13px; color: var(--warning-ink, #78350f); margin-top: 1px; }
.ld-offer-sub b { color: var(--text, #0f172a); }
.ld-offer-sub s { color: var(--warning-ink, #b45309); opacity: .75; margin-left: 4px; }
.ld-offer-add { display: inline-flex; align-items: center; gap: 5px; background: #b45309; color: #fff; font-weight: 800; font-size: 13.5px; padding: 8px 14px; border-radius: 999px; flex-shrink: 0; }
.ld-stepper { display: inline-flex; align-items: center; gap: 14px; border: 1.5px solid var(--border, #e2e8f0); border-radius: 10px; padding: 6px 12px; }
.ld-stepper button { width: 28px; height: 28px; border-radius: 8px; background: var(--bg, #f1f5f9); color: var(--text, #0f172a); display: flex; align-items: center; justify-content: center; }
.ld-stepper button:disabled { opacity: .4; }
.ld-stepper span { font-size: 15px; font-weight: 700; color: var(--text, #0f172a); }
.ld-step-note { font-size: 12px; font-weight: 500; color: var(--text-light, #94a3b8); }
.ld-stepper.sm { padding: 4px 8px; gap: 10px; }
.ld-stepper.sm button { width: 24px; height: 24px; }
.ld-addons { display: flex; flex-direction: column; gap: 8px; }
.ld-addon { display: flex; align-items: center; justify-content: space-between; gap: 12px; border: 1px solid var(--border, #e2e8f0); border-radius: 12px; padding: 10px 14px; }
.ld-addon-name { font-size: 14px; font-weight: 700; color: var(--text, #0f172a); }
.ld-addon-price { font-size: 12.5px; color: var(--text-muted, #64748b); }
.ld-addon-unit { font-weight: 700; color: var(--brand-ink, var(--brand)); }
.ld-venue { display: flex; align-items: center; gap: 12px; width: 100%; text-align: left; border: 1px solid var(--border, #e2e8f0); border-radius: 14px; padding: 14px 16px; background: var(--surface, #ffffff); cursor: pointer; }
.ld-venue:hover { border-color: var(--brand-accent); background: color-mix(in srgb, var(--brand) 8%, var(--surface, white)); }
.ld-side-venue { margin-bottom: 16px; }
.ld-venue-pin { width: 38px; height: 38px; border-radius: 10px; background: color-mix(in srgb, var(--brand) 18%, var(--surface, white)); color: var(--brand-ink, var(--brand)); display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
.ld-venue-info { flex: 1; min-width: 0; }
.ld-venue-name { font-size: 15px; font-weight: 800; color: var(--text, #0f172a); }
.ld-venue-addr { font-size: 13px; color: var(--text-muted, #64748b); }
.ld-venue-go { color: var(--brand-ink, var(--brand)); flex-shrink: 0; }
.ld-side { background: var(--surface, #ffffff); border: 1px solid var(--border, #e2e8f0); border-radius: 18px; padding: 22px; height: fit-content; position: sticky; top: var(--customer-sticky-offset, 20px); }
.ld-side-price { font-size: 24px; font-weight: 900; color: var(--text, #0f172a); }
.ld-sp-from { font-size: 13px; font-weight: 600; color: var(--text-light, #94a3b8); }
.ld-sp-per { font-size: 13px; font-weight: 600; color: var(--text-light, #94a3b8); }
.ld-side-sel { background: color-mix(in srgb, var(--brand) 8%, var(--surface, white)); border: 1px solid var(--success-border, #99f6e4); border-radius: 12px; padding: 12px 14px; margin: 16px 0; }
.ld-sel-day + .ld-sel-day { margin-top: 10px; padding-top: 10px; border-top: 1px solid color-mix(in srgb, var(--brand) 18%, white); }
.ld-sel-row { display: flex; align-items: center; gap: 7px; font-size: 14px; color: var(--text, #0f172a); font-weight: 700; margin-bottom: 6px; }
.ld-sel-clear { margin-inline-start: auto; color: var(--text-light, #94a3b8); display: flex; }
.ld-sel-clear:hover { color: var(--danger-ink, #dc2626); }
.ld-sel-block { display: flex; align-items: center; justify-content: space-between; gap: 8px; font-size: 13px; color: var(--text-secondary, #334155); margin-top: 5px; }
.ld-sel-block > span:first-child { display: flex; flex-wrap: wrap; align-items: center; gap: 5px; }
.ld-sel-block strong, .ld-cart-l strong { white-space: nowrap; color: var(--brand-ink, var(--brand)); }
.ld-sel-ext { color: var(--warning-ink, #b45309); font-weight: 700; }
.ld-sel-bprice { font-weight: 700; }
.ld-side-hint { font-size: 13.5px; color: var(--text-muted, #64748b); background: var(--canvas, #f8fafc); border-radius: 12px; padding: 14px; text-align: center; margin: 16px 0; display: flex; align-items: center; justify-content: center; gap: 7px; }
.ld-side-fields { display: flex; flex-direction: column; gap: 9px; margin-bottom: 10px; }
.ld-phone { margin-bottom: 14px; }
.ld-phone-err { margin: -10px 0 14px; font-size: 13px; font-weight: 600; color: var(--danger-ink, #dc2626); }
.ld-field { display: flex; align-items: center; gap: 9px; border: 1.5px solid var(--border, #e2e8f0); border-radius: 10px; padding: 0 12px; color: var(--text-light, #94a3b8); }
.ld-field input { flex: 1; border: none; outline: none; padding: 11px 0; font-size: 14.5px; color: var(--text, #0f172a); background: transparent; }
.ld-breakdown { margin: 6px 0 14px; }
/* Hold countdown that rides inside the mobile fixed action bar — desktop uses the
   floating <CheckoutResumeCard>, so it's hidden here until the phone breakpoint. */
.ld-bar-timer { display: none; }
.ld-bk-row { display: flex; align-items: center; justify-content: space-between; font-size: 13.5px; color: var(--text-secondary, #475569); padding: 4px 0; }
.ld-bk-save { color: var(--success-ink, #16a34a); font-weight: 700; }
.ld-bk-total { border-top: 1px solid var(--border, #eef2f6); margin-top: 4px; padding-top: 8px; font-size: 15px; color: var(--text, #0f172a); }
.ld-bk-total strong { font-size: 20px; font-weight: 900; }
.ld-err { font-size: 13px; color: var(--danger-ink, #dc2626); margin-bottom: 10px; }
.ld-promo { margin: 0 0 16px; }
.ld-offer-source { display: block; margin-top: 6px; color: var(--muted); }
.ld-promo-form { display: flex; gap: 8px; }
.ld-promo-input { flex: 1; min-width: 0; border: 1.5px solid var(--border, #e2e8f0); border-radius: 10px; padding: 9px 12px; font-size: 13.5px; text-transform: uppercase; }
.ld-promo-input:focus { outline: none; border-color: var(--brand); }
.ld-promo-btn { border: 1.5px solid var(--brand); background: var(--surface, #ffffff); color: var(--brand-ink, var(--brand)); font-weight: 800; font-size: 13px; padding: 0 16px; border-radius: 10px; cursor: pointer; }
.ld-promo-btn:disabled { opacity: .5; cursor: default; }
.ld-promo-on { display: flex; align-items: center; justify-content: space-between; background: var(--success-bg, #ecfdf5); border: 1px solid var(--success-border, #a7f3d0); border-radius: 10px; padding: 8px 12px; }
.ld-promo-tag { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 800; color: var(--success-ink, #065f46); }
.ld-promo-x { background: none; border: none; color: var(--success-ink, #047857); font-size: 12.5px; font-weight: 700; cursor: pointer; text-decoration: underline; }
.ld-promo-err { font-size: 12.5px; color: var(--danger-ink, #dc2626); margin-top: 6px; }
.ld-hold { display: flex; align-items: center; gap: 9px; background: var(--success-bg, #ecfdf5); border: 1px solid var(--success-border, #a7f3d0); color: var(--success-ink, #065f46); font-size: 13.5px; font-weight: 600; padding: 10px 14px; border-radius: 12px; margin-bottom: 14px; }
.ld-hold strong { font-variant-numeric: tabular-nums; font-weight: 800; }
.ld-hold.urgent { background: var(--danger-bg, #fef2f2); border-color: var(--danger-border, #fecaca); color: var(--danger-ink, #b91c1c); }
.ld-hold-expired { display: flex; align-items: center; gap: 9px; background: var(--warning-bg, #fffbeb); border: 1px solid var(--warning-border, #fde68a); color: var(--warning-ink, #92400e); font-size: 13.5px; font-weight: 600; padding: 10px 14px; border-radius: 12px; margin-bottom: 14px; }
.ld-book-btn { display: flex; align-items: center; justify-content: center; gap: 8px; width: 100%; background: var(--brand); color: #fff; font-weight: 800; padding: 14px; border: none; border-radius: 12px; text-decoration: none; font-size: 15.5px; cursor: pointer; }
.ld-h2 { scroll-margin-top: 84px; }   /* clears any fixed header when scrolled to */
/* Two-phase mobile controls — inert on desktop (shown/styled only in the phone block). */
.ld-booknow { display: none; }
/* Phone-only: the location pill and the in-content Book now. Desktop shows the
   venue in the sidebar and keeps its CTA there, so neither belongs above 720px. */
.ld-locpill, .ld-topbook { display: none; }
.ld-backdetails { display: none; }
.ld-book-btn:hover:not(:disabled) { background: color-mix(in srgb, var(--brand) 86%, #0f172a); }
.ld-book-btn:disabled { opacity: .5; cursor: not-allowed; }
.ld-pay { margin: 4px 0 12px; }
.ld-pay-methods { display: flex; gap: 6px; margin-bottom: 10px; }
.ld-pay-opt { flex: 1; border: 1.5px solid var(--border, #e2e8f0); background: var(--surface, #ffffff); color: var(--text-secondary, #475569); font-weight: 700; font-size: 12px; padding: 8px 6px; border-radius: 9px; cursor: pointer; line-height: 1.2; }
.ld-pay-opt.on { border-color: var(--brand); background: color-mix(in srgb, var(--brand) 8%, var(--surface, white)); color: var(--brand-ink, var(--brand)); }
.ld-pay { border: 0; padding: 0; margin: 0; min-width: 0; scroll-margin-block: var(--customer-sticky-offset, 90px); }
.ld-pay-help, .ld-pay-prompt { color: var(--text-muted); font-size: 13px; line-height: 1.6; margin: 0 0 14px; }
.ld-pay-opt { display: flex; align-items: center; justify-content: center; gap: 9px; min-height: 44px; }
.ld-pay-opt input { flex: 0 0 17px; width: 17px; height: 17px; margin: 0; accent-color: var(--brand); cursor: pointer; }
.ld-pay-opt:focus-within { outline: 2px solid var(--brand-ink, var(--brand)); outline-offset: 3px; }
.ld-pay-invalid .ld-pay-opt { border-color: var(--danger-ink, #dc2626); }
.ld-payment-error { color: var(--danger-ink, #dc2626); font-size: 13px; font-weight: 600; line-height: 1.5; margin: 0 0 14px; }
.ld-pay-split { background: var(--canvas, #f8fafc); border: 1px solid var(--border, #eef2f6); border-radius: 12px; padding: 10px 12px; }
.ld-pay-row { display: flex; align-items: center; justify-content: space-between; font-size: 13.5px; color: var(--text, #0f172a); }
.ld-pay-row strong { font-size: 16px; font-weight: 900; }
.ld-pay-row.sub { font-size: 12.5px; color: var(--text-muted, #64748b); margin-top: 4px; }
.ld-pay-note { display: flex; align-items: center; justify-content: center; gap: 6px; font-size: 12.5px; color: var(--brand-ink, var(--brand)); margin-top: 10px; text-align: center; }
.ld-map-btn { display: flex; align-items: center; justify-content: center; gap: 8px; width: 100%; margin-top: 10px; background: var(--surface, #ffffff); border: 1.5px solid var(--border, #e2e8f0); color: var(--text-secondary, #334155); font-weight: 700; padding: 12px; border-radius: 12px; cursor: pointer; font-size: 14px; }
.ld-map-btn:hover { border-color: var(--brand-accent); color: var(--brand-ink, var(--brand)); }
.ld-back2 { background: none; border: none; cursor: pointer; padding: 0; margin: 4px 0 4px; }
.ld-co-head { margin-bottom: 6px; }
.ld-co-head h1 { font-size: 24px; font-weight: 900; color: var(--text, #0f172a); margin: 0; }
.ld-co-venue { display: flex; align-items: center; gap: 6px; font-size: 14px; font-weight: 600; color: var(--text-muted, #64748b); margin-top: 4px; }
.ld-cart { border: 1px solid var(--border, #e2e8f0); border-radius: 14px; padding: 6px 16px; }
.ld-cart-day { padding: 12px 0; }
.ld-cart-day + .ld-cart-day { border-top: 1px solid var(--border, #eef2f6); }
.ld-cart-dayhead { display: flex; align-items: center; gap: 7px; font-size: 13.5px; font-weight: 800; color: var(--brand-ink, var(--brand)); margin-bottom: 8px; }
.ld-cart-row { display: flex; align-items: center; justify-content: space-between; gap: 10px; font-size: 14px; color: var(--text-secondary, #334155); padding: 4px 0; }
.ld-cart-l { display: flex; align-items: center; gap: 7px; font-weight: 600; }
.ld-cart-p { font-weight: 800; color: var(--text, #0f172a); white-space: nowrap; }
.ld-cart-r { display: inline-flex; align-items: center; gap: 8px; flex-shrink: 0; }
.ld-cart-x { display: inline-flex; align-items: center; justify-content: center; width: 26px; height: 26px; border-radius: 8px; background: var(--bg, #f1f5f9); color: var(--text-light, #94a3b8); border: none; cursor: pointer; flex-shrink: 0; }
.ld-cart-x:hover { background: var(--danger-bg, #fee2e2); color: var(--danger-ink, #dc2626); }
.ld-cart-addon { border-top: 1px dashed var(--border, #eef2f6); padding-top: 8px; margin-top: 2px; color: var(--text-secondary, #475569); }
.ld-who { display: flex; align-items: center; gap: 12px; border: 1px solid var(--border, #e2e8f0); border-radius: 14px; padding: 14px 16px; }
.ld-who-ava { width: 40px; height: 40px; flex-shrink: 0; border-radius: 50%; background: color-mix(in srgb, var(--brand) 18%, var(--surface, white)); color: var(--brand-ink, var(--brand)); display: flex; align-items: center; justify-content: center; font-weight: 900; font-size: 16px; }
.ld-who-name { font-size: 15px; font-weight: 800; color: var(--text, #0f172a); }
.ld-who-mail { font-size: 13px; color: var(--text-muted, #64748b); }
.ld-pay-methods.wrap { flex-wrap: wrap; }
.ld-pay-methods.wrap .ld-pay-opt { flex: 1 1 120px; }
.ld-sum-h { font-size: 11.5px; font-weight: 800; text-transform: uppercase; letter-spacing: .06em; color: var(--text-light, #94a3b8); margin: 0 0 6px; }
.ld-side .ld-breakdown { margin: 0 0 16px; }
.ld-pay-desc { display: flex; align-items: flex-start; gap: 9px; font-size: 13px; color: var(--text-secondary, #334155); background: var(--canvas, #f8fafc); border: 1px solid var(--border, #eef2f6); border-radius: 12px; padding: 12px 14px; line-height: 1.5; }
.ld-pay-desc svg { color: var(--brand-ink, var(--brand)); flex-shrink: 0; margin-top: 1px; }
.ld-plan { display: flex; flex-direction: column; gap: 8px; margin-bottom: 14px; }
.ld-plan-row { display: flex; align-items: flex-start; justify-content: space-between; gap: 10px; padding: 12px; border-radius: 12px; border: 1px solid var(--border, #eef2f6); }
.ld-plan-row.now { background: color-mix(in srgb, var(--brand) 8%, var(--surface, white)); border-color: var(--success-border, #99f6e4); }
.ld-plan-info { min-width: 0; }
.ld-plan-lbl { font-size: 13.5px; font-weight: 800; color: var(--text, #0f172a); display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.ld-plan-tag { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: .03em; color: var(--brand-ink, var(--brand)); background: color-mix(in srgb, var(--brand) 18%, var(--surface, white)); padding: 2px 7px; border-radius: 999px; }
.ld-plan-sub { font-size: 12px; color: var(--text-muted, #64748b); margin-top: 3px; line-height: 1.4; }
.ld-plan-nr { display: inline-block; font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: .3px; color: var(--warning-ink, #b45309); background: var(--warning-bg, #fef3c7); border-radius: 5px; padding: 1px 6px; vertical-align: middle; }
.ld-plan-amt { font-size: 18px; font-weight: 900; color: var(--text, #0f172a); white-space: nowrap; }
.ld-plan-amt2 { font-size: 14.5px; font-weight: 800; color: var(--text-secondary, #475569); white-space: nowrap; }
.ld-done { max-width: 460px; margin: 24px auto; background: var(--surface, #ffffff); border: 1px solid var(--border, #e2e8f0); border-radius: 18px; padding: 32px 28px; }
.ld-done-actions { margin-top: 6px; }

@media (max-width: 760px) {
  .ld-grid { grid-template-columns: 1fr; }
  .ld-side { position: static; }
  /* Checkout step on mobile: strip the hero image, step tabs, "Edit selection" and the
     repeated venue header so the Order summary sits at the very top with minimal scrolling.
     (The top breadcrumb still links back to the venue.) */
  .ld-checkout .ld-hero,
  .ld-checkout .ld-thumbs,
  .ld-checkout .ld-steps,
  .ld-checkout .ld-back2,
  .ld-checkout .ld-co-head { display: none; }
  .ld-checkout .ld-grid { gap: 12px; margin-top: 4px; }

  /* ── Fix 2: compact hero on step 1 (desktop 260px untouched) ── */
  /* Proper 16:9 photo proportions (not a thin strip), still compact */
  .ld-hero { height: auto; aspect-ratio: 16 / 9; max-height: 200px; border-radius: 14px; }
  .ld-thumb { width: 60px; height: 45px; }

  /* ── Fix 3: smaller headings + tighter section spacing above the CTA ── */
  .ld-main h1 { font-size: 22px; }
  .ld-h2 { font-size: 16px; margin: 16px 0 8px; }
  .ld-desc {
    font-size: 14px; margin: 10px 0; line-height: 1.5;
    /* clamp long venue copy so it never buries the calendar */
    display: -webkit-box; -webkit-line-clamp: 4; -webkit-box-orient: vertical; overflow: hidden;
  }
  .ld-tags { gap: 8px; margin: 8px 0; }
  .ld-time-label { margin: 12px 0 8px; }

  /* ── Fix 4: comfortable, ≥44px slot targets in a breathable grid ── */
  .ld-slots { grid-template-columns: repeat(auto-fill, minmax(90px, 1fr)); gap: 8px; }
  .ld-slot { min-height: 56px; padding: 12px 6px; }

  /* ── Fix 5: 16px promo input stops iOS auto-zoom ── */
  .ld-promo-input { font-size: 16px; }

  /* ── Fix 6: pay-method chips stack full-width, ≥44px each ── */
  .ld-pay-methods.wrap { gap: 8px; }
  .ld-pay-methods.wrap .ld-pay-opt { flex: 1 1 100%; padding: 12px; font-size: 14px; min-height: 44px; }

  /* ── Fix 7: de-emphasise the redundant trailing "Back to selection" (top
     "Edit selection" already covers going back) so "Pay & confirm" is the one action ── */
  .ld-checkout .ld-side .ld-map-btn { display: none; }

  /* ── Fix 8: trim padded cards + side chrome to reclaim vertical space ── */
  .ld-side { padding: 16px; }
  .ld-offer { padding: 10px 12px; }
  .ld-venue { padding: 12px 14px; }
  .ld-side-sel { margin: 12px 0; }
  .ld-side .ld-breakdown { margin: 0 0 12px; }

  /* ── Fix 9: host select-mode banner wraps tightly + non-sticky (top
     breadcrumb already offers a way back) to free room for slot picking ── */
  .ld-selbar { position: static; padding: 10px 12px; gap: 8px; }
  .ld-selbar-msg { font-size: 13.5px; }

  /* ── Fix 1: FIXED slim Step-1 action bar (total + CTA). Unlike a sticky bar
     (which stays below the fold until you scroll down to it), this docks flush
     to the true viewport bottom the instant a slot is tapped — so "Continue" is
     reachable with zero scroll. Full-bleed dock (nav bar is hidden on flow
     pages, so the bar owns the bottom edge). The full breakdown stays in flow
     above; here we show only the running Total. ── */
  .ld-side-action {
    position: fixed; left: 0; right: 0; bottom: 0; z-index: 85;   /* nav bar is hidden on flow pages — own the bottom edge */
    display: flex; align-items: center; gap: 10px;
    background: var(--surface, #ffffff); border: none; border-top: 1px solid #e6ebf1; border-radius: 0;
    padding: 10px 14px calc(10px + env(safe-area-inset-bottom)) 16px; margin: 0;
    box-shadow: 0 -8px 24px -12px rgba(15, 23, 42, .25);
  }
  /* collapse the breakdown to just the Total, compact, on the left */
  .ld-side-action .ld-breakdown { flex: 1 1 auto; min-width: 0; margin: 0; padding: 0; }
  .ld-side-action .ld-bk-row:not(.ld-bk-total) { display: none; }
  /* the held-slot countdown rides above the Total inside the bar (replaces the
     redundant floating compact card, which we hide on phones) */
  .ld-side-action .ld-bar-timer {
    display: inline-flex; align-items: center; gap: 4px;
    font-size: 11px; font-weight: 800; color: var(--brand-ink, var(--brand)); margin: 0 0 1px;
    font-variant-numeric: tabular-nums;
  }
  .ld-side-action .ld-bar-timer.urgent { color: var(--danger-ink, #dc2626); }
  .ld-side-action .ld-bk-total {
    display: flex; flex-direction: column; align-items: flex-start; gap: 0;
    border: none; margin: 0; padding: 0; line-height: 1.15;
  }
  .ld-side-action .ld-bk-total > span { font-size: 11px; font-weight: 600; color: var(--text-muted, #64748b); }
  .ld-side-action .ld-bk-total > strong { font-size: 18px; }
  .ld-side-action .ld-book-btn { margin: 0; flex: 0 0 auto; width: auto; padding: 12px 18px; white-space: nowrap; }
  /* host select-mode: no breakdown → the single button fills the bar */
  .ld-side-action-sm .ld-book-btn { flex: 1 1 auto; width: 100%; }
  /* keep the last in-flow content clear of the floating bar (+ the nav below it) */
  .ld-grid { padding-bottom: 12px; }
  .ld-grid-hasbar { padding-bottom: 96px; }

  /* ── Two-phase flow: DETAILS first, then a clean slot picker ──────────────
     Intro = photos, name, tags, description, venue + "from" price with ONE
     Book now button. Tapping it adds .ld-booking: the descriptive chrome
     drops away and only the date/slots/add-ons UI remains. */
  .ld-intro .ld-main .ld-h2,
  .ld-intro .ld-main .ld-h2 ~ * { display: none; }          /* hide booking UI from the first "Choose a date & time" on */
  .ld-intro .ld-main .ld-booknow { display: flex; }          /* …except the fixed Book now bar */
  .ld-intro .ld-side .ld-side-hint { display: none; }        /* "tap one or more times" makes no sense yet */
  .ld-intro .ld-steps { display: none; }                     /* flow tabs belong to the picker, not the details screen */
  .ld-intro .ld-side .ld-side-price { display: none; }       /* the fixed Book-now bar already shows the from-price */
  .ld-intro .ld-grid { padding-bottom: 0; }                 /* the page shell clears the fixed booking bar */

  /* Where it is, directly under the name */
  .ld-locpill {
    display: flex; align-items: center; gap: 9px; width: 100%; text-align: left;
    margin: 10px 0 2px; padding: 11px 13px; border: 1px solid var(--border, #e2e8f0);
    border-radius: 12px; background: var(--surface, #ffffff); cursor: pointer;
  }
  .ld-locpill-pin, .ld-locpill-go { color: var(--brand-ink, var(--brand)); flex-shrink: 0; }
  .ld-locpill-txt {
    flex: 1 1 auto; min-width: 0; font-size: 15px; font-weight: 700; color: var(--brand-ink, var(--brand));
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;   /* long venue names truncate rather than wrapping the pill */
  }
  /* The second Book now, at the end of the details */
  .ld-topbook { display: flex; margin-top: 18px; }

  .ld-booknow {
    position: fixed; left: 0; right: 0; bottom: 0; z-index: 85;   /* docked flush at the true bottom — no nav bar on flow pages */
    display: flex; align-items: center; gap: 10px;
    background: var(--surface, #ffffff); border: none; border-top: 1px solid #e6ebf1; border-radius: 0;
    padding: 10px 14px calc(10px + env(safe-area-inset-bottom)) 16px;
    box-shadow: 0 -8px 24px -12px rgba(15, 23, 42, .25);
  }
  .ld-bn-price { flex: 1 1 auto; min-width: 0; display: flex; flex-direction: column; line-height: 1.15; font-size: 18px; font-weight: 900; color: var(--text, #0f172a); }
  .ld-bn-price span { font-size: 11px; font-weight: 600; color: var(--text-muted, #64748b); }
  .ld-bn-price em { font-style: normal; font-size: 11px; font-weight: 600; color: var(--text-muted, #64748b); }
  .ld-bn-btn { flex: 0 0 auto; width: auto; padding: 12px 20px; white-space: nowrap; }

  /* Booking mode: strip the descriptive chrome so picking a time is the whole screen */
  .ld-booking .ld-hero, .ld-booking .ld-thumbs,
  .ld-booking .ld-tags, .ld-booking .ld-desc,
  .ld-booking .ld-locpill { display: none; }   /* the picker screen keeps only the name */
  .ld-booking .ld-main h1 { font-size: 18px; margin-bottom: 4px; }
  .ld-booking .ld-side .ld-sum-h, .ld-booking .ld-side .ld-side-venue { display: none; }
  .ld-backdetails {
    display: inline-flex; align-items: center; gap: 5px;
    background: none; border: none; padding: 2px 0; margin: 2px 0 0; cursor: pointer;
    font-size: 13px; font-weight: 700; color: var(--brand-ink, var(--brand));
  }

  /* ── 360px pass: nothing under 11px — end-times, strike-through prices and
     the "non-refundable" deposit tags are load-bearing labels ── */
  .ld-slot-endt, .ld-slot-left,
  .ld-slot-was, .ld-plan-tag, .ld-plan-nr { font-size: 11px; }

  /* ── 360px pass: players / add-on qty steppers reach ~44px effective touch
     targets (button + surrounding stepper padding) ── */
  .ld-stepper button { width: 40px; height: 40px; }
  .ld-stepper.sm button { width: 36px; height: 36px; }

  /* ── 360px pass: keep "Pay AED … & confirm" on one line for common totals ── */
  .ld-checkout .ld-side .ld-book-btn { font-size: 14.5px; padding-left: 10px; padding-right: 10px; }

  /* ── 360px pass: success card padding was eating ~80px of a 360px screen ── */
  .ld-done { padding: 22px 16px; margin: 16px auto; }
}

/* ── Narrow phones (360px, 344px foldables): compact the fixed bottom bars so
   the nowrap CTA and the Total never collide or push past the card edge.
   Subset of the 760px block — desktop untouched. ── */
@media (max-width: 400px) {
  .ld-side-action, .ld-booknow { padding: 8px 10px calc(8px + env(safe-area-inset-bottom)) 12px; }
  .ld-side-action .ld-book-btn, .ld-bn-btn { padding: 12px 12px; font-size: 14px; }
  .ld-side-action .ld-bk-total > strong { font-size: 16px; white-space: nowrap; }
  .ld-bn-price { font-size: 16px; }
}

/* Day/night glyph on each slot (AM/PM disambiguation) */
.ld-slot-time { display: inline-flex; align-items: center; gap: 4px; }
.ld-slot-sun { flex-shrink: 0; }
.ld-slot-sun.p-day { color: #f59e0b; }
.ld-slot-sun.p-night { color: #6366f1; }
.ld-slot.taken .ld-slot-sun { color: #cbd5e1; }
.ld-slot.on .ld-slot-sun { color: #fff; }
/* Listing identity and imagery share the catalog's quieter visual hierarchy. */
.ld-main h1 { font-weight: 700; letter-spacing: -.5px; line-height: 1.25; color: var(--text); }
.ld-hero { width: 100%; height: 300px; border-radius: 18px; }
.ld-main { min-width: 0; }
.ld-selbar { top: var(--customer-sticky-offset, 12px); }
.ld-thumb { width: 74px; height: 54px; }
.ld-tags { gap: 10px; }
.ld-desc { color: var(--text-muted); max-width: 70ch; line-height: 1.75; }
.ld-venue-link-label { color: var(--text-muted); font-size: 12px; white-space: nowrap; }
.ld-hero:focus-visible, .ld-thumb:focus-visible { outline: 3px solid var(--brand); outline-offset: 3px; }
@media(max-width:760px) {
  .ld-intro .ld-hero { height: 195px; border-radius: 14px; }
  .ld-intro .ld-main h1 { font-size: 25px; margin-bottom: 12px; }
  .ld-intro .ld-locpill-txt { white-space: normal; font-size: 14px; }
  .ld-intro .ld-locpill { padding: 12px; margin-top: 12px; }
  .ld-intro .ld-tags { padding-block: 8px; gap: 10px 16px; }
  .ld-intro .ld-desc { font-size: 14px; line-height: 1.7; }
}

/* Details lead with identity; photography and booking summary share one row. */
.listing-heading { margin: 4px 0 24px; }
.listing-heading > .ld-tag { display: inline-flex; margin-bottom: 12px; background: color-mix(in srgb, var(--brand) 10%, var(--surface)); color: var(--brand-ink, var(--brand)); font-weight: 600; }
.listing-heading h1 { font-size: clamp(26px, 3vw, 36px); font-weight: 700; letter-spacing: -.8px; line-height: 1.2; margin: 0 0 14px; max-width: 960px; }
.listing-venue-link { display: inline-flex; align-items: center; gap: 8px; font-size: 14px; color: var(--text-muted); line-height: 1.5; }
.listing-venue-link svg { flex-shrink: 0; color: var(--brand-ink, var(--brand)); }
.listing-venue-link:hover { color: var(--brand-ink, var(--brand)); }
.ld-grid { grid-template-columns: minmax(0, 1fr) 340px; gap: 32px; margin-top: 0; }
.listing-gallery { min-width: 0; }
.listing-gallery .ld-hero { height: auto; aspect-ratio: 16 / 9; max-height: 420px; border-radius: 16px; }
.ld-hero-expand { width: auto; height: auto; padding: 9px 12px; font-size: 12px; font-weight: 600; display: flex; align-items: center; gap: 7px; background: #101827d9; color: white; }
.ld-thumb { border-color: var(--border); opacity: 1; }
.ld-thumb.on { border-color: var(--brand); }
.listing-facts { display: flex; flex-wrap: wrap; gap: 18px 30px; padding: 22px 0; border-bottom: 1px solid var(--border); }
.listing-facts > span { display: flex; align-items: center; gap: 7px; font-size: 14px; color: var(--text-muted); }
.listing-facts strong { color: var(--text); font-weight: 650; }
.listing-facts svg { color: var(--brand-ink, var(--brand)); margin-inline-end: 2px; }
.listing-about { padding-top: 24px; }
.listing-about h2 { font-size: 20px; font-weight: 650; margin: 0 0 12px; }
.listing-book-card { display: flex; flex-direction: column; gap: 20px; margin-top: 24px; padding: 24px; border: 1px solid color-mix(in srgb, var(--brand) 32%, var(--border)); border-radius: 14px; background: color-mix(in srgb, var(--brand) 5%, var(--surface)); }
.listing-book-copy h2 { font-size: 20px; font-weight: 650; margin: 0 0 7px; }
.listing-book-copy p { margin: 0; font-size: 13px; line-height: 1.6; color: var(--text-muted); }
.listing-book-action { display: flex; align-items: center; justify-content: space-between; gap: 16px; }
.listing-book-price { font-size: 12px; color: var(--text-muted); }
.listing-book-price strong { font-size: 22px; font-weight: 700; color: var(--text); white-space: nowrap; }
.listing-book-price small { display: block; font-size: 12px; margin-top: 4px; }
.listing-book-action .ld-book-btn { width: auto; flex-shrink: 0; margin: 0; padding-inline: 22px; }
.listing-availability { margin-top: 28px; padding: 24px; border: 1px solid var(--border); border-radius: 16px; background: var(--surface); }
.listing-availability > .ld-h2 { margin: 0 0 8px; font-size: 21px; font-weight: 650; scroll-margin-top: calc(var(--customer-sticky-offset, 90px) + 12px); }
.listing-availability > .ld-h2:focus { outline: none; }
.listing-availability-help { color: var(--text-muted); font-size: 13px; line-height: 1.6; margin-bottom: 20px; }
.listing-availability .ld-time-label { font-weight: 600; font-size: 13px; }
.listing-availability .ld-slots { grid-template-columns: repeat(auto-fill, minmax(148px, 1fr)); gap: 12px; }
.ld-slot-option { display: flex; flex-direction: column; min-width: 0; }
.ld-slot-option .ld-slot { flex: 1; }
.ld-count-hint { color: var(--text-muted); font-size: 13px; line-height: 1.5; margin: 0 0 12px; }
.listing-availability .ld-slot { align-items: stretch; text-align: start; padding: 14px; gap: 0; min-height: 132px; border: 1.5px solid var(--border-strong); background: color-mix(in srgb, var(--text) 5%, var(--surface)); border-radius: 12px; box-shadow: 0 2px 3px #08152605; color: var(--text); }
.ld-slot-heading { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
.ld-slot-choice { width: 20px; height: 20px; display: grid; place-items: center; border: 1.5px solid var(--text-muted); background: var(--surface); border-radius: 5px; flex-shrink: 0; }
.listing-availability .ld-slot-time { font-size: 15px; font-weight: 700; white-space: nowrap; gap: 6px; }
.listing-availability .ld-slot-endt { font-size: 12px; font-weight: 500; margin-block: 4px 12px; margin-inline-start: 20px; color: var(--text-muted); }
.listing-availability .ld-slot-price { display: flex; align-items: baseline; flex-wrap: wrap; gap: 4px; border-top: 1px solid var(--border); padding-top: 10px; font-size: 15px; font-weight: 700; }
.listing-availability .ld-slot-was { font-size: 11px; margin: 0; }
.ld-slot-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 8px; min-height: 16px; margin-top: 6px; }
.listing-availability .ld-slot-left { font-size: 11px; font-weight: 600; }
.ld-slot-discount { color: var(--success-ink, #16835a); font-size: 11px; font-weight: 600; }
.listing-availability .ld-slot:hover:not(:disabled) { border-color: var(--brand-ink, var(--brand)); box-shadow: 0 0 0 1px var(--brand-ink, var(--brand)); }
.listing-availability .ld-slot:focus-visible { outline: 3px solid var(--brand-ink, var(--brand)); outline-offset: 3px; }
.listing-availability .ld-slot.on { background: var(--brand); border-color: var(--brand); box-shadow: 0 3px 10px #1a6afd26; }
.listing-availability .ld-slot.on :is(.ld-slot-time,.ld-slot-endt,.ld-slot-price,.ld-slot-left,.ld-slot-discount) { color: #fff; }
.listing-availability .ld-slot.on .ld-slot-price { border-color: #ffffff40; }
.listing-availability .ld-slot.on .ld-slot-choice { background: #fff; border-color: #fff; color: var(--brand); }
.listing-availability .adjustable .ld-slot.on { border-radius: 12px 12px 0 0; box-shadow: none; min-height: auto; padding-block: 10px 8px; }
.listing-availability .adjustable .ld-slot-endt { margin-bottom: 7px; }
.listing-availability .adjustable .ld-slot-price { padding-top: 6px; }
.adjustable .ld-slot-meta:empty { display: none; }
.ld-slot-rate { color: var(--brand-on, #fff); font-size: 12px; font-weight: 500; margin-top: 3px; }
.ld-slot-count {
  padding: 7px 5px 5px; background: var(--surface); color: var(--text);
  border: 2px solid var(--brand); border-top: 0; border-radius: 0 0 12px 12px;
  text-align: center; font-size: 12px; line-height: 1.35; font-weight: 600; overflow-wrap: anywhere;
}
.ld-count-controls { display: grid; grid-template-columns: minmax(0,1fr) minmax(30px,auto) minmax(0,1fr); align-items: center; margin-top: 4px; }
.ld-count-controls output { font-size: 17px; font-weight: 700; font-variant-numeric: tabular-nums; }
.ld-count-controls button {
  display: grid; place-items: center; height: 42px; padding: 0; cursor: pointer;
  color: var(--brand-ink, var(--brand)); background: color-mix(in srgb, var(--brand) 10%, var(--surface));
  border: 0; border-radius: 7px; touch-action: manipulation;
}
.ld-count-controls button:disabled { background: var(--bg); color: var(--text-muted); opacity: .55; cursor: default; }
.ld-count-controls button:focus-visible { outline: 2px solid var(--brand-ink, var(--brand)); outline-offset: 1px; }
.ld-count-controls button:enabled:hover { background: color-mix(in srgb, var(--brand) 18%, var(--surface)); }
.ld-count-sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
.ld-count-controls button[aria-disabled="true"] { cursor: wait; opacity: .65; }
.ld-count-controls button { scroll-margin-bottom: 112px; }
.listing-availability .ld-slot.taken { opacity: 1; color: var(--text-muted); box-shadow: none; border-style: dashed; }
.listing-availability .ld-slot.taken .ld-slot-choice { visibility: hidden; }
.listing-availability .ld-slot-x { font-size: 12px; color: var(--text-muted); border-top: 1px solid var(--border); padding-top: 10px; }
@media(max-width:480px) { .listing-availability .ld-slots { grid-template-columns: repeat(2,minmax(0,1fr)); gap: 10px; }.listing-availability .ld-slot { padding: 12px 10px; }.listing-availability .ld-slot-time { font-size: 14px; }.ld-slot-heading { gap: 4px; } }
.ld-side { padding: 24px; border-radius: 16px; box-shadow: var(--shadow-sm); }
.booking-card-title { font-size: 19px; font-weight: 650; margin: 0 0 22px; }
.ld-side-price { font-size: 29px; font-weight: 700; letter-spacing: -.6px; line-height: 1.2; }
.ld-sp-from { display: block; font-size: 12px; margin-bottom: 7px; letter-spacing: 0; }
.ld-sp-per { display: block; font-size: 13px; margin-top: 8px; font-weight: 400; letter-spacing: 0; }
.booking-card-help { font-size: 13px; line-height: 1.6; color: var(--text-muted); margin: 18px 0; }
.ld-book-btn { font-weight: 650; font-size: 14px; border-radius: 10px; min-height: 46px; }
.booking-venue { border: 1px solid var(--border); padding: 22px 24px; margin-top: 16px; border-radius: 14px; background: var(--surface); }
.booking-venue h3 { font-size: 12px; font-weight: 500; color: var(--text-muted); margin-bottom: 9px; }
.booking-venue-name { display: flex; align-items: center; justify-content: space-between; gap: 12px; font-size: 14px; font-weight: 600; line-height: 1.5; }
.booking-venue-name svg { flex-shrink: 0; color: var(--brand-ink, var(--brand)); }
.booking-venue p { font-size: 12px; line-height: 1.6; color: var(--text-muted); margin-top: 6px; }
.booking-directions { display: flex; align-items: center; gap: 7px; min-height: 44px; margin-top: 6px; font-size: 13px; color: var(--brand-ink, var(--brand)); }
.ld a:focus-visible, .ld button:focus-visible { outline: 2px solid var(--brand-ink, var(--brand)); outline-offset: 3px; }
@media(max-width:1000px) and (min-width:761px) {
  .ld-grid { grid-template-columns: minmax(0,1fr) 300px; gap: 22px; }
  .ld-side { padding: 20px; }
}
@media(max-width:760px) {
  .listing-heading { margin-bottom: 18px; }
  .listing-heading > .ld-tag { font-size: 12px; padding: 4px 10px; margin-bottom: 10px; }
  .listing-heading h1 { font-size: 25px; letter-spacing: -.5px; margin-bottom: 12px; }
  .listing-venue-link { font-size: 12px; }
  .ld-grid { grid-template-columns: minmax(0,1fr); gap: 22px; }
  .listing-gallery .ld-hero { height: auto; aspect-ratio: 4 / 3; max-height: 300px; }
  .listing-facts { gap: 18px; padding: 18px 0; }
  .listing-facts > span { font-size: 12px; gap: 5px; }
  .listing-facts svg { width: 17px; height: 17px; }
  .listing-about { padding-top: 20px; }
  .listing-about h2 { font-size: 19px; }
  .listing-book-card { padding: 20px; gap: 18px; margin-top: 20px; }
  .listing-book-copy h2 { font-size: 19px; }
  .listing-book-price strong { font-size: 20px; }
  .listing-book-action { gap: 10px; }
  .listing-book-action .ld-book-btn { padding-inline: 16px; }
  .listing-availability { padding: 18px 14px; margin-top: 12px; border-radius: 13px; }
  .listing-availability > .ld-h2 { font-size: 19px; }
  .listing-availability-help { font-size: 12px; margin-bottom: 16px; }
  .ld-intro .listing-availability { display: none; }
  .ld-booking .listing-gallery, .ld-booking .listing-facts, .ld-booking .listing-about,
  .ld-booking .listing-heading > .ld-tag, .ld-booking .listing-venue-link { display: none; }
  .ld-booking .listing-heading h1 { font-size: 20px; }
  .ld-intro .booking-card-title, .ld-intro .booking-card-help, .ld-intro .booking-jump { display: none; }
  .ld-intro .ld-side { display: none; }
  .ld-intro .booking-venue { padding: 20px; border-radius: 13px; }
  .ld-booking .listing-book-card { display: none; }
  .ld-booking :deep(.listing-related) { display: none; }
  .ld-booking .booking-card-title, .ld-booking .booking-card-help, .ld-booking .booking-jump, .ld-booking .booking-venue { display: none; }
  .ld-side { position: static; }
  .ld-booknow { border-top: 1px solid var(--border); box-shadow: 0 -3px 15px #0000000a; }
  .ld-booknow .ld-book-btn { font-size: 13px; padding-inline: 14px; }
}


/* Checkout reads as one itinerary and a clear choice of payment terms. */
.checkout-grid { align-items:start; margin-top:24px; gap:32px; }
.checkout-grid .ld-co-head { display:flex; align-items:center; gap:18px; margin:0 0 28px; }
.checkout-photo { width:88px; height:76px; object-fit:cover; border-radius:10px; flex-shrink:0; }
.checkout-grid .ld-co-head h1 { font-size:26px; letter-spacing:-.025em; line-height:1.25; font-weight:750; }
.checkout-grid .ld-co-venue { margin-top:9px; line-height:1.5; font-size:13px; font-weight:500; align-items:flex-start; }.checkout-grid .ld-co-venue svg { flex-shrink:0; margin-top:3px; }
.checkout-section { padding:24px 0; border-top:1px solid var(--border); }
.checkout-section-head { display:flex; align-items:center; justify-content:space-between; gap:12px; margin-bottom:16px; }
.checkout-section-head .ld-h2 { margin:0; font-size:18px; font-weight:700; line-height:1.4; }
.checkout-edit { background:none; border:0; color:var(--brand-ink); min-height:40px; padding:6px 0 6px 8px; font:inherit; font-size:13px; font-weight:600; cursor:pointer; text-decoration:underline; text-underline-offset:3px; flex-shrink:0; }
.checkout-grid .ld-cart { padding:4px 18px; border-radius:12px; background:var(--surface); }
.checkout-grid .ld-cart-day { padding:16px 0; }.checkout-grid .ld-cart-dayhead { font-size:14px; font-weight:650; margin-bottom:8px; }.checkout-grid .ld-cart-row { padding:4px 0; min-height:40px; gap:16px; }.checkout-grid .ld-cart-l { flex-wrap:wrap; line-height:1.5; }.checkout-grid .ld-cart-p { font-variant-numeric:tabular-nums; font-size:15px; font-weight:700; }
.checkout-grid .ld-cart-x { width:36px; height:36px; color:var(--text-muted); background:none; }.checkout-grid .ld-cart-x:hover { color:var(--danger-ink); background:var(--danger-bg); }
.checkout-contact { display:grid; grid-template-columns:minmax(0,1fr) minmax(0,1.1fr); gap:24px; align-items:start; }
.checkout-grid .ld-who { padding:10px 0; border:0; border-radius:0; min-width:0; }.checkout-grid .ld-who-info { min-width:0; }.checkout-grid .ld-who-mail { overflow-wrap:anywhere; margin-top:5px; }.checkout-grid .ld-who-name { font-weight:650; }
.checkout-phone label { display:block; margin-bottom:8px; font-size:13px; font-weight:650; color:var(--text-secondary); }.checkout-grid .ld-phone { margin-bottom:0; }.checkout-grid .ld-phone-err { margin:8px 0 0; }.checkout-help { font-size:12px; line-height:1.5; color:var(--text-muted); margin:8px 0 0; }
.checkout-grid .ld-pay-help { margin:0 0 14px; font-size:13px; color:var(--text-muted); }
.checkout-grid .ld-pay-methods.wrap { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:12px; }
.checkout-grid .ld-pay-methods.wrap .ld-pay-opt { padding:18px 16px; justify-content:flex-start; align-items:flex-start; gap:12px; text-align:start; border-radius:12px; min-width:0; }
.checkout-grid .ld-pay-opt input { margin-top:2px; width:19px; height:19px; flex-basis:19px; }.checkout-pay-copy { display:flex; flex-direction:column; gap:9px; }.checkout-pay-copy strong { font-size:15px; font-weight:700; color:var(--text); }.checkout-pay-copy > span { font-size:13px; font-weight:400; line-height:1.5; color:var(--text-muted); }
.checkout-grid .ld-pay-opt.on { border-color:var(--brand); box-shadow:0 0 0 1px var(--brand); background:color-mix(in srgb,var(--brand) 7%,var(--surface)); }.checkout-grid .ld-pay-desc { margin:14px 0 0; border:0; padding:12px 0 0; background:none; border-radius:0; font-size:13px; }
.checkout-grid .checkout-total { margin-top:0; padding:24px; border-top:3px solid var(--brand); }.checkout-total-title { font-size:20px; font-weight:700; letter-spacing:-.02em; margin:0 0 22px; color:var(--text); }.checkout-total .ld-sum-h { text-transform:none; font-size:14px; letter-spacing:0; color:var(--text); margin:24px 0 12px; }.checkout-total .ld-bk-total { padding-top:16px; margin-top:16px; }.checkout-total .ld-promo { margin-top:20px; }.checkout-total .ld-promo-input { text-transform:none; }.checkout-total .ld-plan-amt { font-size:17px; }.checkout-total .ld-plan-row { flex-wrap:wrap; }.checkout-total .ld-book-btn { margin-top:18px; }
@media(max-width:1060px) { .checkout-contact { grid-template-columns:minmax(0,1fr); gap:12px; }.checkout-grid { gap:24px; } }
@media(max-width:760px) { .ld-checkout .checkout-grid { gap:8px; margin-top:20px; }.ld-checkout .checkout-grid .ld-co-head { display:flex; align-items:flex-start; gap:12px; margin-bottom:22px; }.checkout-grid .ld-co-head h1 { font-size:21px; }.checkout-photo { width:64px; height:64px; }.checkout-grid .ld-co-venue { font-size:12px; margin-top:6px; }.checkout-section { padding:20px 0; }.checkout-section-head { gap:8px; }.checkout-section-head .ld-h2 { font-size:17px; }.checkout-edit { font-size:12px; }.checkout-grid .ld-cart { padding:2px 12px; }.checkout-grid .ld-cart-row { gap:8px; }.checkout-grid .ld-cart-l { font-size:13px; gap:5px; }.checkout-grid .ld-cart-p { font-size:14px; }.checkout-grid .ld-cart-r { gap:2px; }.checkout-grid .ld-cart-x { width:32px; }.checkout-grid .ld-pay-methods.wrap { grid-template-columns:minmax(0,1fr); }.checkout-grid .ld-pay-methods.wrap .ld-pay-opt { padding:16px; }.checkout-grid .checkout-total { padding:20px; }.checkout-grid .checkout-total .ld-map-btn { display:flex; } }

.ld-slot-jump{width:100%;border:1px solid transparent;color:var(--brand-on,#fff);background:var(--brand,#1a6aff);font:inherit;font-weight:650;cursor:pointer;min-height:48px}.ld-slot-jump:hover{filter:brightness(.96)}
</style>

<style scoped>
.ld-last-minute{display:block;color:var(--brand-ink,#2164ef);background:color-mix(in srgb,var(--brand-ink,#2164ef) 12%,var(--surface,#fff));font-size:11px;line-height:1.5;padding:3px 5px;border-radius:4px;margin:5px 0;font-weight:600}

/* Keep the date grid in view when stepping into the booking flow. */
.ld-booking .listing-gallery, .ld-booking .listing-facts, .ld-booking .listing-about { display:none; }
.ld-booking .ld-backdetails { display:inline-flex; align-items:center; gap:6px; color:var(--brand-ink); font-weight:650; padding:0; min-height:38px; margin:0 0 8px; border:0; background:none; cursor:pointer; }
.ld-booking .empty-hint { margin-top:16px; border:1px dashed var(--border-strong); padding:22px; color:var(--text-secondary); border-radius:14px; line-height:1.6; font-size:14px; }
.ld-booking .empty-hint svg { color:var(--brand-ink); }
.ld-booking .empty-hint p { margin:10px 0 0; }
.ld-booking .ld-side-sel { border-color:color-mix(in srgb,var(--brand) 28%,var(--border)); }
.ld-booking .ld-slot-option:not(.adjustable) .ld-slot { justify-content:center; }
.ld-booking .ld-slot-option .ld-slot-meta { margin-block-start:auto; padding-block-start:6px; }
@media (max-width:900px) { .ld-booking .empty-cart { display:none; } }
.ld-booking .listing-availability { margin-top:0; }
.ld-booking .ld-count-hint { background:var(--brand-tint); color:var(--brand-ink); border-radius:10px; padding:10px 14px; font-weight:600; }
.ld-booking .listing-availability .ld-slot { border-color:var(--border); background:var(--surface); }
.ld-booking .listing-availability .ld-slot.taken { background:var(--bg); }
.ld-booking .listing-availability .ld-slot.on { background:var(--brand); border-color:var(--brand); }
.ld-booking .ld-count-controls button { height:44px; }
.ld-booking .ld-slot:not(.on) .ld-slot-left { background:var(--success-bg); color:var(--success-ink); padding:2px 7px; border-radius:6px; }
.ld-booking .ld-slot:not(.on) .ld-slot-choice { border-color:var(--border-strong); border-radius:6px; }
.ld-booking .ld-slot.on :is(.ld-slot-sun,.ld-slot-time,.ld-slot-endt,.ld-slot-price,.ld-slot-left,.ld-slot-discount) { color:var(--brand-on,#fff); }
.ld-checkout .checkout-section-head h2 { display:flex; align-items:center; gap:8px; min-width:0; }
.ld-checkout .checkout-section-head h2 svg { color:var(--brand-ink); flex:none; }
.ld-checkout .checkout-section { background:var(--surface); border:1px solid var(--border); border-radius:18px; padding:clamp(14px,2vw,24px); margin:0 0 16px; }
.ld-checkout .ld-cart-row { flex-wrap:wrap; }
.ld-checkout .ld-cart-l { flex-wrap:wrap; }
.ld-checkout .checkout-section-head { flex-wrap:wrap; }
.ld-checkout .checkout-total { min-width:0; overflow-wrap:anywhere; }
.ld-checkout .checkout-grid .checkout-total .ld-map-btn { display:flex; }
.ld-checkout .payment-timer { display:flex; align-items:center; gap:6px; color:var(--brand-ink); font-size:13px; font-weight:700; margin:0 0 12px; font-variant-numeric:tabular-nums; }
.ld-booking .listing-availability .ld-err { background:var(--danger-bg); color:var(--danger-ink); margin:12px 0; border-radius:10px; padding:12px; }
@media (min-width: 901px) {
  .ld-booking .ld-side,.ld-checkout .ld-side { top:142px; }
}
@media (max-width: 480px) {
  .ld-booking .ld-side-action .ld-book-btn { font-size:13px; padding:12px 10px; }
  .ld-booking .ld-side-action .ld-bk-total>strong { font-size:15px; white-space:normal; }
}
</style>
