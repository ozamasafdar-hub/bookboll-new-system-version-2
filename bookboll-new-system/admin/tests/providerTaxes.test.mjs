import test from 'node:test'
import assert from 'node:assert/strict'
import { CAP, CAP_INFO, can } from '../src/lib/permissions.js'

test('tax settings are provider-only and require a grant below owner level', () => {
  const cap = CAP.MANAGE_TAXES
  assert.equal(CAP_INFO[cap].side, 'provider')
  assert.equal(can(cap, 'provider_admin'), true)
  assert.equal(can(cap, 'provider_admin', { revoke: [cap] }), false)
  for (const role of ['facility_admin', 'provider_supervisor', 'staff']) {
    assert.equal(can(cap, role), false)
    assert.equal(can(cap, role, { grant: [cap] }), true)
  }
  for (const role of ['provider_viewer', 'guard', 'platform_viewer', 'platform_staff', 'admin']) {
    assert.equal(can(cap, role, { grant: [cap] }), false)
  }
})
