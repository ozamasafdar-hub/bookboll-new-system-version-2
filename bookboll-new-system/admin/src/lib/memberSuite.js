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
export const passLabels = {time_pass:'Prepaid time pass', drop_in:'Single visit', session_pack:'Visit pack', course_pass:'Prepaid course term', camp_pass:'Prepaid camp term'}
export function passEndsOn(start, {duration_unit:unit,duration_count:count,access_window,term_ends_on}) {
  if (access_window === 'fixed') return term_ends_on || ''
  if(unit==='months') return packageEndsOn(start,count)
  if(!['days','weeks'].includes(unit) || !Number.isInteger(Number(count)) || Number(count)<1 || !/^\d{4}-\d{2}-\d{2}$/.test(start || '')) return ''
  const last = new Date(start+'T00:00:00Z')
  last.setUTCDate(last.getUTCDate()+Number(count)*(unit==='weeks'?7:1)-1)
  return last.toISOString().slice(0,10)
}
export function passCancellation(terms) {
  if(!terms) return ''
  if(terms.cancel_mode==='immediate') return terms.session_count?'Cancellation ends access immediately and forfeits unused visits.':'Cancellation ends access immediately.'
  if(!terms.session_count) return 'Members keep access through the last day of their pass.'
  return terms.access_window === 'fixed' || terms.duration_unit ? 'Members keep unused visits until the pass expires.':'Members keep all unused visits.'
}
export function passActions(member, today) {
  const terms=member?.access_terms
  if (!terms || (member.ends_on && member.ends_on < today) || ['cancelled','expired','exhausted'].includes(member.effective_status)) return {}
  const pausable=['course_pass','camp_pass'].includes(terms.access_type) && terms.pause_mode==='allowed'
  return {
    pause:pausable && member.status==='active' && member.effective_status==='active',
    resume:pausable && member.status==='paused',
    cancel:terms.cancel_mode==='immediate' && (member.status==='active' || pausable && member.status==='paused'),
  }
}
export function memberCountry(venueIso='', languages=globalThis.navigator?.languages || [], zone=Intl.DateTimeFormat().resolvedOptions().timeZone) {
  if (/^[A-Za-z]{2}$/.test(venueIso)) return venueIso.toUpperCase()
  const zones={'Asia/Qatar':'QA','Asia/Karachi':'PK','Asia/Dubai':'AE','Asia/Riyadh':'SA','Asia/Kolkata':'IN','Asia/Calcutta':'IN','Europe/London':'GB'}
  if(zones[zone])return zones[zone]
  for(const language of languages) { const region=String(language).match(/[-_]([A-Za-z]{2})(?:-|$)/)?.[1]; if(region)return region.toUpperCase() }
  return ''
}
