// Selection uses the checkout as its boundary. Filtering and paging only affect visibility.
export function eligibleIds(rows) {
  return rows.filter(row => !row.reason).map(row => row.id)
}

export function visibleRows(rows, query) {
  const term = query.trim().toLowerCase()
  return rows.filter(r => !term || [r.booking_id, r.venue?.name, r.listing?.name, r.date]
    .some(text => text?.toLowerCase().includes(term)))
}

export function groupTimes(rows) {
  const groups = new Map()
  for (const row of rows) {
    const key = [row.date,row.start_time,row.end_time,row.venue?.id,row.listing?.id,row.timezone].join('|')
    if (!groups.has(key)) groups.set(key, { key, first:row, units:[] })
    groups.get(key).units.push(row)
  }
  return [...groups.values()]
}

export function pickedTimes(rows, selected) {
  const ids = new Set(selected)
  return rows.filter(r => ids.has(r.id) && !r.reason)
}

export function planStats(rows, grouping) {
  const dates = new Set(rows.map(r => r.date)).size
  const limits = [...new Set(rows.map(r => r.places).filter(n => n != null))]
  return {
    dates,
    links: grouping === 'booking' ? rows.length : grouping === 'date' ? dates : Math.min(rows.length, 1),
    limit: limits[0] ?? null,
    conflict: limits.length > 1,
  }
}

export function shareUrl(base, token, arabic) {
  if (!/^[a-f0-9]{64}$/.test(token)) return ''
  return base + (arabic ? '/ar' : '') + '/invitation#invite=' + token
}

export function takeInvitation(location, history) {
  if (!/\/invitation\/?$/.test(location.pathname) || !location.hash.startsWith('#invite=')) return
  const credential = location.hash.slice(8)
  // Remove the fragment before the router, analytics or login can copy it.
  history.replaceState({ ...history.state, invitation: /^[a-f0-9]{64}$/.test(credential) ? credential : null },
    '', location.pathname + location.search)
}
