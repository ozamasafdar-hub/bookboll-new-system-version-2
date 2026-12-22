import { after, test } from 'node:test'
import assert from 'node:assert/strict'
import * as vue from 'vue'
import { createServer } from 'vite'
import { renderToString } from 'vue/server-renderer'
import { setupComponent } from './helpers/componentSetup.mjs'
import * as bookingFrequency from '../src/lib/bookingFrequency.js'
import * as bookingFilters from '../src/lib/bookingFilters.js'
import * as bookingActivity from '../src/lib/bookingActivity.js'

const vite = await createServer({ server:{ middlewareMode:true, hmr:false }, appType:'custom' })
after(() => vite.close())
const { default: Summary } = await vite.ssrLoadModule('/src/components/BookingActivitySummary.vue')
const { default: Charts } = await vite.ssrLoadModule('/src/components/BookingActivityCharts.vue')
const summaryHtml = (data, busy = false) => renderToString(vue.createSSRApp(Summary, { data, busy }))

function mount(t, fetchBookingsDashboard) {
  const cleanup = []
  const user = { role: vue.ref('provider_admin'), isSuperAdmin: vue.ref(false), isCountryAdmin: vue.ref(false),
    currentOwnerUserId: vue.ref(5), can: () => true, scopeLocations: rows => rows }
  const { state, stop } = setupComponent('../pages/Bookings', { analytics: true }, {
    vue: { ...vue, onMounted() {}, onBeforeUnmount(fn) { cleanup.push(fn) } },
    'vue-router': { useRoute: () => ({ query: {} }), useRouter: () => ({}) },
    '../lib/bookings.js': { fetchBookingsDashboard, firstError: res => res.message },
    '../lib/bookingActivity.js': bookingActivity,
    '../lib/bookingFilters.js': bookingFilters,
    '../lib/currentUser.js': { useCurrentUser: () => user },
    '../lib/jurisdiction.js': { useJurisdiction: () => ({ scopeCountries: x => x, scopeCities: x => x }) },
    '../lib/premium.js': { usePremium: () => ({}) },
  })
  t.after(() => { cleanup.forEach(fn => fn()); stop() })
  return state
}
const response = activity => ({ success: true, data: { activity } })

test('venue and inclusive date selections request scoped server frequency for the activity cards', async t => {
  const requests = []
  const page = mount(t, async query => {
    requests.push(query)
    return response({ matched: 7, active: 4, customers: 2, per_customer: 1.5, repeat_pct: 50 })
  })
  page.filterVenue.value = ['42']
  page.filterDateFrom.value = '2026-10-14'
  page.filterDateTo.value = '2026-10-14'
  await page.load()
  assert.equal(requests.length, 1)
  assert.deepEqual(requests[0].venue_id, ['42'])
  assert.equal(requests[0].date_from, '2026-10-14')
  assert.equal(requests[0].date_to, '2026-10-14')
  assert.equal(requests[0].analytics_only, 1)
  assert.deepEqual(page.bookings.value, [])
  const html = await summaryHtml(page.activity.value)
  assert.match(html, /1\.50×/)
  assert.match(html, /50% booked more than once/)
})

test('record dates and export field rules intersect the booking range and reset together', async t => {
  const queries = []
  const page = mount(t, async query => { queries.push(query); return response({matched:1}) })
  page.filterDateFrom.value = '2026-12-01'
  page.filterCreatedTo.value = '2026-11-30'
  page.rules.value = [{field:'total', op:'min', value:'50'}, bookingFilters.newRule('venue')]
  await page.load()
  assert.equal(queries[0].date_from, '2026-12-01')
  assert.equal(queries[0].created_to, '2026-11-30')
  assert.deepEqual(JSON.parse(queries[0].field_filters), [{field:'total', op:'min', value:'50'}])
  assert.equal(page.activeFilterCount.value, 3)
  page.resetFilters()
  await page.load()
  assert.equal(page.activeFilterCount.value, 0)
  for (const key of ['date_from','created_to','field_filters']) assert.equal(queries[1][key], '')
})

test('invalid custom dates clear the report, open-ended dates work, and presets replace previous boundaries', async t => {
  const requests = []
  const page = mount(t, async query => { requests.push(query); return response({matched: 0}) })
  page.period.value = 'custom'
  page.filterDateFrom.value = '2026-10-15'
  page.filterDateTo.value = '2026-10-14'
  await page.load()
  assert.match(page.invalidDates.value, /end date/i)
  assert.equal(page.activity.value, null)
  assert.equal(requests.length, 0)
  page.filterDateFrom.value = ''
  await page.load()
  assert.equal(page.invalidDates.value, '')
  assert.equal(requests[0].date_to, '2026-10-14')
  page.period.value = 'today'
  page.setPeriod()
  await page.load()
  assert.deepEqual([requests[1].date_from, requests[1].date_to], bookingActivity.periodDates('today'))
  page.period.value = 'all'
  page.setPeriod()
  assert.deepEqual([page.filterDateFrom.value,page.filterDateTo.value], ['', ''])
})

test('the charts distinguish blocked and cancelled slots from booking customers and sales', async t => {
  const data = { matched:3, active:1, customers:1, per_customer:1, repeat_pct:0, identified_bookings:1,
    walk_in_bookings:0, slot_blocks:1, cancelled:1, sales:[{currency:'QAR',amount:100}], channels:[], statuses:[],
    frequency:[], hours:[], series:[], venues:[] }
  const page = mount(t, async () => response(data))
  await page.load()
  const app = vue.createSSRApp(Charts, { data:page.activity.value, locations:[], dateBasis:'booking' })
  app.component('RouterLink', { props:['to'], render() { return this.$slots.default?.() } })
  const html = await renderToString(app)
  assert.match(html, /All 3 matching records/)
  assert.match(html, /1 slot blocks and 1 cancellations/)
  assert.match(html, /QAR(?:\s|&nbsp;)*100\.00/)
  const cards = await summaryHtml(page.activity.value)
  assert.match(cards, /Customer bookings<\/span><strong[^>]*>1<\/strong>/)
  assert.match(cards, /Booking customers<\/span><strong[^>]*>1<\/strong>/)
})

test('loading, failed and stale requests cannot overwrite current frequency; a confirmed empty result stays distinct', async t => {
  const pending = []
  const page = mount(t, () => new Promise(resolve => pending.push(resolve)))
  const older = page.load()
  assert.equal(page.loading.value, true)
  assert.doesNotMatch(await summaryHtml(page.activity.value, true), /No identified booking customers|0\.00×/)
  page.filterVenue.value = ['8']
  const newer = page.load()
  pending[1]({ success:false, message:'Booking activity could not be loaded.' })
  await newer
  assert.match(page.loadError.value, /could not be loaded/)
  assert.equal(page.activity.value, null)
  pending[0](response({ matched:12, per_customer:4 }))
  await older
  assert.equal(page.activity.value, null)
  const retry = page.load()
  pending[2](response({ matched:0, active:0, customers:0, per_customer:null, repeat_pct:null }))
  await retry
  assert.equal(page.loadError.value, '')
  const html = await summaryHtml(page.activity.value, page.loading.value)
  assert.match(html, /Matching records<\/span><strong[^>]*>0<\/strong>/)
  assert.match(html, /No identified booking customers/)
  assert.doesNotMatch(html, /0\.00×/)
})

test('frequency counts distinct confirmed venue bookings and excludes non-customer activity', () => {
  const row={id:'a',customer_id:1,booking_status:'confirmed'}
  const rows=[row,{...row},{...row,id:'b',customer_id:'1'},{...row,id:'c',customer_id:2},
    {...row,id:'skip',payment_status:'skipped'}, {...row,id:'membership',origin:'class_program'},
    {...row,id:'event',origin:'customer_game'}, {...row,id:'cancelled',booking_status:'cancelled'},
    {...row,id:'pending',booking_status:'pending'}, {...row,id:'refund',payment_status:'refunded'},
    {...row,id:'anonymous',customer_id:null}]
  assert.deepEqual(bookingFrequency.bookingFrequency(rows),{bookings:3,customers:2,repeatCustomers:1,average:1.5,repeatRate:50})
})
