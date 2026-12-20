export const scopes = { platform: 'Platform', country: 'Country', city: 'City', business: 'Business' }

export function scopeQuery({scope = 'platform', target, venue} = {}) {
  const params = new URLSearchParams({scope})
  if (target && scope !== 'platform') params.set('target', target)
  if (venue) params.set('venue', venue)
  return '/admin/service-rules?' + params
}

export function overrideChanges(fields, draft, selected, current) {
  const changes = []
  for (const {key, staff} of fields) {
    if (staff) continue
    const expected = current.own[key] ?? null
    if (selected[key]) {
      const value = String(draft[key]).trim()
      if (!expected || String(current.rules[key]) !== value) changes.push({key, value, action:'set', expected})
    } else if (expected) changes.push({key, action:'inherit', expected})
  }
  return changes
}

export function timeLabel(stamp) {
  return new Date(stamp).toLocaleString('en-GB',{dateStyle:'medium',timeStyle:'short'})
}

export function utcStamp(local) {
  return local ? new Date(local).toISOString().split('.')[0] + 'Z' : null
}

export function scheduleError(start, end, now = Date.now()) {
  const from = start ? Date.parse(start) : now
  if (start && !(from > now)) return 'Choose a future start time.'
  if (end && !(Date.parse(end) > from)) return 'Choose an end after the start.'
  return ''
}
