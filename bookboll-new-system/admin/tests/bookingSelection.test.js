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

const {validSpecialWindows, specialWindowLabel, slotInWindows} = await import(dataUrl(specialSource))
const night = { id:'1-4', location_id:'2', listing_id:null, date:'2026-12-31', open_time:'10:00', close_time:'02:00', custom_price:125 }
const listing = {id:'1', location_id:'2', slot_duration:60, base_price:80}

test('overnight exception windows accept earlier closes, flag overlaps and clearly label the next day',()=>{
  assert.equal(validSpecialWindows([night]), true)
  assert.equal(specialWindowLabel(night), '10:00 AM – 2:00 AM (next day)')
  assert.equal(validSpecialWindows([night,{open_time:'23:00',close_time:'23:30'}]), false)
  assert.equal(validSpecialWindows([night,{open_time:'07:00',close_time:'10:00'}]), true)
  assert.equal(validSpecialWindows([{open_time:'14:00',close_time:'14:00'}]), false)
  assert.equal(validSpecialWindows([{open_time:'00:00',close_time:'00:00'}]), true)
  assert.equal(validSpecialWindows([{open_time:'17:00',close_time:'00:00'}]), true)
})

test('bookable starts keep the true calendar date, exception price and regular hours after the overnight close',()=>{
  const data={special_days:[night],listing_hours:[{day_of_week:5,is_open:true,open_time:'00:00',close_time:'04:00'}]}
  const first=scheduledSlots(listing,night.date,data)
  assert.equal(first.length,14)
  assert.equal(first[0].start_time,'10:00')
  assert.equal(first.at(-1).start_time,'23:00')
  const next=scheduledSlots(listing,'2027-01-01',data)
  assert.deepEqual(next.map(s=>[s.start_time,s.price]),[['00:00',125],['01:00',125],['02:00',80],['03:00',80]])
  assert(next.every(s=>s.booking_date==='2027-01-01'))
  data.special_days.push({...night,id:'2-5',date:'2027-01-01',is_closed:true})
  assert.deepEqual(scheduledSlots(listing,'2027-01-01',data),[])
})

test('an offset slot may cross midnight once and the next grid resumes in step unless the next day is closed',()=>{
  const data={special_days:[{...night,open_time:'21:30'}],listing_hours:[{day_of_week:5,is_open:false}]}
  const crossing=scheduledSlots(listing,night.date,data).at(-1)
  assert.equal(crossing.start_time,'23:30')
  assert.equal(crossing.end_time,'00:30')
  assert.equal(slotInWindows(crossing,[{openMins:1290,closeMins:1560}]),true)
  assert.equal(slotInWindows(crossing,[{openMins:1290,closeMins:1440}]),false)
  assert.deepEqual(scheduledSlots(listing,'2027-01-01',data).map(s=>s.start_time),['00:30'])
  data.special_days.push({...night,id:'2-5',date:'2027-01-01',is_closed:true})
  assert.deepEqual(scheduledSlots(listing,night.date,data).map(s=>s.start_time),['21:30','22:30'])
})
