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
