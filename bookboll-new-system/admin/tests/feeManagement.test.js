import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse } from '@vue/compiler-sfc'
import { ref, computed } from 'vue'
const source = parse(readFileSync(new URL('../src/components/BusinessFeeManagement.vue',import.meta.url),'utf8')).descriptor.scriptSetup.content.replace(/^import .*$/gm,'')
const state = { overrides:{marketplace:null,website:null},revision:'rev1',history:[],venues:[{id:1,name:'First venue',overrides:{},business_rates:{},geography:{marketplace:{rate:15},website:{rate:10}},listings:[{id:11,name:'Court A',fixed:{}},{id:12,name:'Court B',fixed:{}}]},{id:2,name:'Second venue',overrides:{},business_rates:{},geography:{marketplace:{rate:15},website:{rate:10}},listings:[{id:21,name:'Court C',fixed:{}}],memberships:[{id:11,name:'Class pack'}]}] }
function setup(request, props={business:{business_id:7}}) {
 const emitted=[]
 const ui=new Function('ref','computed','onMounted','defineProps','defineEmits','managementRequest','pushToast',source+';return {load,preview,save,state,rates,enabled,scope,venueIds,listingIds,membershipIds,reason,review,confirmed,error,busy,canReview,payload,endpoint,listingCounts}') (ref,computed,()=>{},()=>props,()=>((...args)=>emitted.push(args)),request,()=>{})
 return {ui,emitted}
}
test('fee review counts bookings and memberships separately for included and unchanged listings', () => {
 const {ui} = setup()
 assert.equal(ui.listingCounts(0,1),'1 membership')
 assert.equal(ui.listingCounts(1,0),'1 booking listing')
 assert.equal(ui.listingCounts(3,2),'3 booking listings and 2 memberships')
 assert.equal(ui.listingCounts(0,0),'0 listings')
})
test('selected venue excludes duplicate individual children and preserves unselected channel',async()=>{
 const {ui}=setup(async()=>({ok:true,data:structuredClone(state)}));await ui.load()
 ui.enabled.value=['marketplace'];ui.rates.value.marketplace=0;ui.scope.value='selected';ui.venueIds.value=[1];ui.listingIds.value=[11,21];ui.membershipIds.value=[11];ui.reason.value='Agreed selected rates'
 assert.deepEqual(ui.payload(),{marketplace:0,website:null,channels:['marketplace'],scope:'selected',venue_ids:[1],listing_ids:[21],membership_ids:[11],reason:'Agreed selected rates',revision:'rev1'})
 assert.equal(ui.canReview.value,true)
 ui.scope.value='all';assert.deepEqual(ui.payload().venue_ids,[]);assert.deepEqual(ui.payload().listing_ids,[]);assert.deepEqual(ui.payload().membership_ids,[])
})
test('no write happens until server review and explicit confirmation; save uses reviewed payload',async()=>{
 const calls=[], {ui}=setup(async(path,options)=>{calls.push({path,options});return {ok:true,data:options?{review_token:'signed-review',rows:[]}:structuredClone(state),message:'Saved'}})
 await ui.load();ui.enabled.value=['website'];ui.rates.value.website=7;ui.reason.value='Reviewed website fee'
 await ui.save();assert.equal(calls.length,1)
 await ui.preview();assert.equal(calls[1].path,'/admin/businesses/7/booking-fees/preview');assert.equal(calls[1].options.method,'POST')
 await ui.save();assert.equal(calls.length,2)
 ui.confirmed.value=true;ui.rates.value.website=99;await ui.save()
 assert.equal(calls[2].options.body.website,7);assert.equal(calls[2].options.body.confirmed,true);assert.equal(calls[2].options.body.review_token,'signed-review')
})
test('venue endpoint, empty selection and failed review cannot submit fee changes',async()=>{
 const {ui}=setup(async(path,options)=>options?{ok:false,message:'Settings changed. Review again.'}:{ok:true,data:structuredClone(state)},{venue:{id:4,name:'Venue'}})
 await ui.load();assert.equal(ui.endpoint.value,'/admin/venues/4/booking-fees')
 ui.enabled.value=['marketplace'];ui.reason.value='Agreed rate';ui.scope.value='selected';assert.equal(!!ui.canReview.value,false)
 ui.listingIds.value=[11];await ui.preview();assert.equal(ui.review.value,null);assert.match(ui.error.value,/Settings changed/)
})
