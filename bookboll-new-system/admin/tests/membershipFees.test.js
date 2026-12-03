import test from 'node:test'
import assert from 'node:assert/strict'
import { membershipFeePayload, membershipFeeRows } from '../src/lib/membershipFees.js'

const venue = { membership_fee_rates: { marketplace: 12, website: 8.5, offline: 4 } }

test('listing fees inherit per channel and preserve an explicit zero', () => {
  const form = { website_commission_rate: '0', offline_commission_rate: '2.25' }
  assert.deepEqual(membershipFeeRows(form, venue).map(row => row.effective), [12, 0, 2.25])
  form.website_commission_rate = ''
  assert.equal(membershipFeeRows(form, venue)[1].effective, 8.5)
  assert.equal(membershipFeeRows(form, null)[1].effective, null)
})

test('only changed overrides are sent by superadmins, including a return to inheritance', () => {
  const original = { marketplace_commission_rate: 10, website_commission_rate: 7, offline_commission_rate: null }
  const edit = { name: 'Summer camp', marketplace_commission_rate: '10.00', website_commission_rate: '', offline_commission_rate: '0', fee_rates: {}, fee_sources: {} }
  assert.deepEqual(membershipFeePayload({ ...edit }, original, true), { name: 'Summer camp', website_commission_rate: null, offline_commission_rate: 0 })
  assert.deepEqual(membershipFeePayload({ ...edit }, original, false), { name: 'Summer camp' })
})
