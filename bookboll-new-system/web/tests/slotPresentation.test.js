import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { compile, createSSRApp } from 'vue'
import { renderToString } from '@vue/server-renderer'
import { Check, Sun, Minus, Plus } from 'lucide-vue-next'

// Render the real slot template with isolated availability; never place real holds for UI checks.
const source=readFileSync(new URL('../src/customer/pages/ListingDetail.vue',import.meta.url),'utf8')
const template=source.match(/<div v-for="s in visibleSlots"[\s\S]*?<\/div>\s*<\/div>\s*<\/div>/)[0]
const render=compile(template)
async function slot(overrides={},extra={}) {
  const s={start_time:'6:00 PM',end_time:'7:00 PM',available:true,price:100,spacesLeft:2,remaining:2,capacity:4,...overrides}
  return renderToString(createSSRApp({components:{Check,Minus,Plus},render,setup:()=>({visibleSlots:[s],selectedSet:new Set(),selectionPending:false,saving:false,selectionUsesLastSpace:()=>false,tierClass:()=> 'tier-mid',toggleSlot:()=>{},periodIcon:()=>Sun,dayPeriod:()=> 'night',fmtTime:t=>t,cur:'QAR',selectMode:false,isDisc:()=>false,priceFor:s=>s.price,showSpacesLeft:true,...extra})}))
}
test('slots preserve both times, price, tier, day-period icon and remaining capacity', async()=>{
  const html=await slot()
  for(const text of ['6:00 PM','7:00 PM','QAR 100','2 left','tier-mid','p-night','aria-pressed="false"']) assert.ok(html.includes(text),text)
})
test('selected extension shows discounted and original prices plus capacity at the same time', async()=>{
  const html=await slot({}, {selectedSet:new Set(['6:00 PM']),isDisc:()=>true,priceFor:()=>80})
  for(const text of ['aria-pressed="true"','QAR 80','>100</s>','↓ Extension','2 left','lucide-check']) assert.ok(html.includes(text),text)
})
test('host selection retains base price and unavailable reasons are disabled', async()=>{
  const host=await slot({}, {selectMode:true,isDisc:()=>true,priceFor:()=>80})
  assert.ok(host.includes('QAR 100'));assert.ok(!host.includes('↓ Extension'))
  for(const [props,label] of [[{siblingTaken:true},'In this event'],[{past:true},'Passed'],[{capacity:4},'Full'],[{capacity:1},'Booked']]){
    const html=await slot({available:false,...props})
    assert.match(html,/disabled/);assert.ok(html.includes(label));assert.ok(!html.includes('QAR'))
  }
})

test('a listing that hides remaining spaces keeps everything else on the slot', async () => {
  // Presentation only: the time, the price and whether it can be booked are
  // untouched — just the "N left" label is gone.
  const html = await slot({}, { showSpacesLeft: false })
  assert.equal(html.includes('2 left'), false)
  for (const text of ['6:00 PM', '7:00 PM', 'QAR 100', 'aria-pressed="false"']) assert.ok(html.includes(text), text)
})

test('an overlapping selection explains why the remaining place cannot be booked', async () => {
  const html = await slot({}, { selectionUsesLastSpace: () => true })
  assert.match(html, /disabled/)
  assert.match(html, /Overlaps your selection/)
})

test('the slot stepper has accessible controls and keeps counts separate from availability', async () => {
  const settings = {selectedSet: new Set(['6:00 PM']), showSpacesLeft: false}
  const props = {adjustable: true, count: 1, limit: 3, total: 100, remaining: 3}
  const one = await slot(props, settings)
  assert.match(one, /Slots at this time/)
  assert.match(one, /aria-label="Decrease slots at 6:00 PM" disabled/)
  assert.doesNotMatch(one, /aria-label="Increase slots at 6:00 PM" disabled/)
  assert.doesNotMatch(one, /3 left/)
  const three = await slot({...props, count: 3, total: 260, remaining: 1, rates: new Map([[80,2],[100,1]])}, settings)
  for (const label of ['aria-label="Increase slots at 6:00 PM" disabled', 'aria-live="polite"', 'Limit reached', 'QAR 260', '2 × QAR 80', '1 × QAR 100']) {
    assert.ok(three.includes(label), label)
  }
  assert.doesNotMatch(three, /1 left/)
  const single = await slot({capacity: 1, remaining: 0}, settings)
  assert.doesNotMatch(single, /Slots at this time|Decrease slots|Increase slots/)
})
