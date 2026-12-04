export const cancellationRule = 'You can cancel a pending or confirmed venue booking in My bookings, including after the refundable window closes. Online deposits are non-refundable when you cancel.'
export const refundFeeRule = 'We do not deduct bank charges or online payment gateway fees from your eligible booking refund. The money returns to the original payment method in the checkout currency.'
export const trialRule = 'Some trials end without payment. A trial that converts to a paid membership shows the first charge before you authorise it. You can cancel during the trial in My memberships.'

export function cancellationNotice(hours) {
  if (Number(hours) === 0) return 'Cancel by the scheduled start for an automatic refund of eligible online payments. Later cancellations receive no refund.'
  return 'Cancel at least ' + hours + (Number(hours) === 1 ? ' hour' : ' hours') + ' before the scheduled start for an automatic refund of eligible online payments. If you cancel closer to the start, you receive no refund.'
}

export function paymentDeadline(minutes) {
  if (!(minutes > 0)) return ''
  return 'Complete online payment within ' + minutes + (Number(minutes) === 1 ? ' minute' : ' minutes') + ' of booking. An unpaid reservation can expire after that.'
}
