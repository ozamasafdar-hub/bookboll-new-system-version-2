// Keep retry identity with the held order. Persist only a digest, never
// phone numbers, discount codes or reward credentials in the attempt.
export async function identifyAttempt(customerId, payload, previous) {
  const input = new TextEncoder().encode(JSON.stringify([customerId, payload]))
  const bytes = await crypto.subtle.digest('SHA-256', input)
  const fingerprint = Array.from(new Uint8Array(bytes), b => b.toString(16).padStart(2, '0')).join('')
  if (previous?.fingerprint === fingerprint && previous.id) return previous
  return { fingerprint, id: crypto.randomUUID() }
}

export function paymentOutcome(data) {
  if (data?.status === 'completed' || data?.status === 'processing' || data?.checkout_status === 'complete') return 'verify'
  if (data?.status === 'cancelled' && data.checkout_status === 'expired') return 'retry'
  if (data?.status === 'cancelled' && data.checkout_status === 'open') return 'open'
  return 'unknown'
}
