import { test } from 'node:test'
import assert from 'node:assert/strict'
import * as vue from 'vue'
import { setupComponent } from './helpers/componentSetup.mjs'
import { paymentRequest } from '../src/lib/bookingPaymentShare.js'

const now = Date.parse('2030-03-04T02:00:00Z')
const link = {
  status: 'offered', link: 'https://example.test/pay-booking#token=abc123',
  currency: 'QAR', total_amount: 200, booking_ids: [1,2], booking_references: ['BKN_1','BKN_2'],
  expires_at: '2030-03-11T02:00:00Z', venue_timezone: 'Asia/Qatar', requires_account: true,
}
const timed = { ...link, cancel_after_minutes: 30, cancel_unpaid_at: '2030-03-04T02:30:00Z' }

test('the combined link shares the same request from a single allocation or the booking confirmation',()=>{
  const { booking_ids, ...data } = timed
  const collection = { ...data, total_amount: 75, checkout_total_amount: 200, booking_count: 2 }
  const request = paymentRequest(timed, now)
  assert.deepEqual(paymentRequest(collection, now + 24*60*1000), request)
  assert.match(request.message, /QAR 200.00 for your 2 bookings/)
  assert.match(request.message, /BKN_1, BKN_2/)
  assert.match(request.message, /4 Mar 2030.*5:30.*GMT\+3/)
  assert.match(request.message, /30 minutes from link creation/)
  assert.match(request.message, /unpaid bookings will be cancelled automatically/)
  assert.match(request.message, /Sign in or create/)
  assert.ok(request.message.endsWith(link.link))
  assert.equal(request.message.split(link.link).length,2)
  assert.doesNotMatch(request.message,/11 Mar|75\.00/)
})

test('expiry alone never warns about cancellation and single partial collections use their link amount',()=>{
  const request=paymentRequest({...link, currency:'KWD',total_amount:9.125,booking_ids:[1],booking_references:['BKN_1'],
    requires_account:false,fee_rate:5,remaining_amount:200,cancel_after_minutes:30,venue_timezone:'bad zone'},now)
  assert.match(request.message,/KWD 9.125 for your booking/)
  assert.match(request.message,/expires on 11 Mar 2030.*2:00.*UTC/)
  assert.doesNotMatch(request.message,/cancel|fee|minutes|200|account|BKN_2/)
  const noTimer=paymentRequest({...link,expires_at:null,currency:'JPY',total_amount:1500},now)
  assert.match(noTimer.message,/JPY 1,500 /)
  assert.doesNotMatch(noTimer.message,/expires|cancel/)
})

test('share stops at the first actual deadline and excludes closed or unusable links',()=>{
  const cutoff=Date.parse(timed.cancel_unpaid_at)
  assert(paymentRequest(timed,cutoff-1).message)
  assert(paymentRequest(timed,cutoff).error)
  assert(paymentRequest({...timed, expires_at:link.expires_at},cutoff+1000).error)
  assert(paymentRequest({...timed, expires_at:'2030-03-04T02:15:00Z'},cutoff-1).error)
  for(const changes of [{status:'paid'},{status:'outdated'},{status:'closed'},{expires_at:'invalid'},{link:'javascript:test'},{total_amount:0}]) {
    assert(paymentRequest({...link,...changes},now).error)
  }
})

function actions(t, navigator) {
  const previous=Object.getOwnPropertyDescriptor(globalThis,'navigator')
  Object.defineProperty(globalThis,'navigator',{value:navigator,configurable:true})
  let cleanup
  const c=setupComponent('BookingPaymentActions',{payment:{...link,expires_at:null}},{
    vue:{...vue,onBeforeUnmount(fn){cleanup=fn}},
    '../lib/bookingPaymentShare.js':{paymentRequest},
  })
  t.after(()=>{cleanup(); c.stop(); if(previous)Object.defineProperty(globalThis,'navigator',previous);else delete globalThis.navigator})
  return c.state
}

test('native share includes the message and intact link, cancelling does not copy or send',async t=>{
  const payloads=[]
  const s=actions(t,{share:async data=>{payloads.push(data);throw new DOMException('Cancelled','AbortError')}})
  await s.share()
  assert.equal(payloads.length,1)
  assert.equal(payloads[0].text,s.request.value.message)
  assert.equal(s.expanded.value,false)
  assert.equal(s.notice.value,'')
})

test('desktop preview offers full message copy independently from raw link copy',async t=>{
  const clipboard=[]
  const s=actions(t,{clipboard:{writeText:async value=>clipboard.push(value)}})
  await s.share()
  assert.equal(s.expanded.value,true)
  assert.equal(clipboard.length,0)
  await s.copy('message')
  await s.copy('link')
  assert.deepEqual(clipboard,[s.request.value.message,link.link])
})
