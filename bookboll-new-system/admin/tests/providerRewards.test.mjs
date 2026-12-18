import test from 'node:test'
import assert from 'node:assert/strict'
import { can, canAccessPage, PROVIDER_ROLES, PLATFORM_ROLES } from '../src/lib/permissions.js'
import { searchFeatures } from '../src/lib/featureSearch.js'

test('only provider teams can open or discover provider reward rules', () => {
  for (const role of [...PROVIDER_ROLES, ...PLATFORM_ROLES]) {
    const allowed = PROVIDER_ROLES.includes(role)
    assert.equal(canAccessPage('/provider-rewards', role), allowed, role)
    const results = searchFeatures('loyalty', { role, providerScoped: PROVIDER_ROLES.includes(role) })
    assert.equal(results.some(r => r.to === '/provider-rewards'), allowed, role)
  }
})
test('sensitive rewards grants stay within role limits', () => {
  const custom = {grant:['configure_rewards','adjust_points','pause_rewards','export_rewards']}
  for (const role of PROVIDER_ROLES) {
    assert.equal(can('configure_rewards',role), ['provider_admin','facility_admin'].includes(role))
    assert.equal(can('configure_rewards',role,custom), !['provider_viewer','staff'].includes(role))
    for (const key of custom.grant.slice(1)) {
      assert.equal(can(key,role), role==='provider_admin')
      assert.equal(can(key,role,custom), ['provider_admin','facility_admin'].includes(role))
    }
    assert.equal(canAccessPage('/provider-rewards',role,{revoke:['view_rewards']}),false)
  }
})
