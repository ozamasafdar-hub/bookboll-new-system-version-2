import test from 'node:test'
import assert from 'node:assert/strict'
import { nextTick } from 'vue'
import { setupComponent } from './helpers/componentSetup.mjs'

test('link setup keeps exact totals, scopes selection and emits the chosen deadline',async t=>{
  const rows=[0,1,2].map(index=>({index,date:'2027-04-20',start_time:'18:00',end_time:'19:00',amount:100}))
  const {state:s,events,stop}=setupComponent('BookingLinkSetup',{rows,currency:'QAR',rate:5})
  t.after(stop)
  assert.equal(s.timeout.value,'never')
  s.total.value=100;await nextTick()
  assert.deepEqual(s.allocation.value.map(r=>r.collect),[33.34,33.33,33.33])
  s.total.value=1000;await nextTick()
  assert.deepEqual(s.allocation.value.map(r=>r.collect),[333.34,333.33,333.33])
  s.selected.value=[0,2];s.mode.value='separate';s.amounts.value={0:40,1:100,2:200};s.timeout.value='10';await nextTick()
  const config=events.filter(e=>e[0]==='change').at(-1)[1]
  assert.deepEqual(config.slot_indices,[0,2]);assert.deepEqual(config.amounts,{0:40,2:200})
  assert.equal(config.cancel_after_minutes,10);assert.equal(config.valid,true)
  s.selected.value=[];await nextTick()
  assert.equal(events.at(-1)[1].valid,false)
})


test('combining three slots at the same time keeps the editable total in currency units', t => {
  const rows = [0,1,2].map(index => ({index,date:'2027-04-20',start_time:'18:00',end_time:'19:00',amount:33.3}))
  const {state:s, events, stop} = setupComponent('BookingLinkSetup',{rows,currency:'QAR',rate:5})
  t.after(stop)
  assert.equal(s.total.value, 99.9)
  assert.equal(events.at(-1)[1].amount, 99.9)
  assert.deepEqual(s.allocation.value.map(row => row.collect), [33.3,33.3,33.3])
})

test('missing currency cannot crash link settings or silently create a payment',async t=>{
  const {state:s,events,props,stop}=setupComponent('BookingLinkSetup',{rows:[{index:0,date:'2027-04-20',start_time:'18:00',end_time:'19:00',amount:100}],currency:'',rate:5})
  t.after(stop)
  assert.equal(s.money(100),'100')
  assert.equal(events.at(-1)[1].valid,false)
  assert.match(s.validationMessage.value,/currency/)
  props.currency='QAR';await nextTick()
  assert.equal(events.at(-1)[1].valid,true)
  assert.match(s.money(100),/QAR/)
})

test('validation identifies empty selection and the exact invalid amount',async t=>{
  const {state:s,stop}=setupComponent('BookingLinkSetup',{rows:[{index:0,amount:100},{index:1,amount:100}],currency:'QAR',rate:5})
  t.after(stop)
  s.total.value='';await nextTick()
  assert.equal(s.validate(),false)
  assert.equal(s.showErrors.value,true)
  assert.equal(s.validationMessage.value,'Enter an amount greater than zero.')
  s.mode.value='separate';s.amounts.value={0:40,1:0};await nextTick()
  assert.equal(s.amountInvalid(s.amounts.value[0]),false)
  assert.equal(s.amountInvalid(s.amounts.value[1]),true)
  assert.match(s.validationMessage.value,/each selected booking/)
  s.amounts.value[1]=60;await nextTick()
  assert.equal(s.validate(),true)
  s.selected.value=[];await nextTick()
  assert.equal(s.validationMessage.value,'Select at least one booking below.')
})
