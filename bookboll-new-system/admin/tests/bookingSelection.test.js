import test from 'node:test'
import assert from 'node:assert/strict'
import {readFileSync} from 'node:fs'
import { ref, nextTick } from 'vue'
import * as slots from '../src/lib/slots.js'
import { setupComponent } from './helpers/componentSetup.mjs'
const dataUrl = source => 'data:text/javascript;base64,'+Buffer.from(source).toString('base64')
const slotsUrl = new URL('../src/lib/slots.js',import.meta.url).href
const specialSource = readFileSync(new URL('../src/lib/specialDays.js',import.meta.url),'utf8')
  .replace("import { apiFetch } from './api.js'",'const apiFetch=()=>{throw Error("No network in selection tests")}')
  .replace("'./slots.js'",JSON.stringify(slotsUrl))
const source = readFileSync(new URL('../src/lib/bookingSelection.js',import.meta.url),'utf8')
  .replace("'./specialDays.js'",JSON.stringify(dataUrl(specialSource)))
  .replace("'./slots.js'",JSON.stringify(slotsUrl))
const bookingSelection = await import(dataUrl(source))
const {weeklyDates,scheduledSlots,slotKey} = bookingSelection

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

const day = '2027-01-25'
const time = { booking_date:day, start_time:'18:00', end_time:'19:00' }
const court = { ...listing, max_bookings_per_slot:4, slot_count_limit:3 }

test('holds, order caps and shared resources limit each time independently of players', () => {
  const { slotAvailability } = slots
  const held = { ...time, id:null }
  const used = { ...time, id:'7', units:2 }
  const scarce = { ...court, resource_limits:[{total:5, per_booking:2, used:[used, { ...held, units:1 }]}] }
  assert.equal(slotAvailability(time, {capacity:40}), 1)
  assert.equal(slotAvailability(time, court), 3)
  assert.equal(slotAvailability(time, court, [held, held]), 2)
  assert.equal(slotAvailability(time, scarce, [held, used]), 1)
  assert.equal(slotAvailability(time, scarce, [held, used], [], 7), 2)
  assert.equal(slotAvailability(time, scarce, [held, used], [{...time,start_time:'18:30',quantity:1}]), 0)
  assert.equal(slotAvailability(time, court, [held, held, held, held]), 0)
})

test('flexible starts use the peak count, retaining the selected time’s own allowance', () => {
  const listing = { ...court, start_time_mode:'flexible' }
  const earlier = { ...time, end_time:'18:30' }
  const later = { ...time, start_time:'18:30' }
  const picks = [{ ...time, quantity:2 }, { ...later, quantity:1 }]
  assert.equal(slots.slotAvailability(time, listing, [earlier, later], picks), 2)
  assert.equal(slots.slotAvailability(later, listing, [earlier, later], picks), 1)
  assert.equal(slots.slotAvailability(time, court, [earlier, later], picks), 1)
})

test('overnight bookings, adjacent dates in a draft and buffers use the same boundaries', () => {
  const late = { ...time, start_time:'23:30', end_time:'00:30' }
  const early = { booking_date:'2027-01-26', start_time:'00:00', end_time:'01:00' }
  assert.equal(slots.slotAvailability(early, court, [{ ...late, day_offset:-1 }, { ...late, day_offset:0 }]), 3)
  assert.equal(slots.slotAvailability(early, listing, [{ ...late, day_offset:-1 }]), 0)
  assert.equal(slots.slotAvailability(late, listing, [{ ...early, day_offset:1 }]), 0)
  assert.equal(slots.slotAvailability(early, court, [], [{ ...late, quantity:2 }]), 2)
  const next = { ...time, start_time:'19:00', end_time:'20:00' }
  assert.equal(slots.slotAvailability(next, listing, [time]), 1)
  assert.equal(slots.slotAvailability(next, { ...listing, buffer_time:15 }, [time]), 0)
})

async function drawer(t, listing, occupancy = () => ({}), create = () => ({success:true,data:{}})) {
  const writes = []
  const { state:s, stop, props } = setupComponent('NewBookingDrawer', {
    open:false, presetDate:day, presetVenueId:'2', presetListingId:'1', presetStartTime:'18:00',
  }, {
    '../lib/slots.js':slots,
    '../lib/bookingSelection.js':bookingSelection,
    '../lib/currentUser.js':{useCurrentUser:()=>({isProviderScoped:ref(false),role:ref('super_admin'),isSuperAdmin:ref(true),isCountryAdmin:ref(false),currentOwnerUserId:ref(null),can:()=>true})},
    '../lib/jurisdiction.js':{useJurisdiction:()=>({inJurisdictionLoc:()=>true})},
    '../lib/calendarDate.js':{localCalendarDate:()=>day},
    '../lib/bookings.js':{
      fetchBookingLookups:async () => ({success:true,data:{
        locations:[{id:2,status:'active',currency:'QAR'}],
        listings:[{...listing,status:'active',add_ons:[{id:'ball',price:5}]}],
      }}),
      fetchBookingOccupancy:async (_,date) => ({success:true,data:occupancy(date)}),
      createDashboardBooking:async body => { writes.push(body); return create() },
      firstError:res => res.errors.capacity[0],
    },
  })
  t.after(stop)
  props.open = true
  await new Promise(resolve => setImmediate(resolve))
  s.step.value = 1
  return { s, writes }
}

test('new bookings offer only a walk-in or a selected customer and never request a claim link', async t => {
  for (const walkIn of [false, true]) {
    const { s, writes } = await drawer(t, court)
    s.nextStep()
    assert.equal(s.step.value, 2)
    assert.deepEqual(s.customerModes.map(m => m.id), ['skip', 'existing'])
    assert.equal(s.customerMode.value, 'skip')
    assert.equal(s.validateStep(), true)
    s.chooseCustomerMode('existing')
    assert.equal(s.validateStep(), false)
    s.selectCustomer({ id: '9', full_name: 'Test customer' })
    if (walkIn) s.chooseCustomerMode('skip')
    s.nextStep()
    assert.equal(s.step.value, 3)
    s.paymentChoice.value = 'arrival'
    s.paymentMethod.value = 'cash'
    await s.save()
    assert.equal(writes.length, 1)
    assert.equal(writes[0].customer_id, walkIn ? null : '9')
    assert.equal('walk_in_channel' in writes[0], false)
    assert.equal('walk_in_contact' in writes[0], false)
  }
})

test('calendar preset selects one slot, stepper caps quantity and payment rows align with create rows', async t => {
  const {s,writes} = await drawer(t, { ...court, listing_type:'per_person' }, () => ({existing_bookings:[time,time]}))
  assert.equal(s.bookingCount.value, 1)
  const chosen = s.picks.value[0]
  assert.equal(chosen.remaining, 2)
  s.changeQuantity(chosen, -1)
  assert.equal(chosen.quantity, 1)
  s.changeQuantity(chosen, 1)
  s.changeQuantity(chosen, 1)
  assert.equal(chosen.quantity, 2)
  assert.equal(chosen.end_time, '19:00')
  s.toggleSlot(s.slots.value.find(slot => slot.start_time === '19:00'))
  assert.equal(s.bookingCount.value, 3)
  assert.equal(s.picks.value.length, 2)
  s.players.value = 2
  s.setAddonQty('ball', 1)
  s.promoApplied.value = { id:5, discount_type:'percentage', discount_value:10 }
  assert.equal(s.batchTotal.value, 445.5)
  assert.equal(s.discountAmount.value, 49.5)
  assert.deepEqual(s.linkRows.value.map(row => [row.index, row.label, row.amount]), [
    [0,'Slot 1 of 2',148.5], [1,'Slot 2 of 2',148.5], [2,'',148.5],
  ])
  s.paymentChoice.value = 'link'
  s.paymentMethod.value = 'cash'
  s.linkPlan.value = {valid:true,mode:'separate',slot_indices:[0,2],amounts:{0:148.5,2:148.5}}
  s.step.value = 3
  await s.save()
  assert.equal(writes.length, 1)
  assert.deepEqual(writes[0].slots, [time,time,{...time,start_time:'19:00',end_time:'20:00'}].map(row => ({...row,total:148.5,discount:16.5})))
  assert.equal(writes[0].players, 2)
  assert.deepEqual(writes[0].addons, [{id:'ball',quantity:1,unit_price:5}])
  assert.deepEqual(writes[0].payment_link_plan.slot_indices, [0,2])
})

test('weekly repeats preserve quantity and local price, skipping times with insufficient inventory', async t => {
  const {s} = await drawer(t, court, date => date === '2027-02-01'
    ? {existing_bookings:[time,time,time].map(row => ({...row,booking_date:date}))}
    : date === '2027-02-08' ? {pricing_cells:[{day_of_week:1,slot_time:'18:00',direct_price:90}]} : {})
  s.changeQuantity(s.picks.value[0], 1)
  s.repeatDays.value = [1]
  s.repeatWeeks.value = 3
  await s.addRecurring()
  assert.deepEqual(s.picks.value.map(p => [p.booking_date,p.quantity,p.price]), [[day,2,80],['2027-02-08',2,90]])
  assert.match(s.repeatNotice.value, /2027-02-01/)
  assert.equal(s.batchTotal.value, 340)
  s.toggleSlot(s.picks.value[0])
  assert.equal(s.bookingCount.value, 2)
  s.listingId.value = ''
  await nextTick()
  assert.equal(s.bookingCount.value, 0)
})

test('a newly full time cannot proceed and no quantity is silently reduced', async t => {
  let rows = []
  const {s} = await drawer(t, court, () => ({existing_bookings:rows}))
  const chosen = s.picks.value[0]
  s.changeQuantity(chosen, 1)
  rows = [time,time,time]
  await s.loadSlots()
  assert.equal(chosen.quantity, 2)
  assert.equal(s.validateStep(), false)
  s.changeQuantity(chosen, -1)
  assert.equal(s.validateStep(), true)
  rows = [time,time,time,time]
  await s.loadSlots()
  assert.equal(s.validateStep(), false)
  s.toggleSlot(chosen)
  assert.equal(s.bookingCount.value, 0)
})

test('the batch limit counts bookings, including every slot repeated at a single time', async t => {
  const {s} = await drawer(t, {...court,max_bookings_per_slot:100,slot_count_limit:100})
  const chosen = s.picks.value[0]
  for (let i = 0; i < 100; i++) s.changeQuantity(chosen, 1)
  assert.equal(s.bookingCount.value, 100)
  s.repeatDays.value = [1]
  s.repeatWeeks.value = 2
  await s.addRecurring()
  assert.match(s.repeatNotice.value, /Maximum 100/)
  assert.equal(s.bookingRows.value.length, 100)
})

test('a capacity race reloads the affected day and keeps the requested count for review', async t => {
  let rows = []
  const {s,writes} = await drawer(t, court, () => ({existing_bookings:rows}), () => {
    rows = [time,time,time]
    return {success:false, errors:{capacity:['Only one slot left on ' + day]}}
  })
  s.changeQuantity(s.picks.value[0], 1)
  s.paymentChoice.value = 'arrival'
  s.paymentMethod.value = 'cash'
  s.step.value = 3
  await s.save()
  assert.equal(writes.length, 1)
  assert.equal(s.step.value, 1)
  assert.equal(s.invalidPick.value.quantity, 2)
  assert.equal(s.invalidPick.value.remaining, 1)
  assert.match(s.saveError.value, /Only one slot/)
})
