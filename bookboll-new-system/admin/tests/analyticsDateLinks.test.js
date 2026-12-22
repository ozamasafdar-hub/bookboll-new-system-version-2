import test from 'node:test'
import assert from 'node:assert/strict'
import * as vue from 'vue'
import { setupComponent } from './helpers/componentSetup.mjs'
import * as bookingFilters from '../src/lib/bookingFilters.js'
import * as bookingActivity from '../src/lib/bookingActivity.js'
import * as paymentReport from '../src/lib/paymentReport.js'
import * as paymentControls from '../src/lib/paymentFilterControls.js'
import * as programActivity from '../src/lib/programActivity.js'

const initialDates = { from:'2026-11-30', to:'2026-12-06' }
const query = { from_date:initialDates.from, to_date:initialDates.to }
function mount(t, name, props, route = { query }) {
  const mounted = [], cleanup = [], requests = []
  const user = { role:vue.ref('provider_admin'), currentUser:vue.ref({ role:'provider_admin' }),
    currentOwnerUserId:vue.ref(5), can:() => true, scopeLocations:rows => rows }
  const { state, stop } = setupComponent(name, props, {
    vue:{ ...vue, onMounted:fn => mounted.push(fn), onBeforeUnmount:fn => cleanup.push(fn) },
    'vue-router':{ useRoute:() => route, useRouter:() => ({ replace:next => {route.query = next.query} }) },
    '../lib/currentUser.js':{ useCurrentUser:() => user },
    '../lib/bookingActivity.js':bookingActivity,
    '../lib/bookingFilters.js':bookingFilters,
    '../lib/jurisdiction.js':{ useJurisdiction:() => ({}) },
    '../lib/premium.js':{ usePremium:() => ({}) },
    '../lib/paymentReport.js':paymentReport,
    '../lib/paymentFilterControls.js':paymentControls,
    '../lib/programActivity.js':programActivity,
    '../lib/bookings.js':{ fetchBookingsDashboard:async params => {requests.push(params); return { success:true }} },
    '../lib/api.js':{ apiFetch:async (path, options) => {requests.push(options?.query || path); return { success:false }} },
  })
  t.after(() => {cleanup.forEach(fn => fn()); stop()})
  return { state, requests, start:() => mounted.forEach(fn => fn()) }
}

test('Dashboard accepts inclusive date pairs, keeps them across tabs and resets on another link', t => {
  const route = vue.reactive({ query:{ ...query } })
  const { state } = mount(t,'../pages/Dashboard',{},route)
  assert.deepEqual(state.initialDates.value,initialDates)
  const dateKey = state.dateKey.value
  state.setAnalyticsTab('programs')
  assert.deepEqual(route.query,{ ...query, tab:'programs' })
  assert.equal(state.dateKey.value,dateKey)
  route.query = { from_date:'2024-02-29', to_date:'2024-02-29' }
  assert.notEqual(state.dateKey.value,dateKey)
  assert.equal(state.initialDates.value.to,'2024-02-29')
  for (const pair of [{}, { from_date:query.from_date }, { ...query, from_date:['2026-11-30'] },
    { ...query, from_date:'2026-02-29' }, { ...query, to_date:'2026-13-01' },
    { ...query, to_date:'2026-11-29' }]) {
    route.query = pair
    assert.equal(state.initialDates.value,null)
  }
})

test('Bookings and Customers use the linked service dates on the first request', t => {
  for (const customerAnalytics of [false,true]) {
    const { state, requests, start } = mount(t,'../pages/Bookings',{ analytics:true, customerAnalytics, initialDates })
    start()
    assert.equal(requests.length,1)
    assert.equal(state.period.value,'custom')
    assert.equal(requests[0].date_basis,'booking')
    assert.equal(requests[0].date_from,initialDates.from)
    assert.equal(requests[0].date_to,initialDates.to)
  }
})

test('Bookings preserves a legacy record-date link when opening the separate date filters', t => {
  const { state, requests, start } = mount(t,'../pages/Bookings',{}, { query:{
    date_basis:'created', date_from:'2026-12-01', date_to:'2026-12-10', created_to:'2026-12-07',
    field_filters:'[{"field":"players","op":"min","value":"2"}]',
  } })
  start()
  assert.equal(state.recordPeriod.value,'custom')
  assert.equal(requests[0].date_basis,'booking')
  assert.equal(requests[0].date_from,'')
  assert.equal(requests[0].created_from,'2026-12-01')
  assert.equal(requests[0].created_to,'2026-12-07')
  assert.equal(JSON.parse(requests[0].field_filters)[0].value,'2')
})

test('Payments and fees request the linked date range and allow local reset', async t => {
  for (const feeRegister of [false,true]) {
    const { state, requests } = mount(t,'PaymentAnalytics',{ feeRegister, initialDates })
    await state.load()
    assert.equal(state.period.value,'custom')
    assert.equal(requests[0].from_date,initialDates.from)
    assert.equal(requests[0].to_date,initialDates.to)
    state.reset()
    assert.equal(state.filters.from_date,'')
    assert.equal(state.filters.to_date,'')
  }
})

test('Program, event and aggregate tabs seed their own date filters', t => {
  for (const section of ['programs','events']) {
    const { state } = mount(t,'ProgramActivity',{ section, initialDates })
    assert.equal(state.period.value,'custom')
    assert.equal(state.filters.from,initialDates.from)
    assert.equal(state.filters.to,initialDates.to)
    state.reset()
    assert.equal(state.filters.from,'')
    assert.equal(state.filters.to,'')
  }
  const { start, requests } = mount(t,'DataRoomAnalytics',{ initialDates })
  start()
  assert.equal(requests[0],'/admin/data-room/analytics?from=2026-11-30&to=2026-12-06')
})
