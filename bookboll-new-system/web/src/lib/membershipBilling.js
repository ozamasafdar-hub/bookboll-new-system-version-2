const intervalNouns = {
  monthly: 'month', weekly: 'week', yearly: 'year', session: 'session',
  day: 'day', package: 'package', term: 'term', once: 'membership',
}

export function intervalNoun(interval) {
  return intervalNouns[interval] || 'membership'
}

export function membershipPriceUnit(interval, sessions) {
  if (['session','pack','package','once'].includes(interval) && Number(sessions) > 0) {
    return Number(sessions) === 1 ? 'for 1 session' : 'for ' + Number(sessions) + ' sessions'
  }
  return '/' + (intervalNouns[interval] || interval || 'membership')
}

export function billingMoney(amount, currency) {
  if (amount == null || !currency) return ''
  return new Intl.NumberFormat(undefined, { style: 'currency', currency, currencyDisplay: 'code' }).format(amount)
}

export function billingDate(value) {
  if (!value) return ''
  return new Date(String(value).slice(0, 10) + 'T12:00:00').toLocaleDateString(undefined, {
    month: 'short', day: 'numeric', year: 'numeric',
  })
}

export function billingTime(value, timezone) {
  if (!value || !timezone) return ''
  const instant = new Date(value)
  if (!Number.isFinite(instant.getTime())) return ''
  const dateTime = new Intl.DateTimeFormat(undefined, {
    timeZone: timezone, month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit',
  }).format(instant)
  return dateTime + ' (' + timezone.replaceAll('_', ' ') + ')'
}

export function trialDisclosure(quote) {
  if (!quote?.start_trial || !['auto_charge', 'expires'].includes(quote.trial_policy)) return null
  const automatic = quote.trial_policy === 'auto_charge'
  const recurring = ['weekly', 'monthly', 'yearly'].includes(quote.interval)
  const price = billingMoney(quote.first_amount, quote.currency)
  const rate = recurring ? price + ' per ' + intervalNoun(quote.interval)
    : price + (Number(quote.session_count) > 0 ? ' ' + membershipPriceUnit('session', quote.session_count) : ' once')
  const months = Number(quote.trial_months)
  const count = months || Number(quote.trial_days)
  const length = count + ' ' + (months ? 'month' : 'day') + (count === 1 ? '' : 's')
  const relative = automatic && quote.trial_timing === 'from_confirmation'
  const end = relative ? length + ' after you confirm your card in Stripe' : billingTime(quote.trial_ends_at, quote.timezone)
  if (!end || !price || count < 1 || (automatic && !recurring)) return null
  return {
    length, end, relative, rate,
    estimated: relative ? billingDate(quote.trial_end) : '',
    outcome: automatic ? 'Your saved card will be charged ' + rate + ' when the trial ends, and billing continues until you cancel.'
      : 'Your access ends automatically. Choose a paid membership in My memberships to continue at ' + rate + '.',
    cancellation: automatic ? 'Cancel in My memberships before your trial ends and you will pay nothing.'
      : 'No card is required. You can cancel in My memberships before the trial ends. Ending or cancelling this trial is free.',
    consent: automatic ? 'I agree to the trial terms and authorise ' + rate + ' from my saved card when the trial ends, unless I cancel before then.'
      : 'I agree to the free trial ending automatically. I will only pay if I choose a paid membership.',
  }
}

export function paymentSchedule(quote, startTrial) {
  const rows = []
  if (Number(quote.package_months) > 0) {
    const months = Number(quote.package_months)
    const total = billingMoney(quote.package_total, quote.currency)
    if (quote.payment_option === 'monthly') {
      rows.push({ label: 'Payment schedule', value: months + (months === 1 ? ' payment of ' : ' monthly payments of ') + billingMoney(quote.first_amount, quote.currency) })
      rows.push({ label: 'Full-term total', value: total })
    } else {
      rows.push({ label: 'Payment schedule', value: 'One payment for the full ' + months + '-month package' })
    }
    if (quote.package_ends_on) rows.push({ label: 'Package ends', value: billingDate(quote.package_ends_on) })
    return rows
  }
  const cadence = intervalNoun(quote.interval)
  const recurring = ['weekly', 'monthly', 'yearly'].includes(quote.interval)
  const regular = billingMoney(quote.regular_amount, quote.currency)
  const first = billingMoney(quote.first_amount, quote.currency)
  const cycles = Number(quote.offer_cycles)
  const timedOffer = recurring && cycles > 0 && Number(quote.first_amount) !== Number(quote.regular_amount)
  if (timedOffer) {
    rows.push({ label: cycles === 1 ? 'First payment' : 'Payments 1–' + cycles, value: first + ' per ' + cadence })
    rows.push({ label: 'Payment ' + (cycles + 1) + ' onwards', value: regular + ' per ' + cadence })
  } else if (!startTrial && recurring) {
    rows.push({ label: 'Recurring price', value: first + ' per ' + cadence })
  }
  if (!startTrial && !recurring && Number(quote.session_count) > 0) {
    rows.push({ label: 'One-time pack price', value: first + ' ' + membershipPriceUnit('session', quote.session_count) })
  }
  if (Number(quote.commitment_months) > 0) {
    let value = quote.commitment_months + (Number(quote.commitment_months) === 1 ? ' month' : ' months')
    if (quote.minimum_total != null) value += ' · ' + billingMoney(quote.minimum_total, quote.currency) + ' minimum'
    rows.push({ label: 'Minimum paid term', value })
  }
  return rows
}

export function safeInvoiceUrl(value) {
  try {
    const url = new URL(value)
    return ['https://invoice.stripe.com', 'https://pay.stripe.com'].includes(url.origin) ? url.href : ''
  } catch { return '' }
}
