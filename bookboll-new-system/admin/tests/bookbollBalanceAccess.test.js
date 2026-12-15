import test from 'node:test'
import assert from 'node:assert/strict'
import { can, canAccessPage, CAP } from '../src/lib/permissions.js'
import { searchFeatures } from '../src/lib/featureSearch.js'

test('refund access cannot be restored by old grants for provider roles', () => {
 const grants = { grant: [CAP.REFUND_CREDIT, CAP.REFUND_STRIPE] }
 for (const role of ['provider_admin','facility_admin','provider_supervisor','staff','provider_viewer','guard']) {
  assert.equal(can(CAP.REFUND_CREDIT,role,grants),false)
  assert.equal(can(CAP.REFUND_STRIPE,role,grants),false)
 }
 assert.equal(can(CAP.REFUND_CREDIT,'platform_staff'),true)
 for (const role of ['country_admin','platform_staff','platform_viewer','data_room']) {
  assert.equal(can(CAP.REFUND_STRIPE,role,grants),false)
 }
 for (const role of ['admin','super_admin']) assert.equal(can(CAP.REFUND_STRIPE,role),true)
})

test('company balance is discoverable only by superadmin, including with granted wallet capabilities', () => {
 for(const role of ['provider_admin','facility_admin','provider_viewer','platform_staff','country_admin','staff']) {
  const overrides={grant:[CAP.VIEW_WALLET,CAP.MANAGE_PAYOUTS]}
  assert.equal(canAccessPage('/bookboll-balance',role,overrides),false)
  assert.equal(canAccessPage('/bookboll-balance/transfers',role,overrides),false)
  assert.equal(searchFeatures('Bookboll balance',{role,overrides}).some(r=>r.to==='/bookboll-balance'),false)
 }
 assert.equal(canAccessPage('/bookboll-balance','super_admin'),true)
 assert.equal(searchFeatures('Bookboll balance',{role:'super_admin'})[0].to,'/bookboll-balance')
})
