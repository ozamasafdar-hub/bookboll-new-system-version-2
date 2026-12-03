/** Digits for WhatsApp’s international recipient field. The country hint belongs to the contact. */
export function normalizeWaNumber(value, countryIso = '') {
  if (typeof value !== 'string' && typeof value !== 'number') return ''
  const raw = String(value).trim()
  if (!/^\+?[\d\s().-]+$/.test(raw)) return ''
  let digits = raw.replace(/\D/g, '')
  const international = raw.startsWith('+') || digits.startsWith('00')
  if (digits.startsWith('00')) digits = digits.slice(2)
  if (!/^[1-9]\d{7,14}$/.test(digits)) return ''
  return !international && countryIso === 'QA' && digits.length === 8 ? '974' + digits : digits
}
