import test from 'node:test'
import assert from 'node:assert/strict'
import { ref } from 'vue'
import { setupComponent } from './helpers/componentSetup.mjs'

test('weekly repeat has one unambiguous source date and rejects mixed dates before fetching availability',async t=>{
  let requests=0
  const {state:s,stop}=setupComponent('NewBookingDrawer',{open:false},{
    '../lib/currentUser.js':{useCurrentUser:()=>({isProviderScoped:ref(false),role:ref('super_admin'),isSuperAdmin:ref(true),isCountryAdmin:ref(false),currentOwnerUserId:ref(null),can:()=>true})},
    '../lib/jurisdiction.js':{useJurisdiction:()=>({inJurisdictionLoc:()=>true})},
    '../lib/calendarDate.js':{localCalendarDate:()=> '2027-04-12'},
    '../lib/bookings.js':{fetchBookingOccupancy:()=>{requests++;throw Error('Unexpected fetch')}},
  })
  t.after(stop)
  const slot={booking_date:'2027-04-12',start_time:'18:00',end_time:'19:00',price:100}
  s.picks.value=[slot,{...slot,start_time:'19:00',end_time:'20:00'}]
  assert.equal(s.singleSelectedDate.value,true)
  assert.equal(s.datePicks.value.length,2)
  s.picks.value.push({...slot,booking_date:'2027-04-13'})
  assert.equal(s.singleSelectedDate.value,false)
  await s.addRecurring()
  assert.equal(requests,0)
  assert.equal(s.picks.value.length,3)
  s.picks.value=s.picks.value.filter(p=>p.booking_date==='2027-04-12')
  assert.equal(s.singleSelectedDate.value,true)
})
