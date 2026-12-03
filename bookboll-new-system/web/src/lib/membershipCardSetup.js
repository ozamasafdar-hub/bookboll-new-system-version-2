export function cardSetupReturn(query) {
  const requestId = query.card_setup
  const member = query.member
  if (typeof requestId !== 'string' || !/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(requestId) ||
      typeof member !== 'string' || !/^[1-9]\d*$/.test(member)) return null
  return { member, requestId, cancelled: query.card_setup_cancelled === '1' }
}

export function cardSetupResult(data) {
  switch (data?.status) {
    case 'applied': {
      const card = /^\d{4}$/.test(data.card_last4 || '') ? ` Future payments will use the card ending in ${data.card_last4}.` : ''
      return { message: 'Your card for future payments has been updated.' + card }
    }
    case 'cancelled': case 'canceled': return { message: 'Card change cancelled.' }
    case 'expired': return { message: 'This card setup expired. Start a new card change from your membership.' }
    case 'superseded': return { message: 'A newer card change replaced this request.' }
    case 'ended': return { message: 'This membership has no further automatic payments.' }
    case 'open': return { message: 'Stripe has not confirmed a new card yet.', retry: true }
    default: return { message: 'We could not confirm your card change. Check again.', retry: true }
  }
}
