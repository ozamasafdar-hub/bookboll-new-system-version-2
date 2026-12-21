import { CAP } from './permissions.js'
import { FEATURE_DESTINATIONS } from './featureSearch.js'

// Each sidebar item has one home. A newly added group stays discoverable even
// before a section is chosen for it.
const sections = [
  ['Bookings & members', ['calendar', 'bookings', 'memberships', 'customers', 'events'], 'blue'],
  ['Listings & marketing', ['listings', 'marketing'], 'violet'],
  ['Money & reports', ['analytics', 'money'], 'green'],
  ['Website', ['website'], 'orange'],
  ['Team & administration', ['team', 'accounts', 'admin'], 'teal'],
  ['Settings', ['settings'], 'slate'],
]

const settings = [
  ['account', 'My account', 'name phone email contact'],
  ['security', 'Account security', 'change password sign in login'],
  ['plan', 'Plan & billing', 'premium subscription upgrade'],
  ['taxes', 'Taxes', 'tax groups vat gst rates', CAP.MANAGE_TAXES],
]

export function homeDirectory(groups, { provider, editSite, can }) {
  const byKey = new Map()
  const targets = new Map()
  for (const group of groups) {
    if (group.key === 'home') continue
    const pages = []
    for (const item of group.items || [{ ...group, path: group.to }]) {
      if (item.path === '/brand' && !editSite) continue
      const to = item.query ? item.path + '?' + new URLSearchParams(item.query) : item.path
      const page = { to, title: item.label, icon: item.icon, description: item.desc || '', group: group.label, section: group.section, keywords: '' }
      if (to === '/settings') page.keywords = provider ? 'business profile details' : 'login change password sign in'
      if (to === '/platform-policies') page.keywords = 'terms conditions agreement privacy'
      if (to === '/customer-wallets') page.keywords = 'refund credit pool'
      pages.push(page)
      targets.set(to, page)
    }
    if (pages.length) byKey.set(group.key, pages)
  }

  let directory = []
  for (const [title, keys, color] of sections) {
    const pages = keys.flatMap(key => byKey.get(key) || [])
    keys.forEach(key => byKey.delete(key))
    if (pages.length) directory.push({ title, color, pages })
  }
  for (const pages of byKey.values()) directory.push({ title: pages[0].group, color: 'blue', pages })

  // A restricted account may have only one link in several sections.
  if (targets.size <= 12) {
    directory = [
      { title: 'Daily tasks', color: 'blue', pages: [...targets.values()].filter(page => page.section !== 'Administration') },
      { title: 'Administration', color: 'slate', pages: [...targets.values()].filter(page => page.section === 'Administration') },
    ].filter(section => section.pages.length)
  }

  // Enrich only destinations that survived navigation and role filtering.
  const searchable = [...targets.values()]
  const aliases = { '/memberships': '/listings?type=membership', '/listings': '/listings?type=venue' }
  for (const feature of FEATURE_DESTINATIONS) {
    if ((feature.providerOnly && !provider) || (feature.capability && !can(feature.capability))) continue
    const page = targets.get(aliases[feature.to] || feature.to.split('?')[0])
    if (!page) continue
    if (feature.to.includes('?')) searchable.push({ ...feature, icon: page.icon })
    else page.keywords += ' ' + [feature.title, feature.keywords, feature.description].join(' ')
  }
  const general = targets.get('/settings')
  if (provider && general) {
    for (const [tab, title, keywords, capability] of settings) {
      if (!capability || can(capability)) searchable.push({ ...general, to: '/settings?tab=' + tab, title, keywords })
    }
  }
  // Only offer shortcuts to pages present in this account's filtered navigation.
  const shortcuts = {
    edit: targets.get('/brand')?.to,
    domain: provider && editSite ? targets.get('/website-domain')?.to : undefined,
    listings: provider ? targets.get('/listings?type=venue')?.to : undefined,
  }
  return { directory, searchable, shortcuts }
}
