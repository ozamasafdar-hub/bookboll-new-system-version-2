import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse, compileScript } from '@vue/compiler-sfc'
import { parse as parseJs } from '@babel/parser'
import * as vue from 'vue'
import * as flow from '../src/lib/creationFlow.js'
import * as finance from '../src/lib/finance.js'
import * as phone from '../src/customer/phone.js'
import * as businessPhone from '../src/lib/businessPhone.js'
import { movePhoto } from '../src/lib/photoOrder.js'
import { contentChanged, venueNotice } from '../src/lib/approvalState.js'
import { markDirty, formDirty, clearDirty, registerDraftSaver, confirmDiscardIfDirty } from '../src/lib/unsavedGuard.js'
import { resolveConfirm } from '../src/lib/confirm.js'

// Run the actual venue component with an in-memory API; never create real venues.
const venueSource = readFileSync(new URL('../src/components/LocationModal.vue', import.meta.url), 'utf8')
let compiled = compileScript(parse(venueSource).descriptor, { id: 'venue-flow-test' }).content
for (const node of parseJs(compiled, { sourceType: 'module' }).program.body.slice().reverse()) {
  if (node.type === 'ImportDeclaration') {
    const declarations = node.specifiers.map(s => `const ${s.local.name} = imports[${JSON.stringify(node.source.value)}][${JSON.stringify(s.type === 'ImportDefaultSpecifier' ? 'default' : s.imported.name)}];`).join('\n')
    compiled = compiled.slice(0,node.start) + declarations + compiled.slice(node.end)
  } else if (node.type === 'ExportDefaultDeclaration') {
    compiled = compiled.slice(0,node.start) + 'return ' + compiled.slice(node.declaration.start)
  }
}
const component = new Function('imports', compiled)
function venue(t, guided = false, resolveMapsLink = async () => ({ success: false })) {
  const noop = () => {}
  const scope = vue.effectScope()
  t.after(() => scope.stop())
  const writes = [], events = [], drafts = []
  let write = async payload => ({ success: true, data: { location: { ...payload, id: 999 } } })
  let draftWorks = true
  const imports = new Proxy({
    vue: { ...vue, onBeforeUnmount: noop },
    '../lib/creationFlow.js': flow,
    '../lib/finance.js': finance,
    '../customer/phone.js': phone,
    '../lib/businessPhone.js': businessPhone,
    '../lib/venues.js': {
      resolveMapsLink,
      createVenue: async payload => { writes.push(JSON.parse(JSON.stringify(payload))); return write(payload) },
      updateVenue: async (id,payload) => { writes.push({ id, ...JSON.parse(JSON.stringify(payload)) }); return write(payload) },
      firstError: res => res.message,
    },
    '../lib/currentUser.js': { useCurrentUser: () => ({ isSuperAdmin: vue.ref(false), isCountryAdmin: vue.ref(false), isProviderScoped: vue.ref(true), currentOwnerUserId: vue.ref(10), currentCountryId: vue.ref(1), allBusinessOwners: vue.ref([]) }) },
    '../lib/toast.js': { useToast: () => ({ success: noop, error: noop }) },
    '../lib/editorDialog.js': { useEditorDialog: () => noop },
    '../lib/formDrafts.js': { saveFormDraft: (key,data) => { if (!draftWorks) return false; drafts.push(JSON.parse(JSON.stringify(data))); return true }, loadFormDraft: () => null, clearFormDraft: noop },
  }, { get: (target,key) => target[key] || new Proxy({}, { get: () => noop }) })
  const state = scope.run(() => component(imports).setup({open:false, editing:null, guided}, { expose: noop, emit: (...args) => events.push(args) }))
  return { state, writes, events, drafts, setWriter: fn => write = fn, failDraft: () => draftWorks = false }
}

test('venue calling code follows the country until overridden and saves a single international number', async t => {
  const { state, writes } = venue(t, true)
  state.countries.value = [{ id: '1', iso_code: 'qa' }, { id: '2', iso_code: 'AL' }, { id: '3', iso_code: 'CA' }]
  state.selectedCountryId.value = '1'
  assert.equal(state.phoneDial.value, '+974')
  assert.equal(state.form.value.phone, '')
  state.phoneNumber.value = '5550 0123'
  state.updatePhone()
  assert.equal(state.form.value.phone, '+97455500123')
  state.selectedCountryId.value = '2'
  await vue.nextTick()
  assert.equal(state.phoneDial.value, '+355')
  assert.equal(state.form.value.phone, '+35555500123')
  state.selectedCountryId.value = '3'
  assert.equal(state.selectedDialCountry.value.iso, 'CA')
  state.changeDial('+971')
  state.selectedCountryId.value = '1'
  await vue.nextTick()
  assert.equal(state.phoneDial.value, '+971')
  state.form.value.name = 'Main venue'
  state.form.value.city_id = '1'
  state.setPoint(25.28, 51.53)
  await state.save()
  assert.equal(writes[0].phone, '+97155500123')
  state.readPhone(writes[0].phone)
  assert.equal(state.phoneNumber.value, '55500123')
  assert.equal(state.phoneDial.value, '+971')
})

test('pasting an international number replaces the code, clearing it leaves no orphan prefix', t => {
  const { state } = venue(t, true)
  state.countries.value = [{ id: '2', name: 'Albania' }]
  state.selectedCountryId.value = '2'
  assert.equal(state.phoneDial.value, '+355')
  state.phoneNumber.value = '00974 5550 0123'
  state.updatePhone()
  state.splitPastedPhone()
  assert.equal(state.phoneNumber.value, '55500123')
  assert.equal(state.phoneDial.value, '+974')
  assert.equal(state.form.value.phone, '+97455500123')
  state.phoneNumber.value = ''
  state.updatePhone()
  state.changeDial('+1')
  assert.equal(state.form.value.phone, '')
})

test('saving unrelated dashboard venue details leaves old local numbers untouched', async t => {
  const { state, writes } = venue(t)
  state.editingExisting.value = true
  state.editingId.value = 21
  state.countries.value = [{ id: '1', iso_code: 'QA' }]
  state.selectedCountryId.value = '1'
  state.form.value.phone = '5550 0123 ext 2'
  state.readPhone(state.form.value.phone)
  state.form.value.name = 'Indoor courts'
  state.form.value.city_id = '2'
  state.setPoint(25.28, 51.53)
  await vue.nextTick()
  await state.save()
  assert.equal(writes[0].phone, '5550 0123 ext 2')
})

test('dashboard and guided venue creation leave approval to the server and inherit currency', async t => {
  for (const guided of [false, true]) {
    const { state, writes } = venue(t, guided)
    Object.assign(state.form.value, { name:'Club', city_id:2, approval_status:'pending', currency_override:'EUR' })
    state.setPoint(25.28, 51.53)
    await state.save()
    assert.equal(writes.length,1)
    assert.equal('approval_status' in writes[0],false)
    assert.equal('eligibility_status' in writes[0],false)
    assert.equal(writes[0].currency_override,null)
  }
})

test('an inherited pending flag alone never prompts venue approval, but explicit moderation stays visible', () => {
  const legacy = { approval_status:'pending', eligibility_status:'eligible', admin_note:'' }
  assert.equal(venueNotice(legacy),'')
  assert.equal(venueNotice({ ...legacy, approval_status:'approved' }),'')
  assert.match(venueNotice({ ...legacy, eligibility_status:'paused' }), /paused/)
  assert.match(venueNotice({ ...legacy, eligibility_status:'ineligible' }), /restricted/)
  assert.match(venueNotice({ ...legacy, approval_status:'rejected' }), /restricted/)
  assert.match(venueNotice({ ...legacy, approval_status:'changes_requested' }), /requested changes/)
  assert.match(venueNotice({ ...legacy, submitted_at:'2026-12-20' }), /submitted/)
  assert.match(venueNotice({ ...legacy, previous_snapshot:{name:'Club'} }), /submitted/)
  assert.match(venueNotice({ ...legacy, admin_note:'Fix address' }), /Note/)
})

test('venue price overrides keep the country default separate and save the selected currency', async t => {
  const { state, writes } = venue(t)
  state.countries.value = [{ id:'1', name:'Qatar', currency_code:'QAR', currency_symbol:'QR' }]
  state.selectedCountryId.value = '1'
  state.form.value.name = 'Indoor courts'
  state.form.value.city_id = '2'
  state.setPoint(25.28, 51.53)
  assert.equal(state.resolvedGeo.value.currency, 'QAR')
  assert.ok(!state.currencyChoices.value.some(item => item.code === 'QAR'))
  state.editingExisting.value = true
  state.editingId.value = 21
  state.form.value.currency_override = 'USD'
  assert.equal(state.resolvedGeo.value.defaultCurrency, 'QAR')
  assert.equal(state.resolvedGeo.value.currency, 'USD')
  assert.equal(state.resolvedGeo.value.currencySymbol, null)
  await state.save()
  assert.equal(writes[0].currency_override, 'USD')
})

test('city selection centres the venue picker without supplying a pin', t => {
  const { state } = venue(t, true)
  state.form.value.city_id = '2'
  state.cities.value = [{ id:'2', name:'Doha' }]
  assert.equal(state.showMap.value, false)
  state.cities.value[0].latitude = '25.28'
  state.cities.value[0].longitude = '51.53'
  assert.deepEqual(state.cityCenter.value, [25.28, 51.53])
  assert.equal(state.showMap.value, false)
  assert.equal(state.hasMapPin.value, false)
  state.cities.value = []
  state.form.value.latitude = 0
  state.form.value.longitude = 0
  assert.equal(state.hasMapPin.value, false)
  state.form.value.longitude = 12
  assert.equal(state.showMap.value, true)
  state.form.value.latitude = state.form.value.longitude = null
  state.selectMethod('map')
  assert.equal(state.showMap.value, true)
  assert.equal(venue(t).state.showMap.value, false)
})

test('a blank venue name keeps the owner on the location form', async t => {
  const { state, writes } = venue(t)
  state.form.value.name = '   '
  state.form.value.city_id = '1'
  assert.equal(state.setupTitle.value, 'Add your venue location details')
  await state.saveAndContinue()
  assert.equal(state.tab.value, 'details')
  assert.equal(state.triedSave.value, true)
  assert.equal(writes.length, 0)
  state.editingExisting.value = true
  assert.equal(state.setupTitle.value, 'Edit your venue location details')
})

test('venue Continue moves through all steps without creating a record', async t => {
  const { state, writes, events } = venue(t)
  state.form.value.name = 'Test venue'
  state.form.value.city_id = '1'
  state.form.value.latitude = 0
  state.form.value.longitude = 12.4
  for (const step of ['map','schedule','review']) {
    await state.saveAndContinue()
    assert.equal(state.tab.value, step)
    assert.equal(writes.length, 0)
    assert.equal(events.length, 0)
  }
  await state.save()
  assert.equal(writes.length, 1)
  assert.equal(writes[0].latitude, 0)
  assert.equal(writes[0].longitude, 12.4)
  assert.equal('photos' in writes[0], false)
  assert.equal(writes[0].hours.length, 7)
  assert.equal(events[0][0], 'saved')
})

test('editing a venue leaves legacy images untouched and has no upload control', async t => {
  const { state, writes } = venue(t)
  state.editingExisting.value = true
  state.editingId.value = 22
  Object.assign(state.form.value, { name:'Gallery venue', city_id:1, photos:['original'], photo_url:'original' })
  state.setPoint(25.28, 51.53)
  await state.save()
  assert.equal(writes[0].id, 22)
  assert.equal('photos' in writes[0], false)
  assert.equal('photo_url' in writes[0], false)
  assert.doesNotMatch(venueSource, /PhotoOrderEditor|type="file"/)
})

test('reordering non-cover listing photos remains a content change for approval', () => {
  const live = {name:'Court',photo_url:'cover',photos:['cover','second','third']}
  const next = {...live,photos:movePhoto(live.photos,2,1)}
  assert.equal(contentChanged(next,live),true)
  assert.deepEqual(live.photos,['cover','second','third'])
})

test('venue validation sends users to the step needing attention', async t => {
  const { state, writes } = venue(t)
  await state.goVenueStep('review')
  assert.equal(state.tab.value, 'details')
  assert.match(state.errorMsg.value, /venue name/)
  state.form.value.name = 'Venue'
  state.form.value.city_id = 1
  state.form.value.latitude = 95
  state.form.value.longitude = 12
  await state.save()
  assert.equal(state.tab.value, 'map')
  assert.match(state.errorMsg.value, /Google Maps/)
  assert.equal(writes.length, 0)
})

test('venue cannot save after its settings fail to load', async t => {
  const { state, writes } = venue(t)
  state.form.value.name = 'Existing venue'
  state.form.value.city_id = 1
  state.loadFailed.value = true
  await state.save()
  assert.equal(writes.length, 0)
})

test('generic venue save cannot bypass the reviewed business transfer',async t=>{
  const {state:s,writes}=venue(t)
  s.form.value.name='Existing venue';s.form.value.city_id=1;s.editingExisting.value=true;s.editingId.value=1
  s.form.value.owner_user_id=99
  await s.save();assert.equal(writes.length,0);assert.match(s.errorMsg.value,/reviewed venue transfer/)
  s.form.value.owner_user_id='';s.form.value.business_id=20
  await s.save();assert.equal(writes.length,0)
})
test('existing venue detail updates omit ownership fields',async t=>{
  const {state:s,writes,drafts}=venue(t)
  s.form.value.name='Existing venue';s.form.value.city_id=1;s.editingExisting.value=true;s.editingId.value=1
  s.setPoint(25.28, 51.53)
  await s.save()
  assert.equal(writes.length,1);assert.equal('owner_user_id' in writes[0],false)
})

test('venue clears a corrected map error when continuing to opening hours', async t => {
  const { state, writes } = venue(t)
  state.form.value.name = 'Venue'
  state.form.value.city_id = 1
  state.tab.value = 'map'
  state.form.value.latitude = 95
  state.form.value.longitude = 50
  await state.saveAndContinue()
  assert.equal(state.tab.value, 'map')
  assert.ok(state.errorMsg.value)
  state.form.value.latitude = ''
  state.form.value.longitude = ''
  await state.saveAndContinue()
  assert.equal(state.tab.value, 'map')
  state.setPoint(25, 50)
  await state.saveAndContinue()
  assert.equal(state.tab.value, 'schedule')
  assert.equal(state.errorMsg.value, '')
  assert.equal(writes.length, 0)
})

test('both editors require a real point even when navigating directly or saving', async t => {
  for (const guided of [true, false]) {
    const { state, writes } = venue(t, guided)
    Object.assign(state.form.value, { name:'Test', city_id:2, address:'Gate 1' })
    for (const [latitude, longitude] of [[null,null], ['', ''], [0,0], [5,null], [' ',1], [false,3], [91,1], [2,-181]]) {
      Object.assign(state.form.value, { latitude, longitude })
      await state.goVenueStep('schedule')
      assert.equal(state.tab.value,'map')
      await state.goVenueStep('review')
      assert.equal(state.tab.value,'map')
      await state.save()
    }
    assert.equal(writes.length,0)
  }
})

test('guided venue uses country currency and saves the moved pin without an outdated link', async t => {
  const { state, writes } = venue(t, true)
  Object.assign(state.form.value, { name:'Test', city_id:2, currency_override:'USD' })
  for (const url of ['invalid', 'https://google.invalid.com/maps?q=25,51', 'https://www.google.com/maps?q=0,0']) {
    state.form.value.google_maps_url = url
    await state.goVenueStep('schedule')
    assert.equal(state.tab.value,'map')
  }
  assert.equal(state.coordsFromMapsUrl('https://www.google.com/maps/dir/30,50/25.28,51.53/@29,49,12z'), null)
  state.form.value.google_maps_url = 'https://www.google.com/maps/search/?api=1&query=25.28%2C51.53'
  await state.saveAndContinue()
  assert.equal(state.tab.value,'schedule')
  assert.equal(state.form.value.latitude,25.28)
  assert.equal(state.form.value.longitude,51.53)
  state.setPoint(26,53)
  assert.equal(state.form.value.google_maps_url,'')
  await state.save()
  assert.equal(writes[0].currency_override,null)
  assert.equal(writes[0].latitude,26)
  assert.equal(writes[0].longitude,53)
  assert.ok(!writes[0].google_maps_url)
})

test('a slow Google Maps response cannot overwrite a newer pin', async t => {
  let finish
  const { state } = venue(t, true, () => new Promise(resolve => { finish = resolve }))
  state.form.value.google_maps_url = 'https://maps.app.goo.gl/test'
  const pending = state.applyMapsLink()
  assert.equal(state.locating.value,true)
  state.setPoint(26,53)
  finish({success:true, data:{latitude:1,longitude:2}})
  await pending
  assert.equal(state.form.value.latitude,26)
  assert.equal(state.form.value.longitude,53)
  assert.equal(state.locating.value,false)
})

test('close guard preserves unsaved changes when draft storage fails', async t => {
  t.after(() => { clearDirty(); registerDraftSaver(null) })
  markDirty()
  registerDraftSaver(() => false)
  const failed = confirmDiscardIfDirty()
  resolveConfirm('extra')
  assert.equal(await failed, false)
  assert.equal(formDirty.value, true)
  registerDraftSaver(() => true)
  const saved = confirmDiscardIfDirty()
  resolveConfirm('extra')
  assert.equal(await saved, 'draft')
  assert.equal(formDirty.value, false)
})

test('venue final save blocks duplicate clicks and preserves state on API failure', async t => {
  const { state, writes, events, setWriter } = venue(t)
  state.form.value.name = 'Venue'
  state.form.value.city_id = 1
  state.setPoint(25, 50)
  let finish
  setWriter(() => new Promise(resolve => { finish = resolve }))
  const first = state.save()
  await state.save()
  assert.equal(writes.length, 1)
  finish({success:false, message:'Test save failure'})
  await first
  assert.equal(state.saving.value, false)
  assert.equal(state.form.value.name, 'Venue')
  assert.equal(events.length, 0)
  assert.match(state.errorMsg.value, /Test save failure/)
})

test('failed local draft save keeps the venue form open', t => {
  const { state, events, failDraft } = venue(t)
  failDraft()
  state.form.value.name = 'Unfinished venue'
  state.saveLocationDraftNow()
  assert.equal(events.length, 0)
  assert.match(state.errorMsg.value, /could not be saved/)
  assert.equal(state.form.value.name, 'Unfinished venue')
})

const validListing = () => ({ form: { name:'Tour', location_id:1, category:'hangout', sport_category:'Tour', description:'Guided tour.', base_price:200, slot_duration:60 }, hours:[{is_open:true, periods:[{open_time:'09:00', close_time:'18:00'}]}] })
test('listing review validates every required group and keeps optional extras optional', () => {
  const valid = validListing()
  for (const step of flow.LISTING_STEPS) assert.equal(flow.listingStepIssue(step.id, valid), null)
  assert.equal(flow.listingStepIssue('details', {...valid, form:{...valid.form, name:'  '}}).section, 'basic')
  assert.equal(flow.listingStepIssue('availability', {...valid, hours:[]}).section, 'schedule')
  assert.equal(flow.listingStepIssue('availability', {...valid, form:{...valid.form, slot_duration:0}}).section, 'timeslot')
  assert.equal(flow.listingStepIssue('availability', {...valid, hoursOutOfBounds:['Monday']}).section, 'schedule')
  assert.equal(flow.listingStepIssue('pricing', {...valid, form:{...valid.form, base_price:'Infinity'}}).section, 'pricing')
  assert.equal(flow.listingStepIssue('payments', {...valid, paymentError:'Choose a payment method'}).section, 'placement')
  for (const section of ['basic','images','schedule','timeslot','pricing','addons','resources','placement']) assert.ok(flow.listingStepFor(section))
})

// Exercise the component's real final-action handler with a delayed save.
const listingScript = parse(readFileSync(new URL('../src/pages/Listings.vue',import.meta.url),'utf8')).descriptor.scriptSetup.content
const handler = parseJs(listingScript, {sourceType:'module'}).program.body.find(node => node.type === 'FunctionDeclaration' && node.id.name === 'saveAndClose')
function listingSubmit(save, refresh = async () => {}) {
  const listingSaving = vue.ref(false), view = vue.ref('editor'), listingSaveError = vue.ref(''), pricingReminder = vue.ref(null)
  const submit = new Function('listingSaving','imageUploading','view','listingSaveError','save','toast','nextTick','pricingReminder','loadList',
    listingScript.slice(handler.start,handler.end)+'; return saveAndClose')(
    listingSaving,vue.ref(false),view,listingSaveError,save,{error:()=>{}},vue.nextTick,pricingReminder,refresh)
  return {submit, listingSaving, view, listingSaveError, pricingReminder}
}
test('listing saves once and closes before showing recommendations, even while the list refreshes', async () => {
  let writes = 0, finish, finishRefresh
  const result = {listing:{id:17, name:'Saved court'}, features:['dynamic']}
  const state = listingSubmit(
    () => { writes++; return new Promise(resolve => { finish = () => resolve(result) }) },
    () => new Promise(resolve => { finishRefresh = resolve }),
  )
  const pending = state.submit()
  await state.submit()
  assert.equal(writes,1)
  assert.equal(state.view.value,'editor')
  assert.equal(state.pricingReminder.value,null)
  finish()
  await new Promise(resolve => setImmediate(resolve))
  assert.equal(state.view.value,'list')
  assert.deepEqual(state.pricingReminder.value,result)
  assert.equal(state.listingSaving.value,false, 'the saved listing can reopen while the catalog refreshes')
  finishRefresh()
  await pending
  assert.equal(state.listingSaving.value,false)
})
test('validation failures and rejected saves keep the listing open without a success recommendation', async () => {
  for (const save of [async () => undefined, async () => { throw new Error('Save failed') }]) {
    const state = listingSubmit(save)
    await state.submit()
    assert.equal(state.view.value,'editor')
    assert.equal(state.pricingReminder.value,null)
    assert.equal(state.listingSaving.value,false)
  }
})
