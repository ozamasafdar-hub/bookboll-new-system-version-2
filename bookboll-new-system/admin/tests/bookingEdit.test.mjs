import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import * as vue from 'vue'
import * as slots from '../src/lib/slots.js'
import { setupComponent } from './helpers/componentSetup.mjs'

// Use the actual schedule resolver without importing the browser API client.
const scheduleSource = readFileSync(new URL('../src/lib/specialDays.js', import.meta.url), 'utf8')
  .replace("import { apiFetch } from './api.js'", 'const apiFetch = () => { throw Error("Unexpected API call") }')
  .replace("'./slots.js'", JSON.stringify(new URL('../src/lib/slots.js', import.meta.url).href))
const schedule = await import('data:text/javascript;base64,' + Buffer.from(scheduleSource).toString('base64'))

const booking = {
  id: '73', location_id: '4', listing_id: '5', customer_id: '6',
  booking_status: 'confirmed', payment_method: 'cash', currency: 'QAR', total: 31.25,
  booking_date: '2027-01-25', start_time: '10:00', end_time: '11:00',
  created_at: '2026-12-22T05:20:06+03:00', created_zone: 'America/Los_Angeles',
  created_date: '2026-12-21', created_time: '18:20:06',
}
const listing = { id: '5', location_id: '4', status: 'active', slot_duration: 60, base_price: 75 }
const venue = { id: '4', status: 'active', currency_override: 'QAR' }
const ok = data => ({ success: true, data })
const availability = existing_bookings => ok({ existing_bookings })

function mount(t, api = {}) {
  const component = setupComponent('BookingDetailModal', { bookingId: null }, {
    vue: { ...vue, onBeforeUnmount: fn => t.after(fn) },
    '../lib/currentUser.js': { useCurrentUser: () => ({ can: () => true, isProviderScoped: vue.ref(true) }) },
    '../lib/permissions.js': { CAP: {} },
    '../lib/businessSupport.js': { supportSession: () => null },
    '../lib/audit.js': { logAudit: async () => {}, AUDIT: {} },
    '../lib/specialDays.js': schedule,
    '../lib/slots.js': slots,
    '../lib/bookings.js': {
      fetchBookingLookups: async () => ok({ locations: [venue], listings: [listing], customers: [] }),
      fetchBookingOccupancy: async () => availability([]),
      ...api,
    },
  })
  component.state.booking.value = { ...booking }
  t.after(component.stop)
  return component
}

test('a slot change preserves the agreed price and refreshes the original record date from the booking detail', async t => {
  const writes = []
  const move = { location_id: '4', listing_id: '5', booking_date: '2027-01-27', start_time: '12:00', end_time: '13:00' }
  const { state, events } = mount(t, {
    updateDashboardBooking: async (id, body) => {
      writes.push({ id, body })
      return ok({ booking: { id, ...body } })
    },
    fetchBookingCrm: async id => ok({ booking: { ...booking, ...move, id }, payments: [], audit_logs: [] }),
  })
  await state.openEdit('reservation')
  await vue.nextTick()
  state.editDate.value = move.booking_date
  await vue.nextTick()
  await vue.nextTick()
  state.editSelectedSlot.value = state.editSlots.value.find(slot => slot.start_time === move.start_time)
  assert.equal(state.editSelectedSlot.value?.end_time, move.end_time)
  assert.equal(state.editTotal.value, booking.total)
  await state.saveEdit()
  assert.deepEqual(writes, [{ id: booking.id, body: move }])
  assert.equal(state.editing.value, false)
  assert.deepEqual(state.booking.value, { ...booking, ...move })
  assert.deepEqual(events.find(([event]) => event === 'updated'), ['updated', { ...booking, ...move }])
})

test('a date-only move in the full editor keeps the agreed amount and omits payment changes', async t => {
  const writes = []
  const newDate = '2027-01-27'
  const { state } = mount(t, {
    updateDashboardBooking: async (id, body) => {
      writes.push(body)
      return ok({ booking: { id, ...body } })
    },
    fetchBookingCrm: async () => ok({ booking: { ...booking, booking_date: newDate }, payments: [], audit_logs: [] }),
  })
  await state.openEdit()
  await vue.nextTick()
  state.editDate.value = newDate
  await vue.nextTick()
  await vue.nextTick()
  state.editSelectedSlot.value = state.editSlots.value.find(slot => slot.start_time === booking.start_time)
  assert.equal(state.editSelectedSlot.value?.end_time, booking.end_time)
  assert.equal(state.editTotal.value, booking.total)
  await state.saveEdit()
  assert.equal(writes.length, 1)
  assert.deepEqual(writes[0], {
    location_id: venue.id, listing_id: listing.id, booking_date: newDate,
    start_time: booking.start_time, end_time: booking.end_time,
  })
})

test('notes can be updated on a shared time slot without changing the reservation', async t => {
  const writes = []
  const { state } = mount(t, {
    fetchBookingOccupancy: async () => availability([{ ...booking, id: '99' }]),
    updateDashboardBooking: async (id, fields) => { writes.push(fields); return ok({ booking }) },
    fetchBookingCrm: async () => ok({ booking, payments: [], audit_logs: [] }),
  })
  await state.openEdit()
  await vue.nextTick()
  state.editNotes.value = 'Bring equipment'
  await state.saveEdit()
  assert.deepEqual(writes, [{ notes: 'Bring equipment' }])
})

test('assigning a walk-in from the full editor uses the customer-only update', async t => {
  const writes = []
  const customer = { id: '86', email: 'guest@example.com', full_name: 'Guest' }
  const { state } = mount(t, {
    updateDashboardBooking: async (id, fields) => { writes.push(fields); return ok({ booking }) },
    fetchBookingCrm: async () => ok({ booking: { ...booking, customer_id: customer.id }, customer, payments: [], audit_logs: [] }),
  })
  state.customer.value = { id: booking.customer_id, email: 'walkin@bookboll.local' }
  await state.openEdit()
  await vue.nextTick()
  state.editCustomers.value = [customer]
  state.selectEditCustomer(customer)
  await state.saveEdit()
  assert.deepEqual(writes, [{ customer_id: customer.id }])
  assert.equal(state.customer.value.id, customer.id)
})

test('searching for a replacement customer cannot clear an existing customer', async t => {
  const writes = []
  const { state } = mount(t, {
    updateDashboardBooking: async (...args) => { writes.push(args); return { success: false } },
  })
  await state.openEdit()
  await vue.nextTick()
  state.editCustomerId.value = ''
  assert.equal(state.editReady.value, false)
  await state.saveEdit()
  assert.deepEqual(writes, [])
  assert.match(state.editError.value, /keep the current customer/)
})

test('a different booking day requires a fresh slot selection', async t => {
  const { state } = mount(t)
  await state.openEdit('reservation')
  await vue.nextTick()
  assert.equal(state.editSelectedSlot.value.start_time, booking.start_time)
  state.editDate.value = '2027-01-26'
  await vue.nextTick()
  assert.equal(state.editSelectedSlot.value, null)
})

test('a late occupancy response cannot replace availability for the latest date', async t => {
  const pending = new Map()
  const { state } = mount(t, {
    fetchBookingOccupancy: (_, day) => day === booking.booking_date
      ? Promise.resolve(availability([]))
      : new Promise(resolve => pending.set(day, resolve)),
  })
  await state.openEdit('reservation')
  await vue.nextTick()
  state.editDate.value = '2027-01-26'
  await vue.nextTick()
  state.editDate.value = '2027-01-27'
  await vue.nextTick()
  const latest = { id: '90', start_time: '12:00', end_time: '13:00' }
  pending.get('2027-01-27')(availability([latest]))
  await vue.nextTick()
  assert.equal(state.editIsBooked(latest), true)
  pending.get('2027-01-26')(availability([]))
  await vue.nextTick()
  assert.equal(state.editIsBooked(latest), true)
  assert.equal(state.editSlotsLoading.value, false)
})

test('rescheduling can take one remaining space and excludes the original booking from resource use', async t => {
  const move = { start_time:'10:30', end_time:'11:30' }
  const reserved = { ...move, id:null, units:1 }
  const self = { ...booking, units:1 }
  const { state } = mount(t, {
    fetchBookingOccupancy: async () => ok({
      existing_bookings:[self, reserved],
      listing:{max_bookings_per_slot:2, resource_limits:[{total:2, per_booking:1, used:[self, reserved]}]},
    }),
  })
  await state.openEdit('reservation')
  await vue.nextTick()
  assert.equal(state.editIsBooked(move), false)
  state.editOccupancyListing.value.resource_limits[0].used.push(reserved)
  assert.equal(state.editIsBooked(move), true)
})

test('editing only the customer skips slot availability', async t => {
  const calls = []
  const { state } = mount(t, {
    fetchBookingOccupancy: async (...args) => {
      calls.push(args)
      return availability([])
    },
  })
  await state.openEdit('customer')
  await vue.nextTick()
  assert.deepEqual(calls, [])
})
