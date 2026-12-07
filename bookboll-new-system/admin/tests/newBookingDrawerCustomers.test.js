import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse, compileScript } from '@vue/compiler-sfc'
import { parse as parseJs } from '@babel/parser'
import * as vue from 'vue'

/**
 * The new-booking drawer's customer picker searches the server, scoped.
 *
 * It used to ask the lookups endpoint for every customer on the platform —
 * unscoped, ~1.9 MB on every open — filter them in the browser and show
 * twelve. It now queries /admin/customers/dashboard as the user types: the
 * same scoped, paginated endpoint the Customers page uses, so the two can
 * never disagree about who a business's customers are.
 */

let code = compileScript(parse(readFileSync(new URL('../src/components/NewBookingDrawer.vue', import.meta.url), 'utf8')).descriptor, { id: 'drawer-test' }).content
for (const node of parseJs(code, { sourceType: 'module' }).program.body.slice().reverse()) {
  if (node.type === 'ImportDeclaration') code = code.slice(0, node.start) + node.specifiers.map(s => `const ${s.local.name}=imports[${JSON.stringify(node.source.value)}][${JSON.stringify(s.type === 'ImportDefaultSpecifier' ? 'default' : s.imported.name)}];`).join('\n') + code.slice(node.end)
  else if (node.type === 'ExportDefaultDeclaration') code = code.slice(0, node.start) + 'return ' + code.slice(node.declaration.start)
}

const sleep = ms => new Promise(r => setTimeout(r, ms))

function mount(t, { customers = [], total = null } = {}) {
  const scope = vue.effectScope(), calls = { lookups: [], search: [] }, noop = () => {}
  t.after(() => scope.stop())
  const imports = new Proxy({
    vue,
    '../lib/bookings.js': {
      fetchBookingLookups: async (opts) => { calls.lookups.push(opts); return { success: true, data: { locations: [], listings: [], customers: [{ id: '999', full_name: 'LEAKED' }] } } },
      fetchBookingOccupancy: async () => ({ success: true, data: {} }),
      createDashboardBooking: async () => ({ success: true, data: {} }),
      registerCustomer: async () => ({ success: true, data: { user: { id: 77, name: 'Fresh Person', email: 'fresh@test.local', phone: '' } } }),
      firstError: (r, d) => d,
    },
    '../lib/customers.js': {
      fetchCustomersDashboard: async (q) => { calls.search.push(q); return { success: true, data: { customers: { data: customers, total: total ?? customers.length } } } },
    },
    '../lib/currentUser.js': { useCurrentUser: () => ({ currentOwnerUserId: vue.ref(1), isSuperAdmin: vue.ref(false), role: vue.ref('provider_admin') }) },
    '../lib/jurisdiction.js': { useJurisdiction: () => ({ inJurisdictionLoc: () => true, isSuperAdmin: vue.ref(false) }) },
    '../lib/calendarDate.js': { localCalendarDate: () => '2026-12-10' },
    '../lib/unsavedGuard.js': { markDirty: noop, clearDirty: noop, confirmDiscardIfDirty: () => true },
  }, { get: (o, key) => o[key] || new Proxy({}, { get: () => noop }) })
  const s = scope.run(() => new Function('imports', 'document', code)(imports, { getElementById: () => null }).setup({ open: false }, { expose: noop, emit: noop }))
  return { s, calls }
}

test('the lookups call no longer asks for customers, and ignores any it is sent', async t => {
  const { s, calls } = mount(t)
  await s.loadMaster()
  assert.equal(calls.lookups.length, 1)
  assert.ok(!calls.lookups[0]?.withCustomers, 'must not request with_customers')
  assert.deepEqual(s.customers.value, [], 'a customer dump in the lookups payload is not used')
})

test('typing searches the scoped customers endpoint, debounced, twelve at a time', async t => {
  const { s, calls } = mount(t, { customers: [{ id: 5, full_name: 'Alamgir Khan', email: 'a@test.local', phone: '', status: 'active' }], total: 5 })
  s.customerSearch.value = 'ala'
  s.customerSearch.value = 'alam'
  s.customerSearch.value = 'alamg'
  await sleep(400)
  assert.equal(calls.search.length, 1, 'three keystrokes, one request')
  assert.equal(calls.search[0].search, 'alamg')
  assert.equal(calls.search[0].records_per_page, 12)
  assert.deepEqual(s.customers.value, [{ id: '5', full_name: 'Alamgir Khan', email: 'a@test.local', phone: '', status: 'active' }])
  assert.equal(s.customerTotal.value, 5)
})

test('a stale response never overwrites a newer search', async t => {
  // First request hangs; the second answers at once; then the first is
  // released late. The list must show the SECOND query's people.
  const pending = []
  const scope = vue.effectScope(), noop = () => {}
  t.after(() => scope.stop())
  const imports = new Proxy({
    vue,
    '../lib/bookings.js': { fetchBookingLookups: async () => ({ success: true, data: {} }), firstError: (r, d) => d },
    '../lib/customers.js': {
      fetchCustomersDashboard: (q) => new Promise(resolve => pending.push({ q, resolve })),
    },
    '../lib/currentUser.js': { useCurrentUser: () => ({ currentOwnerUserId: vue.ref(1), isSuperAdmin: vue.ref(false), role: vue.ref('provider_admin') }) },
    '../lib/jurisdiction.js': { useJurisdiction: () => ({ inJurisdictionLoc: () => true, isSuperAdmin: vue.ref(false) }) },
    '../lib/calendarDate.js': { localCalendarDate: () => '2026-12-10' },
    '../lib/unsavedGuard.js': { markDirty: noop, clearDirty: noop, confirmDiscardIfDirty: () => true },
  }, { get: (o, key) => o[key] || new Proxy({}, { get: () => noop }) })
  const s = scope.run(() => new Function('imports', 'document', code)(imports, { getElementById: () => null }).setup({ open: false }, { expose: noop, emit: noop }))

  s.customerSearch.value = 'first'
  await sleep(300)
  s.customerSearch.value = 'second'
  await sleep(300)
  assert.equal(pending.length, 2)
  const page = (name) => ({ success: true, data: { customers: { data: [{ id: 1, full_name: name }], total: 1 } } })
  pending[1].resolve(page('Second Person'))
  await sleep(10)
  assert.equal(s.customers.value[0].full_name, 'Second Person')
  pending[0].resolve(page('Stale First Person'))      // arrives late
  await sleep(10)
  assert.equal(s.customers.value[0].full_name, 'Second Person', 'the stale answer must be dropped')
})

test('selecting and creating a customer keep the selection without a directory', async t => {
  const { s } = mount(t, { customers: [{ id: 9, full_name: 'Picked Person', email: 'p@test.local' }] })
  s.customerSearch.value = 'pick'
  await sleep(300)
  s.selectCustomer(s.customers.value[0])
  assert.equal(s.customerId.value, '9')
  assert.equal(s.selectedCustomer.value.full_name, 'Picked Person')
  assert.equal(s.customerSearch.value, '')

  // Clearing the id clears the selection; creating a new one selects it directly.
  s.customerId.value = ''
  await vue.nextTick()
  assert.equal(s.selectedCustomer.value, null)
  s.newCustomerName.value = 'Fresh Person'
  await s.createCustomer()
  assert.equal(s.customerId.value, '77')
  assert.equal(s.selectedCustomer.value.full_name, 'Fresh Person')
})
