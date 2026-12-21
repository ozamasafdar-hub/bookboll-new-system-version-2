import test from 'node:test'
import assert from 'node:assert/strict'
import * as vue from 'vue'
import { setupComponent } from './helpers/componentSetup.mjs'
import * as pagination from '../src/lib/usePagination.js'
import { CAP } from '../src/lib/permissions.js'

function memberships(t, capabilities = []) {
  const route = vue.reactive({ query: {} })
  const { state, stop } = setupComponent('../pages/ClassesSubscriptions', {}, {
    vue: { ...vue, onMounted() {} },
    'vue-router': { useRoute: () => route, useRouter: () => ({}) },
    '../lib/currentUser.js': { useCurrentUser: () => ({ can: cap => capabilities.includes(cap) }) },
    '../lib/permissions.js': { CAP },
    '../lib/usePagination.js': pagination,
  })
  t.after(stop)
  return { state, route }
}

test('membership search and placement reset pagination and do not mask direct links', async t => {
  const { state, route } = memberships(t)
  state.rows.value = Array.from({length: 22}, (_, id) => ({
    id, name: 'Pass ' + id, venue_name: id < 10 ? 'South' : 'North',
    marketplace_live: id % 2 === 0, website_live: false,
  }))
  await vue.nextTick()
  state.goTo(3)
  assert.equal(state.paginated.value.length, 2)
  state.placement.value = 'hidden'
  state.query.value = ' north '
  await vue.nextTick()
  assert.equal(state.page.value, 1)
  assert.deepEqual(state.paginated.value.map(row => row.id), [11,13,15,17,19,21])
  route.query.listing = '2'
  await vue.nextTick()
  assert.deepEqual(state.paginated.value.map(row => row.id), [2])
  delete route.query.listing
  state.clearFilters()
  assert.equal(state.filtered.value.length, 22)
})

test('viewing members and editing a plan use separate capabilities', t => {
  const reader = memberships(t, [CAP.VIEW_SUBSCRIPTIONS]).state
  assert.equal(reader.canViewMembers.value, true)
  assert.equal(reader.manage.value, false)
  const editor = memberships(t, [CAP.MANAGE_LISTINGS]).state
  assert.equal(editor.manage.value, true)
  assert.equal(editor.canViewMembers.value, false)
})

test('pass prices retain their own visit or time basis', t => {
  const { pricePeriod } = memberships(t).state
  assert.equal(pricePeriod({billing_interval:'session', listing_details:{session_count:5}}), '5 visits')
  assert.equal(pricePeriod({billing_interval:'session', listing_details:{session_count:1}}), 'Single visit')
  assert.equal(pricePeriod({listing_details:{type:'time_pass', duration_count:1, duration_unit:'months'}}), '1 month')
})
