import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse as parseJs } from '@babel/parser'

/**
 * The analytics adapter (readmeAlamgir "Activity dashboard").
 *
 * The page used to add up whatever rows the server sent, which answers "how
 * many of the ones I received" rather than "how many". It now asks the server,
 * and the server says whether its answer is complete.
 *
 * "The frontend must reject stale or mismatched filter responses" — painting a
 * total for one selection over a different one is worse than showing nothing.
 */

/** Load the adapter with apiFetch replaced, so no network or env is needed. */
function loadAdapter(apiFetch, filename = 'analytics.js', method = 'loadAnalyticsAggregates') {
  const src = readFileSync(new URL(`../src/lib/${filename}`, import.meta.url), 'utf8')
  let code = src
  for (const node of parseJs(code, { sourceType: 'module' }).program.body.slice().reverse()) {
    if (node.type === 'ImportDeclaration') {
      code = code.slice(0, node.start) + code.slice(node.end)
    } else if (node.type === 'ExportNamedDeclaration') {
      code = code.slice(0, node.start) + code.slice(node.start + 'export '.length, node.end) + code.slice(node.end)
    }
  }
  const factory = new Function('apiFetch', `${code}; return { ${method} }`)
  return factory(apiFetch)
}

const ok = (data) => ({ success: true, data })

test('reads the server totals when the echo matches what was asked', async () => {
  const { loadAnalyticsAggregates } = loadAdapter(async () => ok({
    aggregates_version: 1,
    as_of: '2026-10-19T00:00:00Z',
    filters: { from_date: '2026-03-01', to_date: '2026-03-31' },
    coverage: { status: 'complete', matched: 5200, included: 5200, missing_reason: null },
    sales: [{ currency: 'QAR', gross: 52000, bookings: 5200 }],
    bookings: { eligible: 3, customers: 2, per_customer: 1.5, repeat_customers: 1, repeat_pct: 50 },
    provider_slot_blocks: 7,
    series: [],
  }))

  const res = await loadAnalyticsAggregates({ from_date: '2026-03-01', to_date: '2026-03-31' })

  assert.equal(res.ok, true)
  assert.equal(res.coverage.status, 'complete')
  assert.equal(res.bookings.per_customer, 1.5)
  assert.equal(res.providerSlotBlocks, 7)
})

test('rejects a response that answers a different selection', async () => {
  // The filters changed while the request was in flight.
  const { loadAnalyticsAggregates } = loadAdapter(async () => ok({
    aggregates_version: 1,
    filters: { from_date: '2020-01-01' },
    coverage: { status: 'complete' },
    bookings: { eligible: 999 },
  }))

  const res = await loadAnalyticsAggregates({ from_date: '2026-03-01' })

  assert.equal(res.ok, false)
  assert.equal(res.stale, true)
  // Nothing from the stale payload leaks through.
  assert.equal(res.bookings, undefined)
})

test('refuses a server that does not know this contract', async () => {
  const { loadAnalyticsAggregates } = loadAdapter(async () => ok({
    // An older backend, or a half-finished deploy.
    filters: {}, coverage: { status: 'complete' }, bookings: { eligible: 5 },
  }))

  const res = await loadAnalyticsAggregates({})

  assert.equal(res.ok, false)
  assert.match(res.error, /does not provide complete totals/i)
})

test('ignores empty filter values when comparing the echo', async () => {
  // An unset control must not make every response look stale.
  const { loadAnalyticsAggregates } = loadAdapter(async () => ok({
    aggregates_version: 1,
    filters: { from_date: '2026-03-01', status: null },
    coverage: { status: 'complete' },
    bookings: { eligible: 1 },
  }))

  const res = await loadAnalyticsAggregates({ from_date: '2026-03-01', status: '', venue_id: null })

  assert.equal(res.ok, true)
})

test('reports a failed request instead of pretending the totals are zero', async () => {
  const { loadAnalyticsAggregates } = loadAdapter(async () => ({ success: false, message: 'Server exploded' }))

  const res = await loadAnalyticsAggregates({})

  assert.equal(res.ok, false)
  assert.equal(res.error, 'Server exploded')
  assert.equal(res.bookings, undefined)
})

const bookingFilters = { date_basis: 'booking', status: ['confirmed'], venue_id: ['1', '2'], sort: 'created_at', sort_dir: 'desc' }
const completeActivity = matched => ({
  version: 1, coverage: { status: 'complete', matched }, matched, active: matched, customers: 0, identified_bookings: 0,
  walk_in_bookings: matched, slot_blocks: 0, cancelled: 0, per_customer: null, repeat_pct: null,
  channels: [], statuses: [], series: [], frequency: [], hours: [], sales: [], venues: [],
})
function activeDashboard(data) {
  return loadAdapter(async (path, { query }) => {
    assert.equal(path, '/admin/bookings/dashboard')
    assert.equal(query.status, 'confirmed')
    assert.equal(query.venue_id, '2,1')
    return ok(data)
  }, 'bookings.js', 'fetchBookingsDashboard').fetchBookingsDashboard
}
const selected = { with_directory_count: 1, with_activity: 1, status: ['confirmed'], venue_id: [2, 1] }

test('the active report normalizes multi-select IDs and enums while preserving commas inside customer search', async () => {
  const search = 'Santos, Maria'
  const load = loadAdapter(async (path, {query}) => {
    assert.equal(query.venue_id, '2,1')
    assert.equal(query.status, 'confirmed')
    assert.equal(query.search, search)
    return ok({ filters: { ...bookingFilters, search }, activity: completeActivity(1) })
  }, 'bookings.js', 'fetchBookingsDashboard').fetchBookingsDashboard
  const response = await load({ with_activity: 1, venue_id: [' 2 ', 1, '2', '', null], status: 'confirmed, confirmed', search: '  Santos, Maria  ' })
  assert.equal(response.success, true)
  assert.equal(response.data.activity.matched, 1)
})

test('the bookings dashboard uses confirmed coverage across all matches with or without a page of records', async () => {
  for (const [matched, records, analytics] of [[5201, [{}], false], [5201, undefined, true], [0, [], true]]) {
    const load = activeDashboard({ filters: bookingFilters, activity: completeActivity(matched), bookings: records })
    const result = await load({ ...selected, analytics_only: analytics ? 1 : undefined, per_page: 1 })
    assert.equal(result.success, true)
    assert.equal(result.data.activity.matched, matched)
    assert.equal(result.activityError, undefined)
  }
})

test('partial, missing or contradictory coverage hides totals and preserves the matching booking rows', async () => {
  const valid = completeActivity(5201)
  for (const activity of [null, { ...valid, coverage: undefined }, { ...valid, coverage: {status:'partial', matched:5201} },
    { ...valid, matched: 1 }, { ...valid, version: 9 }, { ...valid, channels: undefined }]) {
    const result = await activeDashboard({ filters: bookingFilters, activity, bookings: [{ id: '42' }] })(selected)
    assert.equal(result.success, true)
    assert.equal(result.data.activity, null)
    assert.match(result.activityError, /unavailable/)
    assert.deepEqual(result.data.bookings, [{ id: '42' }])
  }
})

test('rejects mismatched and unverified dashboard selections before showing any totals or records', async () => {
  for (const filters of [null, {}, { ...bookingFilters, status: [] }, { ...bookingFilters, search: 'previous search' }, { ...bookingFilters, date_basis: 'created' }]) {
    const result = await activeDashboard({ filters, activity: completeActivity(999), bookings: [{id:'other'}] })(selected)
    assert.equal(result.success, false)
    assert.equal(result.data, undefined)
  }
})
