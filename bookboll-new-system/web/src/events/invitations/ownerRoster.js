// This owner-only read model never includes join credentials, contact details or payment records.
export function ownerRoster(data) {
  if (!Array.isArray(data?.players) || data.windows?.length !== 1 || !data.counts) return null
  const { total, free, paid } = data.counts
  if (total !== data.players.length || total !== free + paid) return null
  const slot = data.windows[0]
  if (!slot?.date || !slot.start_time || !slot.end_time || !slot.timezone) return null
  const players = []
  let paidCount = 0
  for (const row of data.players) {
    if (!row || (row.name !== null && typeof row.name !== 'string') || !['free', 'paid'].includes(row.admission)) return null
    const { name, admission, joined_at } = row
    if (admission === 'paid') paidCount++
    players.push({ name:name || '', number:players.length+1, admission, joined_at })
  }
  if (paidCount !== paid) return null
  const { date, start_time, end_time, timezone, listing, venue } = slot
  return { slot:{ date, start_time, end_time, timezone, listing, venue }, players, counts:{ total, free, paid } }
}

export function findPlayers(players, admission, search) {
  const term = search.trim().toLowerCase()
  return players.filter(row => (admission === 'total' || admission === row.admission)
    && (!term || row.name.toLowerCase().includes(term)))
}
