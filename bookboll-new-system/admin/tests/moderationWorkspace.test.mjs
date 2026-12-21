import test from 'node:test'
import assert from 'node:assert/strict'
import * as vue from 'vue'
import { setupComponent } from './helpers/componentSetup.mjs'
import { CAP } from '../src/lib/permissions.js'
import { matchesCityGeo } from '../src/lib/geoFilter.js'
import { eventPaymentTerms } from '../src/lib/eventPayments.js'

async function moderation(t, { globalScope = false, viewOnly = false, event } = {}) {
  const { ref } = vue
  const { state, stop } = setupComponent('../pages/Moderation', {}, {
    vue: { ...vue, onMounted() {}, onUnmounted() {} },
    'vue-router': { useRoute: () => ({ query: { event } }) },
    '../lib/permissions.js': { CAP },
    '../lib/currentUser.js': { useCurrentUser: () => ({
      currentUser: ref({ platform_scope_all: globalScope }), isSuperAdmin: ref(false),
      can: cap => cap === CAP.VIEW_EVENTS || (!viewOnly && cap === CAP.MODERATE_EVENTS),
    }) },
    '../lib/jurisdiction.js': { useJurisdiction: () => ({
      isPlatformRole: ref(true), allowedLocationIds: ref(globalScope ? null : new Set([11])),
      jurisdictionCountryIds: ref(globalScope ? null : new Set([1])),
    }) },
    '../lib/referenceData.js': { loadReferenceData: async () => ({
      countries: [{ id: 1, name: 'Qatar' }, { id: 2, name: 'Canada' }],
      cities: [{ id: 10, country_id: 1, name: 'Doha' }, { id: 20, country_id: 2, name: 'Toronto' }],
      venues: [{ id: 11, name: 'Sports Club' }],
    }) },
    '../lib/geoFilter.js': { matchesCityGeo },
    '../lib/eventPayments.js': { eventPaymentTerms },
    '../lib/moderationEvents.js': { fetchEventModerationDashboard: async () => ({
      success: true, data: { games: [
        { id: 1, location_id: '11', city_id: '10', title: 'Doubles', moderation_status: 'flagged', payment_model_version: 2, payment_mode: 'deposit' },
        { id: 2, location_id: '12', city_id: '10' },
        { id: 3, city_id: '10' },
        { id: 4, city_id: '20' },
      ] },
    }) },
    '../lib/communityModeration.js': { fetchCommunityModerationDashboard: async () => ({
      success: true, data: { communities: [
        { id: 5, country_id: '1', city_id: '10', name: 'Tennis' },
        { id: 6, country_id: '2', city_id: '20', name: 'Padel' },
      ] },
    }) },
  })
  t.after(stop)
  await state.load()
  assert.equal(state.loadError.value, '')
  return state
}

const ids = state => state.entries.value.map(row => row.id)

test('numeric scope matches string venue and country IDs without including other venues in the same city', async t => {
  const state = await moderation(t, { event: '2' })
  assert.deepEqual(ids(state), [1, 3])
  assert.equal(state.detail.value, null)
  state.switchSection('communities')
  assert.deepEqual(ids(state), [5])
})

test('a global read-only staff member can review both queues and open a linked event', async t => {
  const state = await moderation(t, { globalScope: true, viewOnly: true, event: '1' })
  assert.equal(state.canModerate.value, false)
  assert.equal(state.detail.value.id, 1)
  assert.deepEqual(ids(state), [1, 2, 3, 4])
  state.closeDetail()
  state.switchSection('communities')
  assert.equal(state.loadError.value, '')
  assert.deepEqual(ids(state), [5, 6])
})

test('changing sections clears moderation status, search, location and payment filters', async t => {
  const state = await moderation(t)
  assert.equal(state.canModerate.value, true)
  state.tab.value = 'flagged'
  state.search.value = 'doubles'
  state.paymentMode.value = 'deposit'
  state.filterCountry.value = [1]
  state.filterCity.value = [10]
  assert.deepEqual(ids(state), [1])
  state.switchSection('communities')
  assert.equal(state.hasSearch.value, false)
  assert.equal(state.tab.value, 'all')
  assert.deepEqual(ids(state), [5])
  state.switchSection('events')
  assert.deepEqual(ids(state), [1, 3])
})
