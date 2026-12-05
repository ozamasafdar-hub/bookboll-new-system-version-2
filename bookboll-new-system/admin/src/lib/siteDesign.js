// Shared by Site Editor and storefront. Keep both copies identical.
export const SITE_THEMES = [
  { id: 'clubhouse', name: 'Clubhouse', description: 'A welcoming split layout with soft, rounded cards.' },
  { id: 'spotlight', name: 'Spotlight', description: 'A bold, full-width banner that puts your photos first.' },
  { id: 'studio', name: 'Studio', description: 'Editorial headings, generous space and a centred welcome.' },
  { id: 'compact', name: 'Compact', description: 'A focused welcome with bookings close at hand.' },
]
export const SITE_PALETTES = [
  { name: 'Harbour', background: '#f4fafb', primary: '#087f8c' },
  { name: 'Garden', background: '#f3f6ef', primary: '#35634c' },
  { name: 'Berry', background: '#fff5f8', primary: '#aa245c' },
  { name: 'Saffron', background: '#fff8ed', primary: '#b55308' },
  { name: 'Plum', background: '#f7f3fc', primary: '#7042a1' },
  { name: 'After dark', background: '#151c25', primary: '#f3bb65' },
]
export const SECTION_ORDER = ['hero', 'listings', 'programs', 'about', 'blog', 'locations', 'contact']
export function normalizeColor(value, fallback = '#ffffff') {
  let hex = String(value || '').trim().toLowerCase()
  if (/^#[a-f\d]{3}$/.test(hex)) hex = '#' + [...hex.slice(1)].map(c => c + c).join('')
  return /^#[a-f\d]{6}$/.test(hex) ? hex : fallback
}
const rgb = hex => normalizeColor(hex).slice(1).match(/../g).map(c => parseInt(c, 16))
export function luminance(hex) {
  return rgb(hex).map(c => c / 255).map(c => c <= .04045 ? c / 12.92 : ((c + .055) / 1.055) ** 2.4)
    .reduce((sum, c, i) => sum + c * [.2126, .7152, .0722][i], 0)
}
export function contrast(a, b) {
  const x = luminance(a), y = luminance(b)
  return (Math.max(x, y) + .05) / (Math.min(x, y) + .05)
}
export function contrastText(background) {
  return contrast(background, '#000000') >= contrast(background, '#ffffff') ? '#000000' : '#ffffff'
}
export function mix(a, b, weight) {
  const end = rgb(b)
  return '#' + rgb(a).map((v, i) => Math.round(v * (1 - weight) + end[i] * weight).toString(16).padStart(2, '0')).join('')
}
function readable(color, surfaces, target = 4.5) {
  const black = Math.min(...surfaces.map(s => contrast('#000000', s)))
  const white = Math.min(...surfaces.map(s => contrast('#ffffff', s)))
  const endpoint = black >= white ? '#000000' : '#ffffff'
  for (let i = 0; i <= 100; i++) {
    const candidate = mix(color, endpoint, i / 100)
    if (surfaces.every(s => contrast(candidate, s) >= target)) return candidate
  }
  return endpoint
}
export function sectionOrder(order) {
  return [...new Set([...(Array.isArray(order) ? order.filter(k => SECTION_ORDER.includes(k)) : []), ...SECTION_ORDER])]
}
export function siteDesign(raw) {
  return {
    theme: SITE_THEMES.some(t => t.id === raw?.theme) ? raw.theme : 'clubhouse',
    background: normalizeColor(raw?.background, '#ffffff'),
  }
}
export function siteColorTokens(background, primary) {
  const canvas = normalizeColor(background), brand = normalizeColor(primary, '#0f766e')
  const dark = contrastText(canvas) === '#ffffff'
  const lifted = mix(canvas, '#ffffff', dark ? .055 : .55)
  const surface = dark && contrast(lifted, '#ffffff') < 4.5 ? mix(canvas, '#000000', .15) : lifted
  // Mid-tone backgrounds need consistent surfaces to retain readable foregrounds.
  let tint = mix(surface, brand, .08)
  if (contrast(tint, contrastText(canvas)) < 4.5) tint = surface
  const surfaces = [canvas, surface, tint]
  const text = readable(contrastText(canvas), surfaces)
  const muted = readable(mix(text, canvas, .35), surfaces)
  const ink = readable(brand, surfaces)
  const tokens = {
    '--canvas': canvas, '--surface': surface, '--card': surface, '--bg': canvas,
    '--text': text, '--text-secondary': muted, '--text-muted': muted, '--text-light': muted,
    '--border': mix(canvas, text, .18), '--border-strong': mix(canvas, text, .5),
    '--brand': brand, '--primary': brand, '--brand-accent': brand,
    '--brand-on': contrastText(brand), '--primary-on': contrastText(brand),
    '--brand-ink': ink, '--primary-ink': ink,
    '--brand-tint': tint, '--primary-soft': tint,
  }
  return { dark, tokens }
}
