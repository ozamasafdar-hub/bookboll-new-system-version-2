import { cancellationNotice, cancellationRule, paymentDeadline, refundFeeRule } from './bookingPolicies.js'

// The dashboard preview and the customer checkout must use the same notices.
export function bookingNotices(rules, online, method) {
  if (method === 'deposit') return [
    'Online deposits are non-refundable if you cancel or miss your booking, even before the refund deadline.',
    paymentDeadline(rules?.deposit_payment_timeout_minutes),
    rules?.noshow_policy,
  ].filter(Boolean)
  return [
    cancellationRule,
    rules && cancellationNotice(rules.cancellation_hours),
    online && refundFeeRule,
    online && paymentDeadline(rules?.deposit_payment_timeout_minutes),
    rules?.noshow_policy,
  ].filter(Boolean)
}

export const membershipMessages = {
  recurring: 'Your saved card is charged automatically until cancellation takes effect.',
  manual: 'Pay each renewal from My memberships when it is due.',
  prepaid: 'Pay once. Access starts when your payment is confirmed and does not renew.',
  periodEnd: 'Cancelling paid access keeps your membership active through the paid period.',
  immediate: 'Cancellation ends paid access immediately.',
  autoTrial: 'Cancel in My memberships before your trial ends and you will pay nothing.',
  freeTrial: 'No card is required. You can cancel in My memberships before the trial ends. Ending or cancelling this trial is free.',
}

export function eventNotices(rules, mode) {
  // Keep the signed deadline visible even during a temporary failure to fetch notices.
  const hours = rules?.event_credit_hours ?? 48
  return [
    mode === 'deposit'
      ? 'If you leave, your deposit is non-refundable.'
      : `Leave at least ${hours} hours before the start for a full refund. Late cancellations and no-shows receive no refund.`,
    'If the host or Bookboll cancels the event, your online payment is refunded, including any deposit. Check My Wallet for your refund options.',
    rules?.event_join_notice,
  ].filter(Boolean)
}
