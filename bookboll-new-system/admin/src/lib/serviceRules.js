import { bookingNotices, eventNotices, membershipMessages } from '../../../shared/serviceRules.js'

const minutes = (key, label, hint, min = 1, max = 120) => ({ key, label, hint, min, max, unit: 'min' })
const notice = (key, label, hint, limit = 500) => ({ key, label, hint, limit })

// Only the fields listed here can be submitted. Plan terms, host choices and the
// signed player deadline are shown separately from the editable defaults.
export const serviceRules = {
  bookings: {
    title: 'Bookings',
    heading: 'Venue bookings',
    note: 'Bookboll sets the deadlines on the marketplace and provider websites.',
    fields: [
      minutes('booking_hold_minutes', 'Slot hold', 'Reserves selected times during checkout.'),
      minutes('deposit_payment_timeout_minutes', 'Payment deadline', 'Time to pay online, including event venue bookings.', 1, 1440),
      { ...minutes('payment_timeout_grace_minutes', 'Processing grace', 'Extra time for bank confirmation. Hidden at checkout.', 0), staff: true },
      { key: 'cancellation_hours', label: 'Refund deadline', hint: 'Applies to eligible payments only. Online deposits are always non-refundable when customers cancel. Zero allows cancellation up to the start.', min: 0, max: 720, unit: 'hr' },
      notice('noshow_policy', 'No-show notice', 'For customers who miss their booking.', 2000),
    ],
    fixed: 'New bookings use this refund deadline. Customers who cancel forfeit online deposits.',
    options: [['online', 'Full payment'], ['deposit', 'Online deposit'], ['venue', 'Pay at venue']],
  },
  memberships: {
    title: 'Memberships',
    heading: 'Membership checkout',
    note: 'Bookboll adds guidance at checkout. Each plan sets its own billing and cancellation terms.',
    fields: [
      notice('membership_checkout_notice', 'Paid membership notice', 'Shown when someone starts paid access.'),
      notice('trial_cancel_policy', 'Free trial notice', 'Shown with the trial end date and any first charge.', 2000),
    ],
    fixed: 'The plan sets trial length, renewal, pauses and when access ends. Existing members keep their enrolment terms.',
    options: [['recurring', 'Automatic renewal'], ['manual', 'Manual renewal'], ['prepaid', 'One payment'], ['autoTrial', 'Trial with renewal'], ['freeTrial', 'Trial without renewal']],
  },
  events: {
    title: 'Events',
    heading: 'Hosting and joining',
    note: 'Bookboll sets the venue hold and refund rules. Hosts choose the spot price, payment option and joining deadline.',
    fields: [
      minutes('event_hold_minutes', 'Host venue hold', 'Reserves the court while the host sets up an event.'),
      notice('event_join_notice', 'Paid spot notice', 'Shown before a player pays for a spot.'),
    ],
    options: [['full', 'Full payment'], ['deposit', 'Deposit'], ['private', 'Private invitation']],
  },
}

export function validateRule(field, value) {
  if (field.limit) {
    if (typeof value !== 'string' || Array.from(value).length > field.limit) return 'Use up to ' + field.limit + ' characters.'
    if (/\p{Script=Arabic}/u.test(value)) return 'Write customer notices in English.'
  } else if (!Number.isInteger(value) || value < field.min || value > field.max) {
    return 'Enter a whole number from ' + field.min + ' to ' + field.max + '.'
  }
  return ''
}

export function changesFor(fields, draft, saved) {
  return fields.filter(f => draft[f.key] !== saved[f.key])
    .map(f => ({ key: f.key, value: String(draft[f.key]).trim() }))
}

export function customerPreview(module, rules, option) {
  if (module === 'bookings') {
    const hold = rules.booking_hold_minutes
    return ['Your slots are held for ' + hold + (hold === 1 ? ' minute.' : ' minutes.'), ...bookingNotices(rules, option === 'online', option)]
  }
  if (module === 'events') {
    if (option === 'private') return ['No online payment is required. The host may need to approve your request.']
    return eventNotices(rules, option)
  }
  const trial = option === 'autoTrial' || option === 'freeTrial'
  return [
    option === 'autoTrial' && 'Your saved card will be charged when the trial ends unless you cancel first.',
    option === 'freeTrial' && 'Your access ends automatically when the trial ends.',
    membershipMessages[option],
    ['manual','recurring'].includes(option) && membershipMessages.periodEnd,
    trial ? rules.trial_cancel_policy : rules.membership_checkout_notice,
  ].filter(Boolean)
}
