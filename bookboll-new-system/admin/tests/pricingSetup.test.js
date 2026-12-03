import test from 'node:test'
import assert from 'node:assert/strict'
import { missingPricingSetup, pricingSetupGate } from '../src/lib/pricingSetup.js'
const base = () => ({ enabled:false, groups:[], form:{base_price:100,extension_pricing:'none',extension_value:0} })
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
  assert.deepEqual(missingPricingSetup(state),['dynamic'])
})
test('skip is remembered for the open editor and reset for another listing', () => {
  const gate=pricingSetupGate()
  gate.skip(['dynamic'])
  assert.deepEqual(gate.missing(['dynamic','extension']),['extension'])
  gate.skip(['extension'])
  assert.deepEqual(gate.missing(['dynamic','extension']),[])
  gate.reset()
  assert.deepEqual(gate.missing(['dynamic','extension']),['dynamic','extension'])
})
