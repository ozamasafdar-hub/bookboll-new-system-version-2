import test from 'node:test'
import assert from 'node:assert/strict'
import * as vue from 'vue'
import { setupComponent } from './helpers/componentSetup.mjs'
import * as settings from '../src/lib/marketSettings.js'

function markets(t, api) {
  const { state, stop } = setupComponent('../pages/Countries', {}, {
    vue: { ...vue, onMounted() {}, onBeforeUnmount: handler => t.after(handler) },
    'vue-router': { useRoute: () => ({ query: {} }), useRouter: () => ({}) },
    '../lib/currentUser.js': { useCurrentUser: () => ({ isSuperAdmin: vue.ref(false), isCountryAdmin: vue.ref(true) }) },
    '../lib/marketSettings.js': settings,
    '../lib/geography.js': api,
  })
  t.after(stop)
  return state
}

test('market heading counts all matches across pages and ignores stale search results', async t => {
  const calls = []
  const state = markets(t, { fetchGeographyCountries: query => new Promise(done => calls.push({ query, done })) })
  const initial = state.load(2)
  state.marketView.value = 'overrides'
  await vue.nextTick()
  assert.equal(calls[1].query.view, 'overrides')
  assert.equal(calls[1].query.page, 1)
  calls[1].done({ success: true, data: { countries: [{ id: 42 }], pagination: { total: 31 } } })
  calls[0].done({ success: true, data: { countries: [], pagination: { total: 100 } } })
  await initial
  assert.equal(state.summary.value, '31 countries with overrides')
  assert.equal(state.countries.value[0].id, 42)
})

test('all transaction fee fields have distinct headings and local zero rates count as overrides', async t => {
  const state = markets(t, { fetchGeographyCities: async () => ({
    success: true, data: { cities: [
      { id: 1, name: 'Doha', settings: { overrides: { booking_collection: 0 } } },
      { id: 2, name: 'Lusail', settings: { overrides: { membership_collection: null } } },
    ] },
  }) })
  const labels = settings.BOOKING_FEE_FIELDS.map(({ key }) => {
    const { title, label } = state.feeHeadings[key]
    return title + ' ' + label
  })
  assert.equal(new Set(labels).size, settings.BOOKING_FEE_FIELDS.length)
  await state.ensureCities(8)
  state.cityViews.value[8] = 'overrides'
  assert.deepEqual(state.shownCities(8).map(city => city.id), [1])
  assert.equal(state.overrideLabel(state.shownCities(8)[0].settings), '1 override')
})
