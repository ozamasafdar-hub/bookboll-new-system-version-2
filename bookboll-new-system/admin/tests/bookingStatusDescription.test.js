import test from 'node:test'
import assert from 'node:assert/strict'
import { bookingStatusDescription as describe } from '../src/lib/bookingStatusDescription.js'

test('distinguishes checkout, full, deposit and arrival payment states',()=>{
  assert.equal(describe({booking_status:'pending',payment_status:'Pending'}).label,'Pending checkout')
  assert.equal(describe({booking_status:'confirmed',recorded_payment_summary:{status:'Paid'}}).label,'Confirmed · fully paid')
  assert.equal(describe({booking_status:'confirmed',recorded_payment_summary:{status:'Part paid'}},[{payment_type:'deposit',status:'paid'}]).label,'Confirmed · deposit paid')
  assert.equal(describe({booking_status:'confirmed',payment_method:'cash',payment_status:'Pending'}).label,'Confirmed · cash on arrival')
})
test('does not falsely cancel a refunded booking or hide a known cancelling party',()=>{
  const active=describe({booking_status:'confirmed',recorded_payment_summary:{status:'Refunded / adjusted'}})
  assert.match(active.label,/Confirmed.*refunded/)
  assert.match(active.note,/has not been cancelled/)
  assert.equal(describe({booking_status:'cancelled',cancellation:{by:'customer',reason:'Changed plans'}}).label,'Cancelled by customer')
  assert.equal(describe({booking_status:'cancelled',cancellation:{by:'provider'}}).label,'Cancelled by provider')
  assert.equal(describe({booking_status:'cancelled',cancellation:{}}).label,'Cancelled')
})

test('partial online arrival collection takes precedence over the original cash method',()=>{
  assert.equal(describe({booking_status:'confirmed',payment_method:'cash',recorded_payment_summary:{status:'Part paid'}},[{payment_type:'remaining',method:'online',status:'paid'}]).label,'Confirmed · partly paid')
})
