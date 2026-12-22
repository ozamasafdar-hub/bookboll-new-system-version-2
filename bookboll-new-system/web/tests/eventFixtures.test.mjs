import test from 'node:test'
import assert from 'node:assert/strict'
import {
  courts, game, largeCheckout, parallelGames, playerPayments, policy,
  providerPayment, staffRoles, weekend,
} from '../src/events/preview/fixtures.js'

test('A–F cover six units but a weekend guest attends four time windows', () => {
  assert.deepEqual(courts.map(row => row.id), ['A', 'B', 'C', 'D', 'E', 'F'])
  assert.equal(weekend.access, 'private-free')
  assert.deepEqual(weekend.windows.map(row => row.bookingIds.length), [2, 1, 2, 1])
  const units = weekend.windows.flatMap(({ date, hour, bookingIds }) => {
    const matches = courts.filter(row => row.date === date && row.hour === hour)
    assert.deepEqual(matches.map(row => row.bookingId), bookingIds)
    assert.equal(new Set(matches.map(row => row.court)).size, matches.length)
    return bookingIds
  })
  assert.equal(new Set(units).size, 6)
})

test('Friday football sells one place for the whole schedule. Parallel games stay separate', () => {
  assert.equal(game.checkoutReference, weekend.checkoutReference)
  assert.equal(game.policyVersion, 3)
  assert.equal(policy.collection, 'full-online')
  assert.equal(game.price, 5000)
  assert.deepEqual(game.bookings.map(row => row.hour), [18, 19])
  const units = game.bookings.map(row => courts.find(unit => unit.bookingId === row.bookingId))
  assert.ok(units.every(unit => unit.date === game.date))
  assert.equal(Math.min(...units.map(unit => unit.capacity)), game.capacity)
  assert.deepEqual(parallelGames.map(event => event.price), [3000, 5000, 4000])
  assert.equal(new Set(parallelGames.map(event => event.id)).size, 3)
  assert.deepEqual(parallelGames.map(event => event.bookingId), courts.slice(0, 3).map(row => row.bookingId))
  assert.equal(parallelGames[1].access, 'private-paid')
})

test('large order has 100 distinct reservations, four explainable exclusions and a transferred owner', () => {
  const units = largeCheckout.bookings
  assert.equal(new Set(units.map(row => row.bookingId)).size, 100)
  const eligible = units.filter(row => row.ownerId === largeCheckout.ownerId && row.status === 'confirmed')
  assert.equal(eligible.length, 96)
  assert.deepEqual(eligible, units.filter(row => !row.excludedReason))
  assert.deepEqual(units.map(row => row.excludedReason).filter(Boolean), ['cancelled', 'pending', 'transferred', 'blocked'])
})

test('one fee per payer and one pending provider payment for both paid booking lines', () => {
  let outstanding = 40000
  let pending = 0
  for (const row of playerPayments) {
    assert.equal(row.before, outstanding)
    assert.equal(row.paid, game.price)
    assert.equal(row.fee, row.paid * policy.feeBasisPoints / 10000)
    assert.equal(row.fee + row.applied + row.pendingCredit, row.paid)
    outstanding -= row.applied
    pending += row.pendingCredit
    assert.equal(row.after, outstanding)
  }
  assert.equal(outstanding, 0)
  assert.equal(pending, 5000)
  const ninth = playerPayments.find(row => row.id === providerPayment.id)
  assert.equal(ninth.pendingCredit, 500)
  assert.equal(ninth.applied, providerPayment.total)
  assert.equal(providerPayment.fees, 0)
  assert.equal(providerPayment.status, 'processing')
  assert.deepEqual(providerPayment.lines.map(line => line.id), game.bookings.map(row => row.id))
  assert.deepEqual(providerPayment.lines.map(line => line.applied), [1500, 2500])
  assert.ok(providerPayment.lines.every(line => line.before === line.applied && line.after === 0))
  assert.equal(providerPayment.lines.reduce((sum, line) => sum + line.applied, 0), ninth.applied)
  for (const key of ['pendingCredit', 'fee', 'paid']) assert.equal(key in providerPayment, false)
})

test('staff examples distinguish venue scope from permissions and local edits cannot corrupt fixtures', () => {
  assert.notEqual(staffRoles.unrelated.providerId, providerPayment.providerId)
  assert.deepEqual(staffRoles.unrelated.permissions, staffRoles.owner.permissions)
  assert.equal(staffRoles.reception.permissions.includes('wallet'), false)
  assert.equal(staffRoles.finance.permissions.includes('attendance'), false)
  assert.throws(() => { weekend.windows[0].bookingIds.pop() }, TypeError)
  assert.throws(() => { providerPayment.lines[0].after = 10 }, TypeError)
})
