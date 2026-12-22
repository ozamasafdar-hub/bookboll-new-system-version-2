// This owner-only read model never includes join credentials, contact details or payment records.
export function ownerRoster(data) {
  if (!Array.isArray(data?.players) || !Array.isArray(data.windows) || !data.windows.length || !data.counts) return null
  const { total, free, paid } = data.counts
  if (total !== data.players.length || total !== free + paid) return null
  const slot = data.windows[0]
  if (!slot?.date || !slot.start_time || !slot.end_time || !slot.timezone) return null
  const times = []
  const seen = new Set()
  for(const w of data.windows){
    if(!w?.start_time || !w.end_time || w.date!==slot.date || w.timezone!==slot.timezone || w.venue!==slot.venue) return null
    const key=JSON.stringify([w.start_time,w.end_time,w.listing])
    if(seen.has(key))return null
    seen.add(key)
    times.push({start_time:w.start_time,end_time:w.end_time,units:w.units})
  }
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
  return { slot:{ date, start_time, end_time, timezone, listing, venue, ...(slot.units>1?{units:slot.units}:{}) }, times, players, counts:{ total, free, paid } }
}

export function findPlayers(players, admission, search) {
  const term = search.trim().toLowerCase()
  return players.filter(row => (admission === 'total' || admission === row.admission)
    && (!term || row.name.toLowerCase().includes(term)))
}
