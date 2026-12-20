import test from 'node:test'
import assert from 'node:assert/strict'
import { canAccessPage } from '../src/lib/permissions.js'
import { searchFeatures } from '../src/lib/featureSearch.js'
import { exceptions, rateRows, percent } from '../src/lib/commercialTerms.js'

const rates = {
  marketplace: { rate: 12.5, source: 'city' },
  website: { rate: 9.75, source: 'venue' },
  collection: { rate: 5, source: 'business' },
  offline: { rate: 0, source: 'no_fee' },
}
const waived = { name: 'Court 1', rates: { ...rates, marketplace: { rate: 0, source: 'listing' } } }
const siteOnly = { name: 'Court 2', rates: { ...rates, website: { rate: 9.75, source: 'listing' } } }
const venue = {
  city: 'Doha', country: 'Qatar',
  bookings: { rates, items: [waived, siteOnly, { name: 'Court 3', rates }] },
  memberships: { rates: { ...rates, marketplace: { rate: 8, source: 'country' } }, items: [waived] },
  event: { rate: 7.25, source: 'global' },
}

test('shows the actual source of each channel, including a 0% exception', () => {
  const rows = rateRows(venue,'bookings',waived)
  assert.deepEqual(rows.map(r => r.rate), ['0%','9.75%','5%','0%'])
  assert.deepEqual(rows.map(r => r.source), ['Listing exception','Venue exception','Business exception','No commission'])
  assert.equal(rows[0].inherited, 'City · Doha · 12.5%')
  assert.equal(percent(null),'—')
  assert.deepEqual(exceptions(venue,'bookings'), [waived,siteOnly])
})

test('membership prices inherit from membership rates and can have separate exceptions', () => {
  const rows = rateRows(venue,'memberships',waived)
  assert.equal(rows[0].source,'Membership exception')
  assert.equal(rows[0].inherited,'Country · Qatar · 8%')
  assert.equal(rateRows(venue,'memberships')[0].rate,'8%')
})

test('venue bookings and player fees stay separate and website exceptions do not affect events', () => {
  const rows = rateRows(venue,'events',waived)
  assert.deepEqual(rows.map(r => r.rate),['0%','7.25%'])
  assert.equal(rows[1].source,'Platform default')
  assert.deepEqual(exceptions(venue,'events'),[waived])
})

test('only providers with payment or wallet visibility can find and open the page', () => {
  for (const [role, overrides, allowed] of [
    ['provider_admin', null, true], ['facility_admin',null,true], ['super_admin',null,false],
    ['platform_staff',null,false], ['junior_employee',null,false],
    ['facility_admin',{ revoke:['view_payments'] },false],
    ['facility_admin',{ revoke:['view_payments'],grant:['view_wallet'] },true],
  ]) {
    assert.equal(canAccessPage('/commercial-terms',role,overrides),allowed,role)
    const matches = searchFeatures('commercial terms',{role,overrides,providerScoped:true})
    assert.equal(matches.some(row => row.to === '/commercial-terms'),allowed,role)
  }
})
