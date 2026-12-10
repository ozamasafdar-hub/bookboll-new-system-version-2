import test from 'node:test'
import assert from 'node:assert/strict'
import { bookingReservationLabel,bookingDeadlineLabel } from '../src/lib/bookingActivity.js'
import { bookingStatusDescription } from '../src/lib/bookingStatusDescription.js'
test('timed unpaid reservations show awaiting payment with a deadline',()=>{
 const b={booking_status:'confirmed',recorded_booking_status:'confirmed',payment_status:'pending',payment_method:'cash',payment_deadline:'2026-12-10T12:30:00+03:00'}
 assert.equal(bookingReservationLabel(b),'Awaiting payment')
 assert.equal(bookingStatusDescription(b).label,'Awaiting payment')
 assert.match(bookingStatusDescription(b).note,/Pay by/)
 assert.equal(bookingReservationLabel({...b,payment_deadline:null}),'Confirmed')
 assert.equal(bookingStatusDescription({...b,payment_deadline:null,payment_status:'paid'}).label,'Confirmed · fully paid')
 assert.equal(bookingReservationLabel({...b,booking_status:'cancelled'}),'Cancelled')
 assert.equal(bookingStatusDescription({...b,recorded_booking_status:'cancelled'}).label,'Cancelled')
 assert.equal(bookingDeadlineLabel('bad-date'),'')
})
