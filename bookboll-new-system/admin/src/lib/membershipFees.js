export const membershipFeeChannels = [
  { key: 'marketplace', label: 'Bookboll marketplace' },
  { key: 'website', label: 'Provider site and payment links' },
  { key: 'offline', label: 'Offline collections' },
]

function rate(value) {
  return value == null || value === '' ? null : Number(value)
}

export function membershipFeeRows(form, venue) {
  return membershipFeeChannels.map(channel => {
    const field = channel.key + '_commission_rate'
    const override = rate(form[field])
    const inherited = rate(venue?.membership_fee_rates?.[channel.key])
    return { ...channel, field, inherited, effective: override ?? inherited }
  })
}

// An ordinary listing edit must never write a stale or unauthorised fee override.
export function membershipFeePayload(payload, original, canManageFees) {
  delete payload.fee_rates
  delete payload.fee_sources
  for (const { key } of membershipFeeChannels) {
    const field = key + '_commission_rate'
    const value = rate(payload[field])
    if (!canManageFees || value === rate(original[field])) delete payload[field]
    else payload[field] = value
  }
  return payload
}
