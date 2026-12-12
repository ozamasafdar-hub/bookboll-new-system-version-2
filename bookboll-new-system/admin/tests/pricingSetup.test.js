import test from 'node:test'
import assert from 'node:assert/strict'
import { missingPricingSetup } from '../src/lib/pricingSetup.js'
import { listingStepIssue } from '../src/lib/creationFlow.js'
const base = () => ({ enabled:false, groups:[], form:{base_price:100,extension_pricing:'none',extension_value:0,last_minute_offer:{enabled:true},comeback_offer:{enabled:true}} })

test('recommends each missing offer and removes only the enabled one', () => {
  const state=base(); state.form.last_minute_offer=null; state.form.comeback_offer={enabled:false}
  assert.deepEqual(missingPricingSetup(state),['dynamic','extension','last_minute','comeback'])
  state.form.last_minute_offer={enabled:true,discount_pct:15,window_minutes:90}
  assert.deepEqual(missingPricingSetup(state),['dynamic','extension','comeback'])
})

test('blocks invalid enabled offer settings, but lets disabled settings be saved', () => {
  const form={last_minute_offer:{enabled:true,discount_pct:15,window_minutes:0}}
  assert.match(listingStepIssue('extras',{form}).message,/last-minute/)
  form.last_minute_offer.window_minutes=90
  assert.equal(listingStepIssue('extras',{form}),null)
  form.last_minute_offer.discount_pct=101
  assert.match(listingStepIssue('extras',{form}).message,/last-minute/)
  form.last_minute_offer.enabled=false
  assert.equal(listingStepIssue('extras',{form}),null)
  form.comeback_offer={enabled:true,discount_pct:0}
  assert.match(listingStepIssue('extras',{form}).message,/comeback/)
})
test('enabling toggles without configuring prices still needs the reminder', () => {
  const state=base(); state.enabled=true; state.form.extension_pricing='percent'
  assert.deepEqual(missingPricingSetup(state),['dynamic','extension'])
  state.groups=[{id:'unused',price:150,start_time:'09:00',end_time:'11:00',days:''},
    {id:'base',price:100,start_time:'09:00',end_time:'11:00',days:'1'}]
  assert.deepEqual(missingPricingSetup(state),['dynamic','extension'])
})
test('painted prices and named groups with weekdays count towards setup, alongside valid extension discounts', () => {
  const state=base(); state.enabled=true
  state.groups=[{id:'painted',name:'Grid 140',price:140,start_time:'09:00',end_time:'11:00',days:'0'}]
  assert.deepEqual(missingPricingSetup(state),['extension'])
  state.groups=[{id:'peak',name:'Peak hours',price:140,start_time:'18:00',end_time:'22:00',days:['monday','friday']}]
  state.form.extension_pricing='percent'; state.form.extension_value=20
  assert.deepEqual(missingPricingSetup(state),[])
  state.form.extension_value=100
  assert.deepEqual(missingPricingSetup(state),['extension'])
  state.form.extension_pricing='flat'; state.form.extension_value=25
  assert.deepEqual(missingPricingSetup(state),[])
  state.enabled=false
  assert.deepEqual(missingPricingSetup(state),[])
})
