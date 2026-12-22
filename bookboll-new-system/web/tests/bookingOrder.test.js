import test from 'node:test'
import assert from 'node:assert/strict'
import { recoverBookingOrder, groupBookingTimes, scheduleMessage, venueTime } from '../src/lib/bookingOrder.js'

const row = (id, attrs = {}) => ({
  id, booking_id: 'PRIVATE-' + id, listing_id: 24, venue_id: 19, status: 'confirmed',
  listing: { name: 'Pitch 2' }, venue: { name: 'Club' }, timezone: 'Asia/Qatar',
  date: '2027-02-10', start_time: '10:00', end_time: '11:00',
  currency: 'QAR', total_price: '100', paid_amount: '20', booking_credit: 5, due_amount: '80',
  payment_status: 'deposit_paid', ...attrs,
})
const ok = data => ({ success: true, data })
const order = bookings => ok({ status: 'confirmed', checkout_reference: 'CHK-PRIVATE', bookings })

test('both routes recover all 100 units in one owner-scoped order, preserving dates, ids and balances', async () => {
  const bookings = Array.from({ length: 100 }, (_, i) => row(i + 1, { date: i < 2 ? '2027-02-09' : '2027-02-10' }))
  for (const sessionId of ['cs_test_paid', undefined]) {
    const calls = [], settled = []
    const result = await recoverBookingOrder({
      sessionId, bookingIds: sessionId ? '900,901' : [2], brandOwner: '103', listingId: '24',
      apiFetch: async (path, { query }) => {
        calls.push(path)
        assert.equal(query.brand_owner, '103')
        if (path === '/customer/bookings/order') {
          assert.equal(query.booking_id, 2)
          return order(bookings)
        }
        assert.equal(path, '/customer/payments/checkout-session/cs_test_paid')
        return ok({ status: 'completed', source: 'customer', booking_ids: [2, 3] })
      },
      onSettled: value => settled.push(value),
    })
    assert.equal(result.status, 'confirmed')
    assert.equal(result.rows.length, 100)
    assert.equal(result.rows[0].bookingRef, 'PRIVATE-1')
    assert.equal(result.rows[0].credit, 5)
    assert.equal(result.rows[0].paid, 20)
    assert.equal(result.rows[0].due, 80)
    assert.equal(result.rows[0].payment_status, 'partial')
    assert.deepEqual(groupBookingTimes(result.rows).map(group => group.units.length), [2, 98])
    assert.deepEqual(settled, sessionId ? [sessionId] : [])
    assert.equal(calls.length, sessionId ? 2 : 1)
  }
})

test('malformed, pending, expired and unrelated returns never fall back to query booking ids or release a draft', async () => {
  for (const [sessionId, payment, expected] of [
    [null, null, 'unknown'],
    ['', null, 'unknown'],
    [['cs_test_a', 'cs_test_b'], null, 'unknown'],
    ['../fake', null, 'unknown'],
    ['cs_test_p', { status: 'processing' }, 'pending'],
    ['cs_test_open', { status: 'cancelled', checkout_status: 'open' }, 'pending'],
    ['cs_test_expired', { status: 'cancelled', checkout_status: 'expired' }, 'expired'],
    ['cs_test_event', { status: 'completed', source: 'event', booking_ids: [1] }, 'unknown'],
  ]) {
    let calls = 0
    const result = await recoverBookingOrder({
      sessionId, bookingIds: '1', delay: async () => {},
      apiFetch: async path => {
        assert.ok(payment)
        assert.ok(path.startsWith('/customer/payments/checkout-session/'))
        calls++
        return ok(payment)
      },
      onSettled: () => assert.fail('unexpected release'),
    })
    assert.deepEqual(result, { status: expected })
    assert.equal(calls, payment?.status === 'processing' ? 4 : payment ? 1 : 0)
  }
})

test('account switch invalidates late verification before analytics or draft release', async () => {
  let current = true
  const result = await recoverBookingOrder({
    sessionId: 'cs_test_paid', isCurrent: () => current,
    apiFetch: async () => {
      current = false
      return ok({ status: 'completed', booking_ids: [1], conversion: {} })
    },
    trackBookingConversion: () => assert.fail('stale conversion'),
    onSettled: () => assert.fail('stale release'),
  })
  assert.deepEqual(result, { status: 'unknown' })
})

test('an order must include the requested booking, have distinct ids and match the current listing', async () => {
  for (const bookings of [[row(2)], [row(1), row(1)], [row(1, { listing_id: 3 })], []]) {
    const result = await recoverBookingOrder({ bookingIds: '1,2', listingId: 24, apiFetch: async () => order(bookings) })
    assert.deepEqual(result, { status: 'unknown' })
  }
})

test('schedule sharing uses only selected dates, public URLs and quantities, excluding private data', async () => {
  const { rows } = await recoverBookingOrder({
    bookingIds: '1', apiFetch: async () => order([row(1), row(2), row(3, { date: '2027-04-10' })]),
  })
  const base = 'https://example.test/platform/?checkout_session=cs_test_private&confirmed_booking=23#token'
  const message = scheduleMessage(rows.slice(0, 2), { base, slug: 'club' })
  assert.match(message, /10 Feb 2027 · 10:00 AM – 11:00 AM · Asia\/Qatar · ×2/)
  assert.match(message, /https:\/\/example.test\/platform\/listings\/24\?b=club$/)
  assert.doesNotMatch(message, /PRIVATE|23|payment|checkout|QAR|token|Apr/)
  assert.equal(scheduleMessage([{ ...rows[0], booking_status: 'cancelled' }], { base }), '')
  assert.equal(scheduleMessage([{ ...rows[0], payment_status: 'refunded' }], { base }), '')
  assert.equal(scheduleMessage([], { base }), '')
  assert.match(scheduleMessage(rows, { base, arabic: true }), /\/ar\/listings\/24$/)
  assert.match(venueTime({ start_time: '23:00', end_time: '00:00' }), /11:00 PM – 12:00 AM \(\+1\)/)
})
