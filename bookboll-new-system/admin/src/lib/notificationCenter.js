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
