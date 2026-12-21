import test from 'node:test'
import assert from 'node:assert/strict'
import * as vue from 'vue'
import * as permissions from '../src/lib/permissions.js'
import * as team from '../src/lib/businessTeam.js'
import * as types from '../src/lib/businessTypes.js'
import { usePagination } from '../src/lib/usePagination.js'
import { setupComponent } from './helpers/componentSetup.mjs'

function mountTeam(t, role = 'super_admin') {
  const writes = []
  const noop = () => {}
  const context = {
    currentUser: vue.ref({ id: 1 }), currentOwnerUserId: vue.ref(null), role: vue.ref(role),
    assignedCountryIds: vue.ref([]), assignedLocationIds: vue.ref([]),
    isCountryAdmin: vue.ref(false), loadUserContext: noop,
  }
  const { state, stop } = setupComponent('../pages/Team', {}, {
    vue: { ...vue, onMounted: noop },
    '../lib/permissions.js': permissions,
    '../lib/businessTeam.js': team,
    '../lib/businessTypes.js': types,
    '../lib/currentUser.js': { useCurrentUser: () => context },
    '../lib/usePagination.js': { usePagination },
    '../lib/api.js': { apiFetch: async (path, options = {}) => {
      if (options.method === 'PUT' || options.method === 'POST') writes.push({ path, ...options })
      return { success: true, data: {} }
    } },
  })
  t.after(stop)
  return { state, writes }
}

const account = { id: 17, full_name: 'Team member', email: 'member@example.test', status: 'active' }
const providerMember = { ...account, business_id: 44, owner_user_id: 5, role: 'staff' }

test('platform edits preserve existing restrictions and submit changed provider selections', async t => {
  const { state, writes } = mountTeam(t)
  state.openAdminEdit({ ...providerMember, assigned_location_ids: [4], assigned_listing_ids: [7], assigned_program_ids: [8] })
  state.adminForm.value.assigned_program_ids = [8, 9]
  await state.saveAdmin()
  assert.equal(writes.length, 1)
  const { path, body } = writes[0]
  assert.equal(path, '/admin/users/17')
  assert.deepEqual(body.assigned_location_ids, [4])
  assert.deepEqual(body.assigned_listing_ids, [7])
  assert.deepEqual(body.assigned_program_ids, [8, 9])
  assert.equal('owner_user_id' in body, false)
  assert.equal('platform_scope_all' in body, false)
})

test('the locked owner editor sends only contact information', async t => {
  const { state, writes } = mountTeam(t)
  state.openAdminEdit({ ...providerMember, role: 'provider_admin', owner_user_id: null })
  assert.ok(state.adminAccessWarning.value)
  state.adminForm.value.full_name = 'Updated owner'
  await state.saveAdmin()
  assert.deepEqual(writes[0].body, { name: 'Updated owner', email: account.email, phone: null })
})

test('existing country admins keep their scope and require a country, without exposing the legacy role on creation', async t => {
  const { state, writes } = mountTeam(t)
  state.openAdminNew()
  assert.equal(state.inviteRoles.value.includes('country_admin'), false)
  state.openAdminEdit({ ...account, role: 'country_admin', country_id: 3, assigned_country_ids: [], assigned_city_ids: [11] })
  assert.ok(state.inviteRoles.value.includes('country_admin'))
  assert.deepEqual(state.adminForm.value.assigned_country_ids, [3])
  state.adminForm.value.assigned_country_ids = []
  await state.saveAdmin()
  assert.equal(writes.length, 0)
  assert.match(state.formError.value, /country/)
  state.adminForm.value.assigned_country_ids = [3, 5]
  await state.saveAdmin()
  assert.equal(writes[0].body.role, 'country_admin')
  assert.equal(writes[0].body.platform_scope_all, false)
  assert.deepEqual(writes[0].body.assigned_country_ids, [3, 5])
  assert.deepEqual(writes[0].body.assigned_city_ids, [11])
  assert.equal(writes[0].body.country_id, 3)
  const limited = mountTeam(t, 'admin')
  limited.state.openAdminEdit({ ...account, role: 'country_admin', country_id: 3 })
  assert.equal(limited.state.showModal.value, false)
})

test('a new scope replaces legacy global access', async t => {
  const { state, writes } = mountTeam(t)
  state.openAdminEdit({ ...account, role: 'platform_staff', platform_scope_all: true, assigned_location_ids: [1] })
  state.adminForm.value.assigned_business_ids = [23]
  await state.saveAdmin()
  assert.equal(writes[0].body.platform_scope_all, false)
  assert.deepEqual(writes[0].body.assigned_location_ids, [])
  assert.deepEqual(writes[0].body.assigned_business_ids, [23])
})
