import { bookingDeadlineLabel } from './bookingActivity.js'
export function bookingStatusDescription(booking, payments = []) {
  if (!booking) return { label: '', note: '' }
  const state = String(booking.recorded_booking_status || booking.booking_status || 'pending').toLowerCase()
  const summary = booking.recorded_payment_summary
  const paymentStatus = String(summary?.status || booking.payment_status || '').toLowerCase()
  if (state === 'cancelled') {
    const by = booking.cancellation?.by
    return { label: by ? `Cancelled by ${by}` : 'Cancelled', note: booking.cancellation?.reason || '' }
  }
  if (booking.payment_deadline && ['pending','confirmed'].includes(state)) return {label:'Awaiting payment',note:bookingDeadlineLabel(booking.payment_deadline)+' · Unpaid booking cancels automatically.'}
  const title = ({pending:'Pending checkout',confirmed:'Confirmed',completed:'Completed',no_show:'No-show'})[state] || state
  if (paymentStatus.includes('refund') || paymentStatus.includes('adjust')) {
    return { label: `${title} · refunded / adjusted`, note: ['confirmed','pending'].includes(state) ? 'Payment was refunded or adjusted. This booking has not been cancelled.' : 'The refund is recorded separately from the service history.' }
  }
  if (['paid','fully paid','fully_paid'].includes(paymentStatus)) return {label:`${title} · fully paid`,note:''}
  const depositPaid = payments.some(p => (p.payment_type || p.type) === 'deposit' && p.status === 'paid')
  if (depositPaid) return {label:`${title} · deposit paid`,note:'The remaining balance is still due.'}
  if (state === 'pending') return {label:'Pending checkout',note:'Payment has not confirmed this booking.'}
  if (['part paid','partially_paid'].includes(paymentStatus)) return {label:`${title} · partly paid`,note:'The remaining balance is still due.'}
  if (['cash','cash_on_arrival','cash_on_venue'].includes(booking.payment_method)) return {label:`${title} · cash on arrival`,note:''}
  if (booking.payment_method === 'payment_skipped') return {label:`${title} · payment waived`,note:''}
  return {label:`${title} · ${paymentStatus === 'pending' ? 'payment pending' : paymentStatus || 'payment needs review'}`,note:''}
}
