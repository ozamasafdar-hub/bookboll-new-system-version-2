import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'
import { createMemoryHistory, createRouter } from 'vue-router'
import { mapCustomerBooking } from '../src/lib/customerBookingPresentation.js'
import { eventMarketplacePath, leaveEventMessage } from '../src/lib/customerTerms.js'
import { eventPaymentSummary } from '../src/lib/eventPayments.js'
import { paymentRef, walletRows } from '../src/lib/myWallet.js'

const read = file => readFileSync(new URL('../src/' + file, import.meta.url), 'utf8')

// Use the actual route table and guard, without app startup, page effects or network calls.
function routing({ provider = false, search = '' } = {}) {
  const main = read('main.js')
  const components = Object.fromEntries(
    [...main.matchAll(/^import (\w+) from '.*\/(\w+)\.vue'/gm)].map(([, id, name]) => [id, { name }])
  )
  const external = []
  const context = {
    ...components, URLSearchParams, createRouter, createWebHistory: createMemoryHistory,
    window: { location: { search, replace: url => external.push(url) } },
    isWhiteLabel: { value: provider }, brandShows: () => false, eventMarketplacePath,
    marketplaceUrl: path => 'https://marketplace.test' + path,
  }
  const embed = read('lib/embed.js').replace(/^export /gm, '')
  const modules = read('lib/brand.js').match(/function moduleForPath\([^]*?\n}/)[0]
  const customer = main.match(/^const customer = .+$/m)[0]
  const routes = main.slice(main.indexOf('const router = createRouter('), main.indexOf('installUnsavedGuards(router)'))
    .replace('import.meta.env.BASE_URL', "'/'")
  const router = runInNewContext([embed, modules, customer, routes, 'router'].join('\n'), context)
  return { router, external }
}

test('English and Arabic customer links resolve with original filter, payment and invite state', () => {
  const { router } = routing()
  const destinations = {
    '/listings/72': 'ListingDetail',
    '/thank-you?booking_ids=72,73': 'ThankYou',
    '/thank-you?checkout_session=cs_test_fixture': 'ThankYou',
    '/payment/cancel': 'PaymentCancelled',
    '/my-bookings': 'MyBookings',
    '/my-games': 'MyBookings',
    '/games': 'Games',
    '/games/match-4?chat=1#player=fixture': 'GameDetail',
    '/games/match-4?payment=success': 'GameDetail',
    '/games/match-4/requests': 'ManageRequests',
    '/host-game?community=3': 'HostGame',
    '/communities/3': 'CommunityDetail',
    '/tournaments/7': 'TournamentDetail',
    '/tournaments/7/requests': 'ManageRequests',
    '/my-credit-wallet?refund=9': 'CreditWallet',
    '/my-wallet?refund=9': 'CreditWallet',
    '/my-memberships': 'MyMemberships',
    '/claim-booking#token=fixture': 'ClaimBooking',
    '/pay-booking#token=fixture': 'SharedBookingPayment',
  }
  for (const prefix of ['', '/ar']) {
    for (const [url, page] of Object.entries(destinations)) {
      const route = router.resolve(prefix + url)
      assert.equal(route.fullPath, prefix + url)
      assert.equal(route.matched.at(-1).components.default.name, page, route.fullPath)
    }
    const documents = router.resolve(prefix + '/my-documents')
    assert.match(String(documents.matched.at(-1).components.default), /MyDocuments\.vue/)
  }
  assert.equal(router.resolve('/pass').matched.at(-1).redirect, '/my-memberships')
})

test('provider account remains scoped while event returns drop branding and preserve the private fragment', async () => {
  for (const prefix of ['', '/ar']) {
    const { router, external } = routing({ provider: true, search: '?b=club&preview=1' })
    await router.push(prefix + '/my-bookings')
    assert.equal(router.currentRoute.value.fullPath, prefix + '/my-bookings?b=club&preview=1')
    await router.push(prefix + '/games/match-4?payment=success&bid=6&preview=1#player=fixture')
    assert.deepEqual(external, ['https://marketplace.test' + prefix + '/games/match-4?payment=success#player=fixture'])
    assert.equal(router.currentRoute.value.path, prefix + '/my-bookings')
  }
})

test('account embed stays in account and cannot follow marketplace event links', async () => {
  const { router, external } = routing({ provider: true, search: '?embed=account' })
  await router.push('/ar/my-bookings')
  assert.equal(router.currentRoute.value.path, '/ar/my-bookings')
  await router.push('/ar/games/match-4#player=fixture')
  assert.equal(router.currentRoute.value.path, '/account')
  assert.deepEqual(external, [])
})

test('saved player terms and printed amounts win when the current event offer differs', () => {
  assert.equal(eventPaymentSummary({ charge: { ticketMode: 'stripe' }, price_per_person: 50 }), null)
  const source = read('customer/pages/GameDetail.vue')
  const summary = source.slice(source.indexOf('const paymentSummary = computed('), source.indexOf('const needsSpotPayment ='))
  const replay = paid => runInNewContext(summary + '\npaymentSummary.value', {
    computed: fn => ({ value: fn() }), eventPaymentSummary,
    game: { value: { payment_model_version: 2, payment_mode: 'full_online', currency: 'CAD', payment_summary: { onlineDue: 75 } } },
    myReq: { value: paid },
  })
  const deposit = Object.freeze({
    payment_status: 'paid', paid_mode: 'deposit', currency: 'QAR', amount_paid: '12.50', arrival_due: '37.50',
    leaving_terms: 'The deposit is non-refundable.',
  })
  const display = replay(deposit)
  assert.deepEqual([display.mode, display.currency, display.onlineDue, display.arrivalDue, display.leavingTerms],
    ['deposit', 'QAR', 12.5, 37.5, deposit.leaving_terms])
  assert.match(leaveEventMessage(deposit, 'full_online'), /lose your deposit/)
  const full = Object.freeze({ ...deposit, paid_mode: 'full_online', amount_paid: '50', arrival_due: '0',
    credit_deadline: '2027-01-01T20:00:00+03:00', leaving_terms: 'Full refund through 8 pm Doha time.' })
  const cutoff = Date.parse('2027-01-01T17:00:00Z')
  assert.equal(replay(full).leavingTerms, full.leaving_terms)
  for (const now of [cutoff - 1, cutoff]) assert.ok(leaveEventMessage(full, 'deposit', now).startsWith(full.leaving_terms))
  assert.match(leaveEventMessage(full, 'deposit', cutoff + 1), /deadline has passed/)
  assert.match(leaveEventMessage({ ...full, credit_deadline: null }, 'deposit', cutoff), /Check with Bookboll/)
})

test('old venue instalments, pending host earnings and returned refunds keep independent histories', () => {
  const booking = mapCustomerBooking({
    id: 42, booking_id: 'BKN_2026_12_00042', date: '2027-01-02', payment_status: 'deposit_paid',
    currency: 'QAR', commission_currency: 'AUD', total_price: '100', due_amount: '80',
    cancellation_terms: 'Cancel by Friday at 18:00.', payments: [{ type: 'deposit', status: 'paid' }],
  })
  assert.deepEqual([booking.bookingRef, booking.currency, booking.total, booking.due, booking.payment_status, booking.cancellationTerms],
    ['BKN_2026_12_00042', 'QAR', 100, 80, 'partial', 'Cancel by Friday at 18:00.'])
  const rows = walletRows([
    { id: 2, payment_id: 9, source_type: 'event_earnings', currency: 'QAR', amount_minor: 4500, state: 'pending', created_at: '2026-12-21' },
    { id: 1, payment_id: 8, source_type: 'refund_credit', currency: 'QAR', amount_minor: 5000, remaining_minor: 0,
      state: 'card_returned', bank_refunds: [{ status: 'succeeded', amount_minor: 5000 }], created_at: '2026-12-18' },
  ], 'QAR')
  assert.deepEqual(rows.map(row => [paymentRef(row.payment_id), row.info.label, row.info.available, row.info.returned]),
    [['PAY-000009', 'Pending', false, 0], ['PAY-000008', 'Returned to card', false, 5000]])
})

test('the document archive opens the original invoice and clears on sign-out', async () => {
  const source = read('customer/pages/MyDocuments.vue')
  const actions = source.slice(source.indexOf('const documents='), source.indexOf('async function revoke('))
  const invoice = Object.freeze({ id: 42, reference: 'INV-0042', total: 'QAR 100.00', available: true })
  const calls = [], opened = [], isCustomer = { value: true }
  const archive = runInNewContext(actions + '\n;({ documents, archive, load, original })', {
    isCustomer, ref: value => ({ value }),
    window: { location: { assign: url => opened.push(url) } },
    apiFetch: async (path, options) => {
      calls.push([path, options.method || 'GET', options.query?.archive])
      return { success: true, data: { items: [invoice], url: '/fixture/original-42' } }
    },
  })
  archive.archive.value = true
  await archive.load(true)
  assert.equal(archive.documents.value[0], invoice)
  await archive.original(invoice)
  assert.deepEqual(opened, ['/fixture/original-42'])
  isCustomer.value = false
  await archive.load(true)
  assert.equal(archive.documents.value.length, 0)
  assert.deepEqual(calls, [
    ['/customer/documents', 'GET', 1], ['/customer/documents/original/42', 'POST', undefined],
  ])
})

test('legacy event filters redirect to the unified account without losing the exact record', async () => {
  for (const prefix of ['', '/ar']) {
    const {router} = routing()
    await router.push(prefix + '/my-games?view=hosted&event=match-1#guest')
    assert.equal(router.currentRoute.value.path,prefix + '/my-bookings')
    assert.deepEqual({...router.currentRoute.value.query},{type:'events',role:'hosting',event:'match-1'})
    assert.equal(router.currentRoute.value.hash,'#guest')
  }
})
