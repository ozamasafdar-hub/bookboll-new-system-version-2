export const intervals = { once: 'One-time', weekly: 'Every week', monthly: 'Every month', yearly: 'Every year' }
export const periodLabel = value => intervals[value] || 'One-time'
export const localDate = () => { const d=new Date(); return `${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,'0')}-${String(d.getDate()).padStart(2,'0')}` }
// Inclusive last day of the package, matching addMonthsNoOverflow()->subDay().
export function packageEndsOn(startsOn, months) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(startsOn || '') || !(Number(months)>0)) return ''
  const [year,month,day] = startsOn.split('-').map(Number)
  const nextMonth = month-1+Number(months)
  const lastDay = new Date(Date.UTC(year,nextMonth+1,0)).getUTCDate()
  return new Date(Date.UTC(year,nextMonth,Math.min(day,lastDay)-1)).toISOString().slice(0,10)
}
export function memberCountry(venueIso='', languages=globalThis.navigator?.languages || [], zone=Intl.DateTimeFormat().resolvedOptions().timeZone) {
  if (/^[A-Za-z]{2}$/.test(venueIso)) return venueIso.toUpperCase()
  const zones={'Asia/Qatar':'QA','Asia/Karachi':'PK','Asia/Dubai':'AE','Asia/Riyadh':'SA','Asia/Kolkata':'IN','Asia/Calcutta':'IN','Europe/London':'GB'}
  if(zones[zone])return zones[zone]
  for(const language of languages) { const region=String(language).match(/[-_]([A-Za-z]{2})(?:-|$)/)?.[1]; if(region)return region.toUpperCase() }
  return ''
}
