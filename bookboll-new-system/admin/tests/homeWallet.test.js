import test from 'node:test'
import assert from 'node:assert/strict'
import { ref, computed, nextTick } from 'vue'
import { setupComponent } from './helpers/componentSetup.mjs'
import * as permissions from '../src/lib/permissions.js'
import { walletMoney } from '../src/lib/walletDirectory.js'

const owner = { id:'1', role:'provider_admin', status:'active', business_id:'7' }
const platform = { id:'2', role:'super_admin', status:'active' }
const data = { available_minor:24500, under_process_minor:1081, currency:'AUD', request_date:'2027-01-01', reason:null }

function mount(t, user, support = false) {
  const currentUser = ref(user)
  const requests = []
  const doc = new EventTarget()
  const original = globalThis.document
  globalThis.document = doc
  const { state, stop } = setupComponent('HomeWallet', {}, {
    '../lib/currentUser.js': { useCurrentUser: () => ({
      currentUser, isSuperAdmin:computed(() => currentUser.value?.role === 'super_admin'),
      isProviderScoped:computed(() => permissions.PROVIDER_ROLES.includes(currentUser.value?.role)),
      hasScopeRestriction:computed(() => !!currentUser.value?.assigned_location_ids?.length),
      can:cap => permissions.can(cap, currentUser.value?.role, currentUser.value?.custom_permissions),
    }) },
    '../lib/permissions.js': permissions,
    '../lib/businessSupport.js': { supportSession: () => support },
    '../lib/walletDirectory.js': { walletMoney },
    '../lib/api.js': { apiFetch: (path, {signal}) => new Promise(resolve => requests.push({path, signal, resolve})) },
  })
  t.after(() => {
    stop()
    if (original === undefined) delete globalThis.document
    else globalThis.document = original
  })
  return { state, requests, currentUser, doc, stop }
}

test('the card does not fetch balances for unrelated staff, scoped teams, invalid support or inactive accounts', async t => {
  const { state, currentUser, requests } = mount(t, null)
  for (const role of ['admin','country_admin','platform_staff','platform_viewer','data_room','facility_admin','provider_supervisor','staff']) {
    currentUser.value = { id:'3', role, status:'active', platform_scope_all:true }
    await nextTick()
    assert.equal(state.destination.value, null, role)
  }
  currentUser.value = { ...owner, role:'facility_admin', custom_permissions:{grant:['view_wallet']}, assigned_location_ids:[32] }
  await nextTick()
  currentUser.value = { ...owner, status:'inactive' }
  await nextTick()
  assert.equal(requests.length, 0)
  assert.equal(mount(t,owner,{ invalid:true }).requests.length, 0)
})

test('support only loads the selected business wallet after the matching owner is active', async t => {
  const support = { effective_user_id:1, business_id:7 }
  const { currentUser, requests, state } = mount(t, platform, support)
  for (const user of [{ ...owner, business_id:'8' }, { ...owner, id:'3' }]) {
    currentUser.value = user
    await nextTick()
  }
  assert.equal(requests.length, 0)
  currentUser.value = owner
  await nextTick()
  assert.equal(requests[0].path, '/admin/business-wallets/home')
  assert.equal(state.destination.value.path, '/payment-setup')
  assert.equal(state.destination.value.label, 'View wallet')
  requests[0].resolve({ success:true, data })
  await nextTick()
  assert.equal(state.summary.value.available_minor, 24500)
  currentUser.value = platform
  await nextTick()
  assert.equal(state.summary.value, null)
  assert.equal(state.destination.value, null)
  assert.equal(requests.length, 1)
})

test('provider request dates preserve the wallet calendar day, including across time zones', async t => {
  const { state, requests } = mount(t, owner)
  assert.equal(state.destination.value.path, '/payment-setup')
  assert.equal(requests[0].path, '/admin/business-wallets/home')
  requests[0].resolve({ success:true, data })
  await nextTick()
  assert.equal(state.state.value, 'ready')
  assert.equal(state.requestDate.value, '1 Jan 2027')
})

test('a superadmin never sees the previous provider or a late response', async t => {
  const { state, currentUser, requests } = mount(t, owner)
  currentUser.value = platform
  await nextTick()
  assert(requests[0].signal.aborted)
  assert.equal(state.destination.value.path, '/bookboll-balance')
  assert.equal(requests[1].path, '/admin/bookboll-balance/home')
  requests[1].resolve({ success:true, data:{ ...data, available_minor:0, request_date:null } })
  requests[0].resolve({ success:true, data })
  await nextTick()
  assert.equal(state.summary.value.available_minor, 0)
  assert.equal(state.requestDate.value, null)
  currentUser.value = null
  await nextTick()
  assert.equal(state.summary.value, null)
  assert.equal(state.state.value, 'hidden')
})

test('a failed or incomplete balance never masquerades as zero and a denial hides the card', async t => {
  const { state, currentUser, requests } = mount(t, owner)
  requests[0].resolve({success:true, data:{ ...data, available_minor:null }})
  await nextTick()
  assert.equal(state.state.value,'error')
  assert.equal(state.summary.value,null)
  currentUser.value = { ...owner, business_id:'8' }
  await nextTick()
  requests[1].resolve({ success:false, status:403 })
  await nextTick()
  assert.equal(state.state.value,'hidden')
  assert.equal(requests.length,2)
})

test('a manager with wallet access loses the summary when permission is removed', async t => {
  const { state, currentUser, requests } = mount(t, { ...owner, role:'facility_admin', custom_permissions:{grant:['view_wallet']} })
  assert.equal(requests[0].path, '/admin/business-wallets/home')
  requests[0].resolve({ success:true, data })
  await nextTick()
  assert(state.summary.value)
  currentUser.value.custom_permissions.grant = []
  await nextTick()
  assert.equal(state.summary.value, null)
  assert.equal(state.state.value,'hidden')
})
