import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse, compileScript } from '@vue/compiler-sfc'
import { parse as parseJs } from '@babel/parser'
import * as vue from 'vue'
import * as booking from '../src/customer/booking.js'
import * as attempts from '../src/events/checkout/attempt.js'
import * as money from '../src/lib/money.js'
import * as slots from '../src/lib/slots.js'
import * as slotSelection from '../src/lib/slotSelection.js'

// Exercise the actual checkout setup with its I/O replaced. No live slots,
// customer accounts, booking endpoints or payment sessions are touched.
const source = readFileSync(new URL('../src/customer/pages/ListingDetail.vue', import.meta.url), 'utf8')
const compiled = compileScript(parse(source).descriptor, { id: 'payment-choice-test' }).content
let setupSource = compiled
for (const node of parseJs(compiled, { sourceType: 'module' }).program.body.slice().reverse()) {
  if (node.type === 'ImportDeclaration') {
    const replacements = node.specifiers.map(s => `const ${s.local.name} = imports[${JSON.stringify(node.source.value)}][${JSON.stringify(s.type === 'ImportDefaultSpecifier' ? 'default' : s.imported.name)}];`).join('\n')
    setupSource = setupSource.slice(0, node.start) + replacements + setupSource.slice(node.end)
  } else if (node.type === 'ExportDefaultDeclaration') {
    setupSource = setupSource.slice(0, node.start) + 'return ' + setupSource.slice(node.declaration.start)
  }
}
const componentFactory = new Function('imports', 'window', setupSource)
const options = { online_payment_enabled: true, deposit_enabled: true, deposit_percentage: 20, cash_on_arrival: true }

async function confirmAfterQuote(state) {
  await vue.nextTick()
  if (state.taxBusy.value) await new Promise(resolve => {
    const stop = vue.watch(state.taxBusy, busy => { if (!busy) { stop(); resolve() } })
  })
  return state.confirm()
}

function checkout(t, paymentOptions = options, {site = false, providerHasPayout = false, mobile = true, tax = null, api = {}, sessionStore = {}, query = {}, promo = {}} = {}) {
  const calls = []
  const scope = vue.effectScope()
  t.after(() => scope.stop())
  const noop = () => {}
  const route = vue.reactive({ params: { id: 'fixture' }, query, path: '/listings/fixture' })
  const session = {
    selectedCountry: vue.ref({ id: 1, iso_code: 'QA', currency_code: 'QAR' }),
    customer: vue.ref({ id: 'test-customer', full_name: 'Test Customer' }),
    isCustomer: vue.ref(true),
  }
  const modules = {
    vue: { ...vue, onMounted: noop, onBeforeUnmount: noop },
    'vue-router': { useRoute: () => route, useRouter: () => ({ push: noop }), onBeforeRouteLeave: noop },
    '../../lib/customerSession.js': session,
    '../../lib/brand.js': { isWhiteLabel: vue.ref(site) },
    '../../events/checkout/attempt.js': attempts,
    '../../customer/bookingSession.js': { checkoutSession: vue.ref(null), setCheckoutSession: noop, ...sessionStore },
    '../../customer/hostDraft.js': { hostDraft: {} },
    '../../customer/booking.js': booking,
    '../../lib/slots.js': slots,
    '../../lib/slotSelection.js': slotSelection,
    '../../lib/money.js': money,
    '../../customer/apiBooking.js': {
      quoteBookingTax: async () => ({ tax }),
      holdToken: () => 'test', PAY_MAP: { online: 'online_payment', deposit: 'deposit_remaining_on_arrival', cash: 'cash_on_arrival' },
      createCustomerBookingsMulti: async input => { calls.push(input); return { redirect: true } },
      ...api,
    },
    '../../lib/promocodes.js': { validatePromo: async () => { calls.push('promo'); return { ok: false, reason: 'Test' } }, ...promo },
  }
  const imports = new Proxy(modules, { get: (target, key) => target[key] || new Proxy({}, { get: () => noop }) })
  const state = scope.run(() => componentFactory(imports, { matchMedia: () => ({ matches: mobile }), scrollTo: noop }).setup({}, { expose: noop }))
  t.after(state.stopHoldTimer)
  state.data.value = { listing: { id: 'fixture', slot_duration: 60, listing_type: 'court' }, location: { id: 1, owner_user_id: 1 }, paymentOptions, providerHasPayout }
  state.selectedByDate.value = { '2026-10-13': [{ start_time: '10:00', end_time: '11:00', price: 125 }] }
  state.phone.value = '12345678'
  state.step.value = 2
  let focused = false
  state.paymentMethods.value = { scrollIntoView: noop, querySelector: () => ({ focus: () => { focused = true } }) }
  return { state, calls, focused: () => focused }
}

test('Book Now reveals availability without scrolling desktop and focuses the mobile picker', async t => {
  for (const mobile of [false, true]) {
    const { state, calls } = checkout(t, options, { mobile })
    state.selectedByDate.value = {}
    state.bookingOpen.value = false
    const actions = []
    state.bookingHeading.value = { scrollIntoView: () => actions.push('scroll'), focus: args => actions.push(args) }
    await state.openBooking()
    assert.equal(state.bookingOpen.value, true)
    assert.deepEqual(actions, mobile ? ['scroll', { preventScroll: true }] : [{ preventScroll: true }])
    assert.deepEqual(calls, [])
  }
})

test('checkout starts blank and blocks confirmation and promo requests until a choice is made', async t => {
  const { state, calls, focused } = checkout(t)
  await vue.nextTick()
  assert.equal(state.payMethod.value, '')
  assert.equal(state.paySplit.value, null)
  assert.equal(state.confirmLabel.value, 'Continue')
  await confirmAfterQuote(state)
  await vue.nextTick()
  assert.match(state.paymentError.value, /choose a payment method/i)
  assert.equal(focused(), true)
  assert.deepEqual(calls, [])
  await state.applyPromo()
  assert.deepEqual(calls, [])
})

test('a single available payment method is automatic and retains the simple checkout flow', async t => {
  const { state, calls } = checkout(t, { cash_on_arrival: true })
  await vue.nextTick()
  assert.deepEqual(state.plan.value.methods, ['cash'])
  assert.equal(state.payMethod.value, 'cash')
  assert.equal(state.paymentError.value, '')
  assert.equal(state.confirmLabel.value, 'Confirm booking')
  await confirmAfterQuote(state)
  assert.equal(calls[0].payment.method, 'cash')
})

test('explicit choices produce the correct breakdown and returning to checkout clears the choice', async t => {
  const { state } = checkout(t)
  await vue.nextTick()
  state.payMethod.value = 'online'
  await vue.nextTick()
  assert.equal(state.paySplit.value.online, 125)
  assert.equal(state.paySplit.value.arrival, 0)
  state.payMethod.value = 'deposit'
  await vue.nextTick()
  assert.equal(state.paySplit.value.online, 25)
  assert.equal(state.paySplit.value.arrival, 100)
  state.step.value = 1
  await vue.nextTick()
  state.step.value = 2
  await vue.nextTick()
  assert.equal(state.payMethod.value, '')
  assert.equal(state.paySplit.value, null)
})

test('a removed option is cleared when multiple alternatives remain', async t => {
  const { state } = checkout(t)
  await vue.nextTick()
  state.payMethod.value = 'online'
  await vue.nextTick()
  state.data.value.paymentOptions = { cash_on_arrival: true, deposit_enabled: true, deposit_percentage: 20 }
  await vue.nextTick()
  assert.equal(state.payMethod.value, '')
  assert.equal(state.paySplit.value, null)
})

test('an automatic single method is cleared if more choices become available', async t => {
  const { state } = checkout(t, { online_payment_enabled: true })
  await vue.nextTick()
  assert.equal(state.payMethod.value, 'online')
  state.data.value.paymentOptions = options
  await vue.nextTick()
  assert.equal(state.payMethod.value, '')
  assert.equal(state.paySplit.value, null)
})

const adapterSource = readFileSync(new URL('../src/customer/apiBooking.js', import.meta.url), 'utf8').replace(
  "import { apiFetch, getCustomerToken, setCustomerToken } from '../lib/api.js'",
  `export const requests = [];
   const getCustomerToken = () => 'test-token';
   const setCustomerToken = () => {};
   const apiFetch = async (path, options) => { requests.push({ path, ...options }); return { success: false, message: 'Stopped by test adapter' } };`,
// The adapter is loaded as a data: URL, which has no base to resolve relative
// specifiers against — so every remaining ../lib/ import has to become absolute.
// Rewritten by pattern rather than by name: listing them one by one meant the
// next helper the adapter imported broke this file instead of its own.
).replace("import { trackBookingConversion } from '../lib/bookingConversions.js'", 'const trackBookingConversion = async () => false;')
 .replace(/'\.\.\/lib\/([A-Za-z0-9_.-]+\.js)'/g, (_, file) => JSON.stringify(new URL(`../src/lib/${file}`, import.meta.url).href))
const adapter = await import('data:text/javascript;base64,' + Buffer.from(adapterSource).toString('base64'))
const request = { listing: { id: 'fixture' }, location: { id: 1 }, selectionByDate: { '2026-10-13': [{ start_time: '10:00', end_time: '11:00' }] } }

test('booking adapter rejects missing and invalid methods before any network request', async () => {
  adapter.requests.length = 0
  for (const method of [undefined, null, '', 'unknown', 'toString']) {
    const result = await adapter.createCustomerBookingsMulti({ ...request, payment: method === undefined ? undefined : { method } })
    assert.match(result.error, /choose a payment method/i)
  }
  assert.deepEqual(adapter.requests, [])
})

test('booking adapter keeps the explicitly selected method in each request', async () => {
  adapter.requests.length = 0
  for (const method of ['online', 'deposit', 'cash']) {
    await adapter.createCustomerBookingsMulti({ ...request, payment: { method } })
    const sent = adapter.requests.at(-1)
    assert.equal(sent.body.payment_method, adapter.PAY_MAP[method])
    assert.equal(sent.path, method === 'cash' ? '/customer/bookings/create' : '/customer/payments/create-checkout-session')
  }
  assert.equal(adapter.requests.length, 3)
})

test('listing checkout applies points only to online payment and blocks expired quotes',async t=>{
  const {state:s,calls}=checkout(t)
  await vue.nextTick();s.payMethod.value='deposit';await vue.nextTick()
  s.rewardSelection.value={quoteId:'confirmed',points:2000,amount:20,expiresAt:Date.now()+60000}
  s.rewardsControl.value={validate:()=>true}
  assert.equal(s.chargeNow.value,5)
  assert.equal(s.paySplit.value.arrival,100)
  await confirmAfterQuote(s);assert.equal(calls[0].payment.rewards.quoteId,'confirmed')
  s.saving.value = false // simulate returning from the first redirect
  s.rewardsControl.value={validate:()=>false}
  await confirmAfterQuote(s);assert.equal(calls.length,1)
  assert.match(s.err.value,/refreshed points/)
})

test('booking adapter sends a rewards quote and points; expired proofs never reach payment',async()=>{
  adapter.requests.length=0
  const rewards={quoteId:'confirmed',points:2000,amount:20,share:9999,expiresAt:Date.now()+60000}
  await adapter.createCustomerBookingsMulti({...request,payment:{method:'deposit',rewards}})
  const body=adapter.requests[0].body
  assert.equal(body.loyalty_quote_id,'confirmed');assert.equal(body.loyalty_points,2000)
  assert.equal(body.loyalty_redeem,undefined);assert.equal(body.share,undefined)
  const rejected=await adapter.createCustomerBookingsMulti({...request,payment:{method:'deposit',rewards:{...rewards,expiresAt:Date.now()-1}}})
  assert.match(rejected.error,/expired/);assert.equal(adapter.requests.length,1)
})

test('own-site checkout honors the server deposit quote when site cash is disabled', async t => {
  for (const providerHasPayout of [false,true]) {
    const {state,calls} = checkout(t,{site_cash_enabled:false,site_deposit_enabled:true,site_deposit_percentage:11.1},{site:true,providerHasPayout})
    await vue.nextTick()
    assert.deepEqual(state.plan.value.methods,['deposit'])
    assert.equal(state.payMethod.value,'deposit')
    assert.equal(state.plan.value.depositPct,11.1)
    // 11.1% of 125.05 is 13.88. This asserted 13 while the split still used
    // Math.floor; readmeAlamgir required the server to move to minor-unit
    // rounding and the storefront to follow in the same release, so the number
    // beside the Pay button is the number Stripe takes. The own-site deposit is
    // now Bookboll's commission, so the floored version under-quoted the fee.
    assert.equal(state.paySplit.value.online,13.88)
    await confirmAfterQuote(state)
    assert.equal(calls[0].surface,'site')
    assert.equal(calls[0].payment.method,'deposit')
  }
})

test('own-site checkout honors server online availability and offers explicitly enabled methods', async t => {
  const po = {site_online_enabled:true,site_deposit_enabled:true,site_deposit_percentage:20,site_cash_enabled:true}
  const disconnected = checkout(t,po,{site:true})
  const connected = checkout(t,po,{site:true,providerHasPayout:true})
  await vue.nextTick()
  assert.deepEqual(disconnected.state.plan.value.methods,['deposit','cash'])
  assert.deepEqual(connected.state.plan.value.methods,['online','deposit','cash'])
  assert.equal(connected.state.payMethod.value,'')
  await confirmAfterQuote(connected.state)
  assert.deepEqual(connected.calls,[])
  connected.state.payMethod.value = 'online'
  await vue.nextTick()
  await confirmAfterQuote(connected.state)
  assert.equal(connected.calls[0].payment.method,'online')
})

test('own-site checkout uses its fixed deposit per slot without borrowing the marketplace amount', async t => {
 const po={site_online_enabled:true,site_deposit_enabled:true,site_deposit_percentage:0,site_deposit_amount:35,deposit_amount:100}
 for (const providerHasPayout of [false,true]) {
  const {state,calls}=checkout(t,po,{site:true,providerHasPayout})
  state.selectedByDate.value={'2026-10-13':[
   {start_time:'10:00',end_time:'11:00',price:125},
   {start_time:'11:00',end_time:'12:00',price:125},
  ]}
  await vue.nextTick()
  state.payMethod.value='deposit'
  await vue.nextTick()
  assert.equal(state.plan.value.depositAmount,35)
  assert.equal(state.paySplit.value.online,70)
  assert.equal(state.paySplit.value.arrival,state.payableTotal.value-70)
  await confirmAfterQuote(state)
  assert.equal(calls[0].surface,'site'); assert.equal(calls[0].payment.method,'deposit')
  if(providerHasPayout){
   state.payMethod.value='online'; await vue.nextTick()
   assert.equal(state.paySplit.value.online,state.payableTotal.value)
   assert.equal(state.paySplit.value.arrival,0)
  }
 }
})

test('missing and unusable own-site settings cannot book or acquire holds', async t => {
  for (const po of [null,{site_cash_enabled:false},{site_online_enabled:true},{site_deposit_enabled:true,site_deposit_percentage:0}]) {
    const {state,calls} = checkout(t,po,{site:true})
    await vue.nextTick()
    assert.deepEqual(state.plan.value.methods,[])
    assert.equal(state.payMethod.value,'')
    assert.equal(state.confirmLabel.value,'Booking unavailable')
    assert.match(state.paymentError.value,/contact the venue/i)
    await confirmAfterQuote(state)
    await state.goCheckout()
    const selection = JSON.stringify(state.selectedByDate.value)
    await state.toggleSlot({available:true,start_time:'12:00',end_time:'13:00',price:125})
    await state.addExtension({slot:{start_time:'12:00',end_time:'13:00',price:125}})
    assert.equal(JSON.stringify(state.selectedByDate.value),selection)
    assert.deepEqual(calls,[])
  }
})

test('configured own-site cash reaches booking creation and all other listings retain their guard', async t => {
  const {state,calls}=checkout(t,{site_cash_enabled:true},{site:true})
  await vue.nextTick()
  assert.deepEqual(state.plan.value.methods,['cash'])
  assert.equal(state.payMethod.value,'cash')
  await confirmAfterQuote(state)
  assert.equal(calls[0].siteCashEnabled,true)
  await adapter.createCustomerBookingsMulti({...request,...calls[0]})
  assert.equal(adapter.requests.at(-1).path,'/customer/bookings/create')
  assert.equal(adapter.requests.at(-1).body.surface,'site')
  assert.equal(adapter.requests.at(-1).body.payment_method,'cash_on_arrival')
  adapter.requests.length = 0
  const rejected = await adapter.createCustomerBookingsMulti({...request,surface:'site',payment:{method:'cash'}})
  assert.match(rejected.error,/Cash on arrival is unavailable/)
  assert.deepEqual(adapter.requests,[])
  for (const method of ['deposit','online']) {
    await adapter.createCustomerBookingsMulti({...request,surface:'site',payment:{method}})
    assert.equal(adapter.requests.at(-1).body.surface,'site')
    assert.equal(adapter.requests.at(-1).body.payment_method,adapter.PAY_MAP[method])
  }
})

test('fixed deposits on cheaper and higher-priced slots respect the cap and fee independently', async () => {
  const { paymentSplit } = await import('../src/customer/booking.js')
  assert.equal(paymentSplit('deposit', 30, 0, 50, 1, 'QAR', 7).online, 21)
  assert.equal(paymentSplit('deposit', 1000, 0, 50, 1, 'QAR', 7).online, 70)
  assert.equal(paymentSplit('deposit', 10.01, 85, 0, 1, 'QAR', 7).online, 7)
})

test('checkout adds the individually bounded deposits for a mixed-price booking', async t => {
  const { state } = checkout(t, { ...options, deposit_amount: 50, deposit_floor_pct: 7 })
  state.selectedByDate.value = { '2030-06-01': [
    {start_time:'10:00', end_time:'11:00', price:30},
    {start_time:'11:00', end_time:'12:00', price:100},
  ] }
  await vue.nextTick()
  state.payMethod.value = 'deposit'
  await vue.nextTick()
  assert.equal(state.paySplit.value.online, 71)
  assert.equal(state.paySplit.value.arrival, 59)
})

test('uses the server total and sends the reviewed tax fingerprint for checkout', async t => {
  const tax = { total_minor: 13125, added_minor: 625, online_minor: 13125, fingerprint: 'reviewed' }
  const {state, calls} = checkout(t, options, { tax })
  await vue.nextTick()
  state.payMethod.value = 'online'
  await vue.nextTick()
  await state.confirm()
  assert.equal(calls.length, 0)
  await confirmAfterQuote(state)
  assert.equal(state.chargeNow.value, 131.25)
  assert.equal(calls[0].payment.tax_fingerprint, 'reviewed')
})

const firstSlot = { start_time: '10:00', end_time: '11:00', available: true, price: 125, capacity: 6, spacesLeft: 4, slotCountLimit: 3 }
function picker(t, {site = false, api = {}, query} = {}) {
  const holds = [], releases = [], sessions = [], promos = []
  const paymentOptions = { deposit_enabled: true, deposit_amount: 30, site_deposit_enabled: true, site_deposit_amount: 30 }
  const { state, calls } = checkout(t, paymentOptions, {
    site, query,
    sessionStore: { setCheckoutSession: s => sessions.push(s), clearCheckoutSession: () => sessions.push(null) },
    promo: { validatePromo: async (_, input) => { promos.push(input); return { ok: false } } },
    api: {
      holdSlots: async (_, day, picks) => {
        holds.push({ day, picks })
        return { ok: true, expiresAt: new Date(Date.now() + 600_000).toISOString() }
      },
      releaseSlot: async (_, day, slot) => releases.push({ day, slot }),
      releaseHolds: async (_, day) => releases.push({ day }),
      loadDayAvailability: async () => ({ slots: [firstSlot] }),
      dayScheduleInfo: () => ({}),
      buildDaySlots: (_listing, day, data) => data.slots,
      ...api,
    },
  })
  state.step.value = 1
  state.selectedByDate.value = {}
  state.slots.value = [firstSlot]
  return { state, holds, releases, sessions, promos, calls }
}

test('both surfaces hold the exact count, quote deposits and preserve the same duration and add-ons', async t => {
  for (const site of [false, true]) {
    const { state: s, holds, sessions, promos, calls } = picker(t, {site})
    s.data.value.listing.show_slot_capacity = false
    s.data.value.addons = [{id: 7, price: 5}]
    s.addonQty.value = {7: 2}
    const tile = () => s.visibleSlots.value[0]
    assert.equal(tile().adjustable, false)
    await s.toggleSlot(tile())
    assert.equal(tile().adjustable, true)
    assert.equal(s.showSpacesLeft.value, false)
    await s.stepSlot(tile(), -1)
    await s.stepSlot(tile(), 1)
    await s.stepSlot(tile(), 1)
    await s.stepSlot(tile(), 1)
    assert.deepEqual(holds.map(h => h.picks[0].slot_count), [1, 2, 3])
    assert.equal(tile().remaining, 1)
    assert.equal(tile().limit, 3)
    assert.equal(s.fullQuote.value.totalSlots, 3)
    assert.equal(s.fullQuote.value.total, 385)
    assert.equal(s.fullQuote.value.totalMinutes, 60)
    assert.equal(sessions.at(-1).slotCount, 3)
    assert.equal(sessions.at(-1).selectionByDate[s.date.value][0].slot_count, 3)
    await s.stepSlot(tile(), -1)
    assert.equal(holds.at(-1).picks[0].slot_count, 2)
    await s.goCheckout()
    await vue.nextTick()
    assert.equal(s.step.value, 'review')
    assert.equal(s.fullQuote.value.perDay[0].lines[0].count, 2)
    assert.equal(s.fullQuote.value.perDay[0].subtotal, 250)
    await s.goCheckout()
    await vue.nextTick()
    assert.equal(s.step.value, 2)
    assert.equal(s.fullQuote.value.perDay[0].blocks[0].count, 2)
    assert.deepEqual(s.slotSubtotals.value, [135, 125])
    assert.equal(s.paySplit.value.online, 60)
    assert.equal(s.paySplit.value.arrival, 200)
    assert.equal(s.rewardsCheckout.value.slots[0].slot_count, 2)
    await s.applyPromo()
    assert.deepEqual(promos[0].slots, s.rewardsCheckout.value.slots)
    await confirmAfterQuote(s)
    assert.equal(calls[0].surface, site ? 'site' : 'marketplace')
    assert.equal(calls[0].selectionByDate[s.date.value][0].slot_count, 2)
  }
})

test('single-capacity times, exhausted capacity and event pickers do not offer more slots', async t => {
  for (const [changes, query] of [[{ capacity: 1, spacesLeft: 1 }], [{ spacesLeft: 1 }], [{ slotCountLimit: 1 }], [{}, {host: 'game'}]]) {
    const { state: s } = picker(t, { query })
    s.slots.value = [{ ...firstSlot, ...changes }]
    await s.toggleSlot(s.visibleSlots.value[0])
    assert.equal(s.visibleSlots.value[0].adjustable, false)
    await s.stepSlot(s.visibleSlots.value[0], 1)
    assert.equal(s.fullQuote.value.totalSlots, 1)
  }
})

test('failed or pending increments keep the previous hold, price and session intact', async t => {
  let finish
  const { state: s } = picker(t, { api: { holdSlots: () => new Promise(resolve => { finish = resolve }) } })
  s.selectedByDate.value = { [s.date.value]: [firstSlot] }
  const pending = s.stepSlot(s.visibleSlots.value[0], 1)
  assert.equal(s.selectionPending.value, true)
  await s.stepSlot(s.visibleSlots.value[0], 1)
  await s.goCheckout()
  assert.equal(s.step.value, 1)
  assert.equal(s.fullQuote.value.totalSlots, 2)
  finish({ok: false, reason: 'That slot was just taken.'})
  await pending
  assert.equal(s.fullQuote.value.totalSlots, 1)
  assert.equal(s.fullQuote.value.total, 125)
  assert.equal(s.selectionPending.value, false)
  assert.equal(s.err.value, 'That slot was just taken.')
})

test('overlap limits account for the peak number of copies and partial removal unlocks only its own time', async t => {
  const { state: s, releases } = picker(t)
  s.slots.value = [firstSlot, { ...firstSlot, start_time: '10:30', end_time: '11:30' },
    { ...firstSlot, start_time: '11:00', end_time: '12:00' }]
  s.selectedByDate.value = { [s.date.value]: [0,2].map(i => ({...s.slots.value[i], slot_count: 2})) }
  assert.equal(s.visibleSlots.value[1].limit, 2)
  await s.toggleSlot(s.visibleSlots.value[1])
  await s.stepSlot(s.visibleSlots.value[1], 1)
  assert.equal(s.visibleSlots.value[0].remaining, 0)
  assert.equal(s.visibleSlots.value[2].limit, 2)
  await s.toggleSlot(s.visibleSlots.value[1])
  assert.equal(releases.length, 1)
  assert.equal(releases[0].slot.start_time, '10:30')
  assert.equal(s.fullQuote.value.totalSlots, 4)
  assert.equal(s.visibleSlots.value[0].remaining, 2)
  await s.clearDay(s.date.value)
  assert.equal(s.fullQuote.value.totalSlots, 0)
  assert.equal(releases.length, 2)
})

test('one order cannot exceed 100 reservations across days', async t => {
  const { state: s } = picker(t)
  s.selectedByDate.value = { '2040-02-09': [{ ...firstSlot, slot_count: 98 }] }
  await s.toggleSlot(s.visibleSlots.value[0])
  assert.equal(s.visibleSlots.value[0].limit, 2)
  await s.stepSlot(s.visibleSlots.value[0], 1)
  await s.stepSlot(s.visibleSlots.value[0], 1)
  assert.equal(s.fullQuote.value.totalSlots, 100)
})

test('tax, cash, online and hold payloads keep player count and simultaneous slots separate', async () => {
  adapter.requests.length = 0
  const day = '2040-02-09'
  const pick = { ...firstSlot, slot_count: 2 }
  const input = { ...request, players: 3, selectionByDate: { [day]: [pick] } }
  await adapter.holdSlots(input.listing, day, [pick])
  assert.equal(adapter.requests[0].body.slot_count, 2)
  await adapter.quoteBookingTax({ ...input, payment: { method: 'deposit' } })
  for (const method of ['cash', 'online', 'deposit']) {
    await adapter.createCustomerBookingsMulti({ ...input, payment: { method } })
  }
  assert.equal(adapter.requests.length, 5)
  for (const req of adapter.requests.slice(1)) {
    assert.deepEqual(req.body.slots, [{ date: day, start_time: '10:00', end_time: '11:00', quantity: 3, slot_count: 2 }])
  }
})

test('extension rates apply independently to simultaneous bookings and player pricing', () => {
  const windows = [2, 3, 3].map((slot_count, i) => ({ slot_count, price: 100, start_time: `${10 + i}:00`, end_time: `${11 + i}:00` }))
  const q = booking.quoteBooking({ listing_type: 'per_person', extension_pricing: 'percent', extension_value: 20 }, windows, [], 2)
  assert.deepEqual(q.blocks[0].slotTotals, [200, 200, 160, 160, 200, 200, 200, 160])
  assert.equal(q.totalSlots, 8)
  assert.equal(q.totalMinutes, 180)
  assert.equal(q.savings, 120)
})
