import test from 'node:test'
import assert from 'node:assert/strict'
import { ref, computed, nextTick } from 'vue'
import { setupComponent } from './helpers/componentSetup.mjs'
import { homeDateLabel, homePeriods } from '../src/lib/homePeriods.js'
import * as permissions from '../src/lib/permissions.js'

function mount(t, actor, support = false) {
  const requests = []
  const currentUser = ref(actor)
  const role = computed(() => currentUser.value.role)
  const currentOverrides = computed(() => currentUser.value.custom_permissions)
  const can = cap => permissions.can(cap, role.value, currentOverrides.value)
  const { state, stop } = setupComponent('HomeAnalytics', {}, {
    '../lib/currentUser.js': { useCurrentUser: () => ({ currentUser, role, currentOverrides, can }) },
    '../lib/permissions.js': permissions,
    '../lib/businessSupport.js': { supportSession: () => support },
    '../lib/api.js': { apiFetch: (path, { query, signal }) => new Promise(resolve => requests.push({ path, query, section: query?.section, signal, resolve })) },
  })
  t.after(stop)
  return { state, currentUser, requests, tabs: () => state.cards.value.map(card => card.tab) }
}

test('staff without analytics access and roles without Home do not fetch home reports', t => {
  for (const role of ['staff', 'guard', 'provider_viewer', 'platform_staff', 'platform_viewer', 'data_room']) {
    const { tabs, requests } = mount(t, { role })
    assert.deepEqual(tabs(), [], role)
    assert.equal(requests.length, 0)
  }
})

test('scoped admins only use their aggregate dashboard', t => {
  const { tabs, requests } = mount(t, { role: 'country_admin', platform_scope_all: false })
  assert.deepEqual(tabs(), ['bookings'])
  assert.deepEqual(requests.map(r => r.path), ['/admin/data-room/analytics'])
})

test('platform, business, support and custom grants use only their analytics tabs', t => {
  const all = ['activity', 'customers', 'payments', 'fees', 'programs', 'events']
  const business = all.filter(tab => tab !== 'fees' && tab !== 'events')
  assert.deepEqual(mount(t, { role: 'super_admin' }).tabs(), all)
  assert.deepEqual(mount(t, { role: 'super_admin' }, true).tabs(), business)
  assert.deepEqual(mount(t, { role: 'provider_admin' }).tabs(), business)
  const { tabs, requests } = mount(t, { role: 'staff', custom_permissions: {
    grant: ['view_analytics'], revoke: ['view_payments', 'manage_customers'],
  } })
  assert.deepEqual(tabs(), ['activity', 'programs'])
  assert.deepEqual(requests.map(r => r.section), ['activity'])
})

test('a change of scope clears totals, discards in-flight responses and distinguishes zero from missing', async t => {
  const { currentUser, state, requests } = mount(t, { role: 'super_admin' })
  requests[0].resolve({ success: true, data: { activity: 56 } })
  await nextTick()
  assert.equal(state.totals.value.activity, '56')
  currentUser.value = { role: 'facility_admin', id: 12 }
  await nextTick()
  assert.equal(requests[1].signal.aborted, true)
  assert.deepEqual(state.totals.value, {})
  requests[1].resolve({ success: true, data: { payments: 100 } })
  requests[3].resolve({ success: true, data: { activity: 0 } })
  requests[4].resolve({ success: false })
  await nextTick()
  assert.equal(state.totals.value.activity, '0')
  assert.equal(state.totals.value.payments, '—')
  assert.equal(state.pending.value, 0)
})

test('event pages and reports stay with platform roles, including with custom provider grants', t => {
  const grants = { grant:['view_events','moderate_events','view_analytics'] }
  for (const role of permissions.PROVIDER_ROLES) {
    assert.equal(permissions.canAccessPage('/moderation', role, grants), false, role)
    assert.equal(mount(t, { role, custom_permissions:grants }).tabs().includes('events'), false, role)
  }
  assert.equal(permissions.canAccessPage('/moderation', 'super_admin'), true)
})

test('each period seeds the same inclusive dates on cards, requests and drill-downs', async t => {
  const {state, requests} = mount(t, {role:'super_admin'})
  state.period.value = {key:'custom',from:'2026-11-29',to:'2026-12-01'}
  await nextTick()
  assert.equal(requests.length, 6)
  assert.ok(requests.slice(0,3).every(r => r.signal.aborted))
  for (const r of requests.slice(3)) {
    assert.deepEqual(r.query, {section:r.section,from_date:'2026-11-29',to_date:'2026-12-01'})
  }
  for (const card of state.cards.value) {
    assert.deepEqual(state.reportLink(card), {path:'/dashboard',query:{tab:card.tab,from_date:'2026-11-29',to_date:'2026-12-01'}})
  }
  requests[2].resolve({success:true,data:{platform_fees_aud:{amount_minor:9999999,missing_count:0}}})
  await nextTick()
  assert.equal(state.totals.value.fees, undefined)
  requests[5].resolve({success:true,data:{fees:452,platform_fees_aud:{amount_minor:123456,missing_count:2}}})
  await nextTick()
  assert.equal(state.totals.value.fees,'AUD 1,234.56')
  assert.match(state.feeNote.value,/Partial.*2 unconverted/)
  state.period.value = homePeriods()[0]
  await nextTick()
  assert.deepEqual(requests.at(-1).query,{section:'fees'})
  assert.equal(state.feeNote.value,'')
  assert.equal(state.reportLink(state.cards.value[0]).query.from_date,undefined)
})

test('fee totals distinguish zero earned from fees without conversion evidence', t => {
  const {state} = mount(t,{role:'super_admin'})
  state.showFees({amount_minor:0, missing_count:0})
  assert.equal(state.totals.value.fees, 'AUD 0.00')
  state.showFees({amount_minor:null, missing_count:3})
  assert.equal(state.totals.value.fees, '—')
  assert.match(state.feeNote.value, /AUD/)
})

test('country analytics only receive aggregate dates', async t => {
  const { state,requests }=mount(t,{role:'country_admin',platform_scope_all:false})
  state.period.value={key:'custom',from:'2026-11-01',to:'2026-11-30'}
  await nextTick()
  assert.deepEqual(requests.at(-1).query,{from:'2026-11-01',to:'2026-11-30'})
  assert.deepEqual(state.reportLink(state.cards.value[0]).query,{from_date:'2026-11-01',to_date:'2026-11-30'})
})

test('calendar presets use local Mondays, complete prior periods and inclusive dates', () => {
  const bounds = date => homePeriods(date).map(p=>[p.from,p.to])
  assert.deepEqual(bounds(new Date(2026,0,1,0,5)), [
    ['',''],['2025-12-29','2026-01-01'],['2025-12-22','2025-12-28'],['2026-01-01','2026-01-01'],['2025-12-01','2025-12-31'],
  ])
  assert.deepEqual(bounds(new Date(2024,2,3,18))[1],['2024-02-26','2024-03-03'])
  assert.deepEqual(bounds(new Date(2024,2,4,18))[4],['2024-02-01','2024-02-29'])
  assert.equal(homeDateLabel('2026-12-21','2026-12-21',true),'21 Dec 2026')
  assert.equal(homeDateLabel('2025-12-29','2026-01-01',true),'29 Dec 2025 – 1 Jan 2026')
})
