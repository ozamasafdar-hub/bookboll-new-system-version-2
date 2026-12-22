// Synthetic preview scenarios only. Do not use these objects for authorization or quotes.
// Keep the originals unchanged when a prototype edits one of its local selections.
function fixture(value) {
  if (value && typeof value === 'object' && !Object.isFrozen(value)) {
    Object.values(value).forEach(fixture)
    Object.freeze(value)
  }
  return value
}

// Prices and ledger amounts throughout these examples are in QAR minor units.
export const policy = fixture({
  policyVersion: 3,
  collection: 'full-online',
  feeBasisPoints: 1000,
  processingPaidBy: 'bookboll',
  voluntaryRefund: 'none',
  imposedRefund: 'full-bookboll-credit',
})

const order = {
  ownerId: 11, venueId: 21, listingId: 31, providerId: 41,
  venue: 'Al Sadd', timezone: 'Asia/Qatar', currency: 'QAR',
  checkoutReference: 'CHK-01KH0000000000000000000001',
}

const friday = '2027-01-08'
const saturday = '2027-01-09'

function courtUnit(id, bookingId, date, hour, court) {
  return {
    id, bookingId, reference: `BKN-${bookingId}`, date, hour, court,
    durationMinutes: 60, capacity: 12, status: 'confirmed',
  }
}

export const courts = fixture([
  courtUnit('A', 101, friday, 18, 1),
  courtUnit('B', 103, friday, 18, 2),
  courtUnit('C', 102, friday, 19, 1),
  courtUnit('D', 104, saturday, 18, 1),
  courtUnit('E', 105, saturday, 18, 2),
  courtUnit('F', 106, saturday, 19, 1),
])

// Three alternative uses of the same checkout. Only the first offer spans two dates.
export const weekend = fixture({
  ...order, id: 'weekend', access: 'private-free', approval: 'manual',
  windows: [
    { date: friday, hour: 18, bookingIds: [101, 103] },
    { date: friday, hour: 19, bookingIds: [102] },
    { date: saturday, hour: 18, bookingIds: [104, 105] },
    { date: saturday, hour: 19, bookingIds: [106] },
  ],
})

export const game = fixture({
  ...order, id: 'football', name: 'Friday football', host: 'Omar', date: friday,
  policyVersion: policy.policyVersion, access: 'private-paid', price: 5000, capacity: 12,
  bookings: courts.filter(unit => ['A', 'C'].includes(unit.id)).map(unit => ({
    id: unit.reference, bookingId: unit.bookingId, hour: unit.hour, court: unit.court,
    durationMinutes: unit.durationMinutes,
  })),
})

export const parallelGames = fixture([
  { id: 'beginners', name: 'Beginners', bookingId: 101, price: 3000, access: 'public-paid', privateFree: 2 },
  { id: 'league', name: 'League practice', bookingId: 103, price: 5000, access: 'private-paid', privateFree: 0 },
  { id: 'open', name: 'Open play', bookingId: 102, price: 4000, access: 'public-paid', privateFree: 1 },
].map(event => ({ ...order, policyVersion: policy.policyVersion, date: friday, ...event })))

// Put exclusions on different pages. A transferred reservation stays confirmed for its new owner.
const excluded = { 202: 'cancelled', 227: 'pending', 252: 'transferred', 299: 'blocked' }
export const largeCheckout = fixture({
  ...order, checkoutReference: 'CHK-01KH0000000000000000000003',
  bookings: Array.from({ length: 100 }, (_, index) => {
    const bookingId = 201 + index
    const reason = excluded[bookingId] ?? null
    const date = `2027-02-${String(1 + Math.floor(index / 4)).padStart(2, '0')}`
    return {
      ...courtUnit(`unit-${bookingId}`, bookingId, date, 18 + index % 4, 1),
      ownerId: reason === 'transferred' ? 12 : order.ownerId,
      status: reason === 'transferred' ? 'confirmed' : reason ?? 'confirmed',
      excludedReason: reason,
    }
  }),
})

export const staffRoles = fixture({
  reception: { providerId: 41, permissions: ['booking', 'attendance'] },
  finance: { providerId: 41, permissions: ['booking', 'wallet'] },
  owner: { providerId: 41, permissions: ['booking', 'attendance', 'wallet'] },
  unrelated: { providerId: 42, permissions: ['booking', 'attendance', 'wallet'] },
  platform: { providerId: null, permissions: ['platform-balance', 'moderation'] },
  support: { providerId: 41, permissions: ['booking'] },
})

// Sections 10–12. A QAR 100 deposit left QAR 400 due. The last three payments
// illustrate no surplus, partial surplus and a fully covered venue respectively.
export const playerPayments = fixture([
  ...Array.from({ length: 8 }, (_, index) => ({
    before: 40000 - index * 4500, applied: 4500, after: 35500 - index * 4500, pendingCredit: 0,
  })),
  { before: 4000, applied: 4000, after: 0, pendingCredit: 500 },
  { before: 0, applied: 0, after: 0, pendingCredit: 4500 },
].map((payment, index) => ({
  id: `PAY-${String(index + 1).padStart(3, '0')}`,
  gameId: game.id, policyVersion: policy.policyVersion, currency: 'QAR',
  paid: 5000, fee: 500, ...payment,
})))

// Provider projection intentionally omits player billing, host credit and the event fee.
export const providerPayment = fixture({
  id: 'PAY-009', providerId: 41, currency: 'QAR', total: 4000, fees: 0,
  status: 'processing', payoutReference: null,
  lines: [
    { id: 'BKN-101', applied: 1500, before: 1500, after: 0 },
    { id: 'BKN-102', applied: 2500, before: 2500, after: 0 },
  ],
})
