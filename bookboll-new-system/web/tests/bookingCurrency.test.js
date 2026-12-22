/**
 * "Pay AED 100" on a Lahore booking.
 *
 * The confirmation panel takes its currency from whatever createCustomerBookingsMulti
 * hands back, and that used to be `location?.currency_override || 'AED'`. The override
 * is NULL for most venues — it only exists to override the country — so a Pakistani
 * venue fell straight through to the hardcoded dirhams, whichever country the visitor
 * had picked. The server has always returned the created rows with the currency it
 * actually charged in; nothing read it.
 *
 * So: the server's answer wins, the venue is the fallback, and an unknown currency
 * comes back EMPTY. A bare amount is honest; someone else's money is not.
 */

import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import * as vue from 'vue'
import { parse as parseJs } from '@babel/parser'
import { parse, compileScript } from '@vue/compiler-sfc'
import * as order from '../src/lib/bookingOrder.js'
import { renderToString } from '@vue/server-renderer'
import * as icons from 'lucide-vue-next'
import { createdBookingCurrency } from '../src/lib/bookingCurrency.js'

// ── Where the currency comes from ────────────────────────────────────────────

test('takes the currency the server priced the booking in', () => {
  const rows = [{ id: 1, currency: 'PKR' }, { id: 2, currency: 'PKR' }]

  assert.equal(createdBookingCurrency(rows, { currency_override: null }), 'PKR')
})

test('server currency beats the venue and the visitor alike', () => {
  // The exact shape of the bug: a Pakistani booking made from a Doha-set picker.
  const rows = [{ id: 1, currency: 'PKR' }]

  assert.equal(createdBookingCurrency(rows, { currency: 'QAR', currency_override: 'QAR' }), 'PKR')
})

test('falls back to the venue resolved currency before its nullable override', () => {
  // No rows (the Stripe redirect branch): the venue's resolved currency is next.
  assert.equal(createdBookingCurrency(null, { currency: 'PKR', currency_override: null }), 'PKR')
})

test('still honours an explicit venue override when the server said nothing', () => {
  assert.equal(createdBookingCurrency([], { currency: '', currency_override: 'USD' }), 'USD')
})

test('returns empty rather than guessing a currency', () => {
  for (const location of [null, undefined, {}, { currency: null, currency_override: null }]) {
    assert.equal(createdBookingCurrency(null, location), '', JSON.stringify(location))
  }
})

test('ignores rows that carry no currency instead of inventing one', () => {
  // `bookings` is sometimes a list of bare ids rather than objects.
  assert.equal(createdBookingCurrency([7, 8, 9], {}), '')
  assert.equal(createdBookingCurrency([{ id: 1 }, { id: 2, currency: 'PKR' }], {}), 'PKR')
})

test('never falls back to AED', () => {
  const guesses = [
    createdBookingCurrency(null, null),
    createdBookingCurrency([], {}),
    createdBookingCurrency([{ id: 1 }], { currency_override: null }),
  ]

  for (const value of guesses) assert.notEqual(value, 'AED')
})

// ── What the confirmation panel prints ───────────────────────────────────────

const source = readFileSync(new URL('../src/events/checkout/BookingConfirmation.vue', import.meta.url), 'utf8')
let code = compileScript(parse(source).descriptor, { id: 'confirmation-test', inlineTemplate: true }).content
// Compile the real component, injecting the order endpoint and stubbing unrelated
// app dependencies. Await the watcher's initial fetch before server rendering.
for (const node of parseJs(code, { sourceType: 'module' }).program.body.slice().reverse()) {
  if (node.type === 'ImportDeclaration') {
    const body = node.specifiers.map(s => 'const ' + s.local.name + '=imports[' + JSON.stringify(node.source.value)
      + ']?.[' + JSON.stringify(s.imported?.name || 'default') + '];').join('\n')
    code = code.slice(0, node.start) + body + code.slice(node.end)
  } else if (node.type === 'ExportDefaultDeclaration') code = code.slice(0, node.start) + 'return ' + code.slice(node.declaration.start)
}
const factory = new Function('imports', code)

async function renderSuccess({ perDay, total, currency, status = 'confirmed', method = 'cash' }) {
  const bookings = perDay.flatMap(({ date, blocks }) => blocks.flatMap(({ start, end, count = 1 }) =>
    Array.from({ length: count }, () => ({
      date, start_time: start, end_time: end, status, payment_method: method === 'cash' ? 'cash_on_arrival' : method,
      listing_id: 9, timezone: 'Asia/Qatar', payment_status: 'pending',
    }))))
  bookings.forEach((row, index) => Object.assign(row, {
    id: index + 1, booking_id: 'REF-' + (index + 1), currency: Array.isArray(currency) ? currency[index] : currency,
    total_price: total / bookings.length, due_amount: total / bookings.length,
  }))
  const component = factory({
    vue: { ...vue, watch: (sources, run) => vue.onServerPrefetch(() =>
      run(sources.map(source => typeof source === 'function' ? source() : source.value), [], () => {})) },
    'lucide-vue-next': icons,
    './CheckoutArt.vue': { default: { render: () => null } },
    '../../lib/bookingOrder.js': order,
    '../../lib/autoTranslate.js': { appLang: { value: 'en' } },
    '../../lib/brand.js': { activeBrand: vue.ref(null), isWhiteLabel: vue.ref(false) },
    '../../lib/embed.js': { isEmbedded: () => false },
    '../../lib/mobileApps.js': { appPromptContext: () => null },
    '../../lib/customerSession.js': { customer: vue.ref({ id: 7 }), isCustomer: vue.ref(true) },
    '../../customer/providerRewards.js': { useBookingRewards: () => () => '' },
    '../../lib/api.js': { apiFetch: async () => ({ success: true, data: { bookings, status } }) },
  })
  const app = vue.createSSRApp(component, { bookingIds: [1], listingId: 9 })
  app.component('RouterLink', { render: () => null })
  return renderToString(app)
}

test('the confirmation prints the currency the booking was made in', async () => {
  const html = await renderSuccess({
    method: 'cash', total: 100, currency: 'PKR',
    perDay: [{ date: '2026-10-24', blocks: [{ start: '08:00', end: '09:00' }] }],
  })

  assert.ok(html.includes('PKR'), 'expected PKR in the confirmation')
  assert.ok(!html.includes('AED'), 'the confirmation must not invent AED')
})

test('an unknown currency leaves the amount bare, not mislabelled', async () => {
  const html = await renderSuccess({
    method: 'cash', total: 100, currency: '',
    perDay: [{ date: '2026-10-24', blocks: [{ start: '08:00', end: '09:00' }] }],
  })

  assert.ok(html.includes('100'), 'the amount still shows')
  assert.ok(!html.includes('AED'), 'no currency is better than the wrong one')
})

test('cash confirmation ties simultaneous slots to the same time range', async () => {
  const html = await renderSuccess({
    method: 'cash', total: 300, currency: 'QAR',
    perDay: [{ date: '2026-10-24', blocks: [{ start: '08:00', end: '09:00', count: 3 }] }],
  })
  assert.match(html, /8:00 AM – 9:00 AM[^]*× 3/)
  assert.match(html, /QAR 300/)
  for (const ref of ['REF-1', 'REF-2', 'REF-3']) assert.ok(html.includes(ref))
})

test('one order shows each currency and venue time separately', async () => {
  const html = await renderSuccess({
    total: 300, currency: ['PKR', 'QAR'],
    perDay: [{ date: '2026-10-24', blocks: [{ start: '08:00', end: '09:00' }, { start: '11:00', end: '12:00' }] }],
  })
  assert.match(html, /PKR 150.00/)
  assert.match(html, /QAR 150.00/)
  assert.doesNotMatch(html, /(PKR|QAR) 300/)
  assert.match(html, /8:00 AM – 9:00 AM/)
  assert.match(html, /11:00 AM – 12:00 PM/)
  assert.match(html, /Asia\/Qatar/)
})

test('an unconfirmed cash request is never labelled confirmed or offered sharing', async () => {
  const html = await renderSuccess({
    status: 'pending', total: 300, currency: 'QAR',
    perDay: [{ date: '2026-10-24', blocks: [{ start: '08:00', end: '09:00' }] }],
  })
  assert.match(html, /Waiting for the venue/)
  assert.match(html, /Payment summary/)
  assert.match(html, /QAR 300/)
  assert.match(html, /Check status/)
  assert.doesNotMatch(html, /Share link|Book another|Confirmed|Pay again/)
})
