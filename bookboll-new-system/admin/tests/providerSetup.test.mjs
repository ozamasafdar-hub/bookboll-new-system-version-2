import test from 'node:test'
import assert from 'node:assert/strict'
import { canAccessPage, CAP } from '../src/lib/permissions.js'
import { setupBookingDraftKey, setupBookingForEdit, setupAvailability, setupListings, setupState, rememberSetup, completeSetup, venueForSetup } from '../src/lib/providerSetup.js'

test('setup is for provider owners with both catalogue and website controls', () => {
  assert.equal(canAccessPage('/setup','provider_admin'), true)
  for (const role of ['facility_admin','provider_supervisor','provider_viewer','staff','admin','super_admin',null]) {
    assert.equal(canAccessPage('/setup',role,{grant:[CAP.MANAGE_LISTINGS,CAP.MANAGE_WEBSITE]}), false)
  }
  for (const cap of [CAP.MANAGE_LISTINGS,CAP.MANAGE_WEBSITE]) {
    assert.equal(canAccessPage('/setup','provider_admin',{revoke:[cap]}),false)
  }
})

test('only an accessible venue can be resumed', () => {
  const venues = [{id:'4'}, {id:7}]
  assert.equal(venueForSetup(venues,'7'),'7')
  assert.equal(venueForSetup(venues,999),'4')
  assert.equal(venueForSetup([],7),'')
})

test('catalogue keeps booking and membership rows separate and excludes other venues', () => {
  const refs = {venues:[{id:11}],listings:[{id:3,location_id:'11',name:'Court',approval_status:'pending'}, {id:4,location_id:12}]}
  const drafts = [{id:3,venue_id:11,name:'Pass',is_draft:true},{id:5,location_id:12}]
  const rows = setupListings(refs,drafts)
  assert.deepEqual(rows.map(r=>[r.kind,r.name,r.draft,r.pending]),[['Booking','Court',false,true],['Membership','Pass',true,false]])
  assert.equal(rows[1].source,drafts[0])
})

test('resume state is private to this user and business and contains only a venue and editor flag', t => {
  const old = Object.getOwnPropertyDescriptor(globalThis,'localStorage')
  const store = new Map()
  Object.defineProperty(globalThis,'localStorage',{configurable:true,value:{
    getItem:key=>store.get(key),setItem:(key,val)=>store.set(key,val),removeItem:key=>store.delete(key),
  }})
  t.after(()=>{ if (old) Object.defineProperty(globalThis,'localStorage',old)
    else delete globalThis.localStorage })
  const owner = {role:'provider_admin',id:1,business_id:9,email:'owner@example.test'}
  const other = {...owner,business_id:8}
  rememberSetup(owner,123,true)
  assert.deepEqual(setupState(owner),{venue:'123',website:true})
  assert.equal(setupState(other),null)
  assert.equal(setupState({...owner,id:2}),null)
  rememberSetup({...owner,role:'staff'},234)
  assert.equal(store.size,1)
  rememberSetup(other,345)
  completeSetup(owner)
  assert.equal(setupState(owner),null)
  assert.deepEqual(setupState(other),{venue:'345',website:false})
})

test('each venue follows its own city module switches', () => {
  const cities = [{id:1,module_listings:false},{id:2,module_classes:false}]
  assert.deepEqual(setupAvailability({city_id:'1'},cities),{booking:false,membership:true})
  assert.deepEqual(setupAvailability({city_id:2},cities),{booking:true,membership:false})
  assert.deepEqual(setupAvailability({city_id:3},cities),{booking:true,membership:true})
})

test('editing an existing booking has its own draft within the owner and venue', () => {
  const draft = setupBookingDraftKey(1,2,3)
  assert.equal(draft,'setup_listing_1_2_3')
  const keys = [draft, setupBookingDraftKey(1,2,3,4), setupBookingDraftKey(1,2,3,5),
    setupBookingDraftKey(1,9,3,4), setupBookingDraftKey(1,2,8,4), setupBookingDraftKey(7,2,3,4)]
  assert.equal(new Set(keys).size, keys.length)
})

test('a saved booking opens only with a matching dashboard record for the selected venue', () => {
  const listing = {id:'21',location_id:'5',name:'Court',base_price:125}
  const detail = {success:true,data:{listing}}
  assert.equal(setupBookingForEdit(detail,21,5),listing)
  for (const [res,id,venue] of [[detail,22,5],[detail,21,6],[{success:false,data:{listing}},21,5],
    [{success:true,data:{}},21,5],[undefined,21,5]]) {
    assert.throws(() => setupBookingForEdit(res,id,venue),/Could not open/)
  }
})
