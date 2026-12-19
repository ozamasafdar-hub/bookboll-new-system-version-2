export function teamPreview(people, rules, event, email) {
  const rule = rules[event] || { roles: ['owner'], people: [] }
  const selected = people.filter(p => rule.roles.includes(p.role) || rule.people.includes(p.id))
  const recipients = selected.filter(p => p.eligible.includes(event) && (!email || p.email.includes(event)))
  return { recipients, excluded: selected.length - recipients.length }
}

// Store only changes against inherited settings. Retain unedited legacy fields.
export function overrides(current, parent) {
  if (current && typeof current === 'object' && !Array.isArray(current)) {
    const values = {}
    for (const [key, value] of Object.entries(current)) {
      const diff = overrides(value, parent?.[key])
      if (diff !== undefined) values[key] = diff
    }
    return Object.keys(values).length ? values : undefined
  }
  return current === parent ? undefined : current
}

export function visibleNotices(items, filter) {
  return items.filter(row => filter === 'all' || (filter === 'action' ? row.action : !row.read))
}

// A digest only groups routine notices. Decisions keep their individual links.
export function groupNotices(items, digest) {
  if (!digest) return [{ key: 'all', rows:items }]
  const groups = new Map()
  for (const n of items) {
    const date = new Date(n.ts)
    const day = !n.action && n.tone !== 'warn' && !isNaN(date) ? date.toDateString() : ''
    if (!groups.has(day)) groups.set(day,[])
    groups.get(day).push(n)
  }
  return Array.from(groups, ([key,rows]) => ({key,rows,day:key})).sort((a,b)=>Number(!b.day)-Number(!a.day))
}

export function deliveryCsv(rows, locale = null) {
  const columns = ['id','reference','label','recipient','channel','state','at','attempts','recoveries']
  function cell(value) {
    const text = String(value ?? '')
    const safe = /^[\s]*[=+@-]/.test(text) ? "'" + text : text
    return '"' + safe.replaceAll('"','""') + '"'
  }
  const records = locale ? rows.map(locale.format) : rows
  return [(locale?.headers || columns).join(','),...records.map(row=>columns.map(k=>cell(row[k])).join(','))].join('\r\n')
}
