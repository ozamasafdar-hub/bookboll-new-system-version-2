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
  const expiring = startTrial && quote.trial_policy === 'expires'
  const cadence = intervalNoun(quote.interval)
  const recurring = ['weekly', 'monthly', 'yearly'].includes(quote.interval)
  const regular = billingMoney(quote.regular_amount, quote.currency)
  const first = billingMoney(quote.first_amount, quote.currency)
  const cycles = Number(quote.offer_cycles)
  const timedOffer = recurring && cycles > 0 && Number(quote.first_amount) !== Number(quote.regular_amount)
  if (startTrial) {
    const months = Number(quote.trial_months)
    const length = months || Number(quote.trial_days)
    const unit = months ? 'month' : 'day'
    rows.push({ label: 'Free trial', value: length + ' ' + unit + (length === 1 ? '' : 's') })
  }
  if (expiring) {
    rows.push({ label: 'After the trial', value: 'Access ends unless you choose a paid plan.' })
  } else if (startTrial && quote.first_charge_on) {
    rows.push({ label: 'First charge', value: first + ' on ' + billingDate(quote.first_charge_on) })
  }

  if (timedOffer) {
    rows.push({ label: cycles === 1 ? 'First payment' : 'Payments 1–' + cycles, value: first + ' per ' + cadence })
    rows.push({ label: 'Payment ' + (cycles + 1) + ' onwards', value: regular + ' per ' + cadence })
  } else if (recurring) {
    rows.push({ label: expiring ? 'Paid membership' : 'Recurring price', value: first + ' per ' + cadence })
  }
  if (!recurring && Number(quote.session_count) > 0) {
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
