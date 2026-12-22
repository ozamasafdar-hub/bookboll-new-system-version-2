import test from 'node:test'
import assert from 'node:assert/strict'
import { reviewDays } from '../src/events/checkout/review.js'
import { identifyAttempt, paymentOutcome } from '../src/events/checkout/attempt.js'
import { quoteBooking } from '../src/customer/booking.js'

function schedule(selections) {
  return reviewDays({ perDay:Object.entries(selections).map(([date, slots]) => {
    const quote = quoteBooking({ listing_type:'per_space', slot_duration:60 }, slots, [], 1)
    return { date, subtotal: quote.slotsTotal, lines: quote.blocks.flatMap(b => b.lines) }
  }) })
}
const time = (start, end, count = 1) => ({ start_time:start, end_time:end, price:100, slot_count:count })

test('review distinguishes simultaneous units from elapsed time and identifies real gaps and rollover', () => {
  const [day, next] = schedule({
    '2026-12-31':[time('18:00','19:00',2), time('19:00','20:00'), time('23:00','00:00')],
    '2027-01-01':[time('12:00','13:00')],
  })
  assert.deepEqual(day.lines.map(l => l.units.length), [2,1,1])
  assert.equal(day.subtotal,400)
  assert.deepEqual(day.lines.map(l => l.gap), [0,0,180])
  assert.equal(day.lines[2].overnight, true)
  assert.deepEqual(next.lines[0].units, [{number:5, amount:100}])
  assert.equal(next.lines[0].gap,0)
})

test('a full order preserves every individual price and a unique number across days', () => {
  const days = schedule(Object.fromEntries(Array.from({length:10}, (_,i) =>
    ['2027-01-' + String(i+1).padStart(2,'0'), [time('09:00','10:00',5), time('10:00','11:00',5)]])))
  const units = days.flatMap(d => d.lines.flatMap(l => l.units))
  assert.equal(new Set(units.map(u => u.number)).size,100)
  assert.equal(units.reduce((sum,u) => sum + u.amount,0),10000)
})

test('retry keeps an identical order key without persisting customer data', async () => {
  const body = { phone:'+97470000000', slots:[time('10:00','11:00',2)] }
  const first = await identifyAttempt(1, body)
  assert.equal(JSON.stringify(first).includes(body.phone),false)
  assert.equal((await identifyAttempt(1, structuredClone(body), first)).id,first.id)
  assert.notEqual((await identifyAttempt(2, body, first)).id,first.id)
  assert.notEqual((await identifyAttempt(1, {...body,slots:[time('10:00','11:00')]}, first)).id,first.id)
  assert.notEqual((await identifyAttempt(1, body, null)).id,first.id)
})

test('only a verified expiry can restart checkout and a racing payment always goes to verification', () => {
  for (const state of [null, {}, {status:'cancelled'}, {checkout_status:'expired'}]) assert.equal(paymentOutcome(state),'unknown')
  assert.equal(paymentOutcome({status:'cancelled',checkout_status:'open'}),'open')
  assert.equal(paymentOutcome({status:'cancelled',checkout_status:'expired'}),'retry')
  for (const status of ['completed','processing']) assert.equal(paymentOutcome({status,checkout_status:'expired'}),'verify')
})
