import { contrastText, normalizeColor } from './siteDesign.js'

// Calendar labels need the same contrast over open slots and shaded closures.
function opaqueHex(value) {
  return typeof value === 'string' ? normalizeColor(value, null) : null
}

export function calendarEventColors(color, fallback) {
  const background = opaqueHex(color) || opaqueHex(fallback) || '#64748b'
  return { '--c': background, '--tc': contrastText(background) }
}
