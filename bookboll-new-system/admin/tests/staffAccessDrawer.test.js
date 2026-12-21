import test from 'node:test'
import assert from 'node:assert/strict'
import * as vue from 'vue'
import * as permissions from '../src/lib/permissions.js'
import * as businessPhone from '../src/lib/businessPhone.js'
import { setupComponent } from './helpers/componentSetup.mjs'

const imports = { '../lib/permissions.js': permissions, '../lib/businessPhone.js': businessPhone }
const account = {
  full_name: 'Jordan Lee', email: 'jordan@example.test', status: 'active', role: 'staff',
  assigned_location_ids: [1], assigned_listing_ids: [4], assigned_program_ids: [6],
}
function drawer(t, settings = {}) {
  const instance = setupComponent('StaffAccessDrawer', {
    roles: ['staff', 'provider_viewer'], fields: [], modelValue: { ...account }, ...settings,
  }, imports)
  t.after(instance.stop)
  return instance
}

test('validates name, email and optional phone before moving to scope', async t => {
  const { state, props } = drawer(t)
  Object.assign(props.modelValue, { full_name: ' ', email: 'bad', phone: '+9' })
  await state.next()
  assert.equal(state.step.value, 0)
  assert.ok(state.invalidName.value && state.invalidEmail.value && state.phoneError.value)
  Object.assign(props.modelValue, { full_name: account.full_name, email: account.email, phone: '' })
  await state.next()
  assert.equal(state.step.value, 1)
  assert.equal(state.attempted.value, false)
})

test('a teleported scope picker returns focus to the original field at either tab boundary', t => {
  const noop = () => {}
  const { state, stop } = setupComponent('MultiSelect', {}, {
    vue: { ...vue, onMounted: noop, onUnmounted: noop },
  })
  t.after(stop)
  const done = {}
  let focusCount = 0
  state.trigger.value = { focus: () => { focusCount++ } }
  state.panel.value = { querySelector: () => done }
  state.searchInput.value = {}
  state.open.value = true
  state.onPanelTab({ target: state.searchInput.value, shiftKey: false })
  assert.equal(state.open.value, true)
  for (const [target, shiftKey] of [[state.searchInput.value, true], [done, false]]) {
    let prevented = false
    state.open.value = true
    state.onPanelTab({ target, shiftKey, preventDefault: () => { prevented = true } })
    assert.ok(prevented)
    assert.equal(state.open.value, false)
  }
  assert.equal(focusCount, 2)
})

test('fixed roles and contact-only edits skip uneditable steps and preserve access locks', async t => {
  const { state, props, events } = drawer(t, { editing: account, warning: 'Contact details only' })
  state.chooseRole('provider_viewer')
  assert.equal(events.length, 0)
  await state.next()
  assert.equal(state.step.value, 3)
  assert.deepEqual(state.visibleSteps.value, [0, 3])
  assert.deepEqual(state.roleOptions.value, ['staff'])
  props.warning = ''
  state.chooseRole('provider_admin')
  assert.equal(events.length, 0)
})

test('a new owner has full active access and no custom restrictions', async t => {
  const { state, props } = drawer(t, {
    roles: ['staff', 'provider_admin'],
    modelValue: { ...account, status: 'inactive', custom_permissions: { revoke: ['view_customers'] } },
    fields: ['assigned_location_ids','assigned_listing_ids','assigned_program_ids'].map(key => ({ key, items: [] })),
  })
  state.chooseRole('provider_admin')
  assert.equal(props.modelValue.status, 'active')
  assert.equal(state.customCount.value, 0)
  assert.equal(state.selectedFields.value.length, 0)
  await state.next()
  assert.equal(state.step.value, 3)
})

test('changing venue keeps an out-of-scope listing visible and prevents a silent save', async t => {
  const editor = setupComponent('ProviderAccessEditor', {
    modelValue: { ...account }, locations: [{ id: 1 }, { id: 2 }],
    listings: [{ id: 4, name: 'Court 4', venue_id: 2 }], programs: [{ id: 6, location_id: 1 }],
    requiredListingIds: [4], requiredProgramIds: [], allowWholeBusiness: false,
  }, imports)
  t.after(editor.stop)
  const { state } = drawer(t, { fields: editor.state.fields.value })
  await state.next()
  await state.next()
  assert.equal(state.step.value, 1)
  assert.equal(state.scope.value[1].pins[0].label, 'Court 4')
  assert.ok(state.scope.value[1].showPins)
  state.update('assigned_listing_ids', [])
  assert.equal(state.requiredField.value.label, 'Booking listings')
  await state.next()
  assert.equal(state.step.value, 1)
})

test('delegated platform access needs an explicit assignment and valid cities', async t => {
  const { state } = drawer(t, { platform: true, scopedActor: true, matches: [],
    fields: [{ label: 'Cities', key: 'assigned_city_ids', items: [{ id: 2, name: 'City' }], choices: [] }],
  })
  await state.next()
  await state.next()
  assert.equal(state.step.value, 1)
  assert.match(state.scopeError.value, /assigned access/)
  state.update('assigned_city_ids', [2])
  await state.next()
  assert.equal(state.step.value, 1)
  assert.match(state.scopeError.value, /cities/)
})

test('platform venue matches combine country, city, business and explicit pins', t => {
  const { state, stop, props } = setupComponent('PlatformAccessEditor', {
    modelValue: { role: 'platform_staff', assigned_country_ids: [3], assigned_business_ids: [9] },
    cities: [{ id: 5, country_id: 3 }], businesses: [{ id: 9, owner_user_id: 8 }],
    locations: [{ id: 1, city_id: 5, owner_user_id: 8 }, { id: 2, country_id: 3, business_id: 9 },
      { id: 3, country_id: 7, business_id: 9 }, { id: 4, country_id: 3, business_id: 14 }],
  }, imports)
  t.after(stop)
  assert.deepEqual(state.matches.value.map(v => v.id), [1, 2])
  props.modelValue.assigned_location_ids = [1]
  assert.deepEqual(state.matches.value.map(v => v.id), [1])
})
