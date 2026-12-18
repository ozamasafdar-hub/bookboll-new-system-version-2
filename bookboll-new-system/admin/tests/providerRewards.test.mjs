import test from 'node:test'
import assert from 'node:assert/strict'
import { canAccessPage, PROVIDER_ROLES, PLATFORM_ROLES } from '../src/lib/permissions.js'
import { searchFeatures } from '../src/lib/featureSearch.js'

test('only provider owners can open or discover provider reward rules', () => {
  for (const role of [...PROVIDER_ROLES, ...PLATFORM_ROLES]) {
    const allowed = role === 'provider_admin'
    assert.equal(canAccessPage('/provider-rewards', role), allowed, role)
    const results = searchFeatures('loyalty', { role, providerScoped: PROVIDER_ROLES.includes(role) })
    assert.equal(results.some(r => r.to === '/provider-rewards'), allowed, role)
  }
})
