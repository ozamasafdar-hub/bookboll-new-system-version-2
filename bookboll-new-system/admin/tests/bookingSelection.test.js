import test from 'node:test'
import assert from 'node:assert/strict'
import {readFileSync} from 'node:fs'
const dataUrl = source => 'data:text/javascript;base64,'+Buffer.from(source).toString('base64')
const slotsUrl = new URL('../src/lib/slots.js',import.meta.url).href
const specialSource = readFileSync(new URL('../src/lib/specialDays.js',import.meta.url),'utf8')
  .replace("import { apiFetch } from './api.js'",'const apiFetch=()=>{throw Error("No network in selection tests")}')
  .replace("'./slots.js'",JSON.stringify(slotsUrl))
const source = readFileSync(new URL('../src/lib/bookingSelection.js',import.meta.url),'utf8')
  .replace("'./specialDays.js'",JSON.stringify(dataUrl(specialSource)))
  .replace("'./slots.js'",JSON.stringify(slotsUrl))
const {weeklyDates,scheduledSlots,slotKey}=await import(dataUrl(source))

test('four Mondays cross month boundaries without losing a day',()=>{
  assert.deepEqual(weeklyDates('2027-01-25',[1],4),['2027-01-25','2027-02-01','2027-02-08','2027-02-15'])
  assert.deepEqual(weeklyDates('2027-01-25',[1,3],2),['2027-01-25','2027-01-27','2027-02-01','2027-02-03'])
  assert.deepEqual(weeklyDates('2027-01-25',[1],0),[])
  assert.deepEqual(weeklyDates('2027-01-25',[1],13),[])
})

test('multiple times on different dates have distinct keys',()=>{
  const a={booking_date:'2027-01-25',start_time:'18:00',end_time:'19:00'}
  assert.notEqual(slotKey(a),slotKey({...a,booking_date:'2027-02-01'}))
  assert.notEqual(slotKey(a),slotKey({...a,start_time:'19:00',end_time:'20:00'}))
})

test('each recurring date uses its own dynamic price and occupied times',()=>{
  const listing={id:'1',location_id:'2',slot_duration:60,base_price:100,buffer_time:0}
  const data={pricing_cells:[{day_of_week:1,slot_time:'18:00',direct_price:150}],existing_bookings:[{start_time:'19:00',end_time:'20:00'}]}
  const monday=scheduledSlots(listing,'2027-01-25',data)
  assert.equal(monday.find(s=>s.start_time==='18:00').price,150)
  assert.equal(monday.find(s=>s.start_time==='19:00').blocked,true)
  assert.equal(monday.find(s=>s.start_time==='18:00').blocked,false)
  assert.equal(scheduledSlots(listing,'2027-01-26',data).find(s=>s.start_time==='18:00').price,100)
})
