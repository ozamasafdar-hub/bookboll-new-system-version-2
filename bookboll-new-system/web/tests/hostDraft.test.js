import test from 'node:test'
import assert from 'node:assert/strict'

test('refresh retains the venue, slots, hold deadline and payment choice without treating it as a new pick', async () => {
  const values = new Map()
  globalThis.sessionStorage = {
    getItem: key => values.get(key) ?? null,
    setItem: (key, value) => values.set(key, value),
    removeItem: key => values.delete(key),
  }
  try {
    const first = await import('../src/customer/hostDraft.js?before-refresh')
    const booking = { listingId:52, date:'2026-12-18', slots:[{start_time:'08:00',end_time:'09:00',price:300}], holdExpiresAt:1797598800000, paymentMethod:'deposit' }
    first.saveHostDraft({type:'game',step:5,basics:{title:'A saved game',max_players:10},savedGameBooking:booking})
    const refreshed = await import('../src/customer/hostDraft.js?after-refresh')
    assert.deepEqual(JSON.parse(JSON.stringify(refreshed.hostDraft.savedGameBooking)), booking)
    assert.equal(refreshed.hostDraft.basics.title, 'A saved game')
    assert.equal(refreshed.hostDraft.selectedCourtId, '')
    refreshed.clearHostDraft()
    assert.equal(refreshed.hostDraft.savedGameBooking, null)
    assert.equal(values.size, 0)
  } finally { delete globalThis.sessionStorage }
})
