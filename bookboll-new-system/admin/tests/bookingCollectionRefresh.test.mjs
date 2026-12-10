import { test } from 'node:test'
import assert from 'node:assert/strict'
import * as vue from 'vue'
import { setupComponent } from './helpers/componentSetup.mjs'

const pending={id:5,status:'pending',method:'cash',amount:100,currency:'QAR',payment_type:'remaining'}
const snapshot=(payments,extra={})=>({success:true,data:{booking:{id:1,booking_status:'confirmed'},payments,online_payment_ready:true,location:{id:2},...extra}})
function mount(t,fetchBookingCrm) {
  const notices=[]
  const c=setupComponent('BookingDetailModal',{bookingId:null},{
    vue:{...vue,onBeforeUnmount(){}},
    '../lib/currentUser.js':{useCurrentUser:()=>({can:()=>true,isProviderScoped:vue.ref(false)})},
    '../lib/permissions.js':{CAP:{}},
    '../lib/businessSupport.js':{supportSession:()=>null},
    '../lib/bookings.js':{fetchBookingCrm,firstError:(r,f)=>r.message||f},
    '../lib/toast.js':{pushToast:message=>notices.push(message)},
  })
  c.state.booking.value={id:1,booking_status:'confirmed'}
  c.state.payments.value=[{...pending}]
  t.after(c.stop)
  return {...c,notices}
}
test('a settled online link refreshes the drawer without opening collection choices',async t=>{
  const {state:s,events}=mount(t,async()=>snapshot([{id:6,status:'paid',method:'online',amount:100}]))
  await s.openCollect(pending)
  assert.equal(s.collectFor.value,null)
  assert.equal(s.collectNotice.value,'Already paid online. Booking details updated.')
  assert.equal(s.payments.value[0].id,6)
  assert.equal(events.at(-1)[0],'updated')
})
test('partial online payment opens only the fresh remaining receipt and updates claimed customer',async t=>{
  const {state:s}=mount(t,async()=>snapshot([{...pending,amount:60},{id:6,status:'paid',method:'online',amount:40}],{customer:{id:9},customer_contact:{name:'Claimed customer'}}))
  await s.openCollect(pending)
  assert.equal(s.collectFor.value.amount,60)
  assert.equal(s.collectionAmount.value,60)
  assert.equal(s.customer.value.id,9)
  assert.equal(s.collectNotice.value,'')
})
test('an original arrival receipt reduced to zero is recognized as paid online',async t=>{
  const {state:s}=mount(t,async()=>snapshot([{...pending,amount:0},{id:6,status:'paid',method:'online',amount:100}]))
  await s.openCollect(pending)
  assert.equal(s.collectFor.value,null)
  assert.equal(s.collectNotice.value,'Already paid online. Booking details updated.')
})
test('failed refresh never opens collection using a stale amount',async t=>{
  const {state:s}=mount(t,async()=>({success:false,message:'Unable to check payment status'}))
  await s.openCollect(pending)
  assert.equal(s.collectFor.value,null)
  assert.equal(s.collectNoticeError.value,true)
  assert.equal(s.collectChecking.value,false)
})
test('repeat clicks share the in-flight check and a closed booking ignores its response',async t=>{
  const requests=[]
  const {state:s,props}=mount(t,()=>new Promise(resolve=>requests.push(resolve)))
  const first=s.openCollect(pending)
  await s.openCollect(pending)
  assert.equal(requests.length,1)
  props.bookingId='2';await vue.nextTick()
  requests[1](snapshot([],{booking:{id:2,booking_status:'confirmed'}}));await vue.nextTick();await vue.nextTick()
  requests[0](snapshot([pending]));await first
  assert.equal(s.collectFor.value,null)
  assert.equal(s.booking.value.id,2)
  assert.equal(s.collectNotice.value,'')
})
test('a booking cancelled elsewhere cannot reopen collection',async t=>{
  const {state:s}=mount(t,async()=>snapshot([pending],{booking:{id:1,booking_status:'cancelled'}}))
  await s.openCollect(pending)
  assert.equal(s.collectFor.value,null)
  assert.match(s.collectNotice.value,/no longer available/)
})
