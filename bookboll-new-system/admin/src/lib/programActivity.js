import { eventFinancialTotals, eventPaymentTerms } from './eventPayments.js'
const total = (rows, field) => rows.reduce((sum, row) => sum + Number(row[field] || 0), 0)
const label = value => value ? value.charAt(0).toUpperCase() + value.slice(1).replaceAll('_', ' ') : 'Unrecorded'
const ranked = counts => [...counts.entries()].map(([label,value]) => ({label,value})).sort((a,b) => b.value-a.value || a.label.localeCompare(b.label))
const dateMatches = (day, f) => (!f.from || day >= f.from) && (!f.to || (day && day <= f.to))
const selected = (filter,value) => !filter || filter === String(value ?? '')
export const filtersForActivity = () => ({search:'',country:'',city:'',venue:'',program:'',status:'',sport:'',paymentMode:'',from:'',to:''})
export function locationMatches(venue, f) {
  return selected(f.country,venue?.country_id) && selected(f.city,venue?.city_id)
}
function increment(map,key,count) { map.set(key,(map.get(key) || 0) + count) }
function months(counts) {
  const keys = [...counts.keys()].sort()
  if (!keys.length) return []
  const points = []
  const end = keys.at(-1)
  for (const day = new Date(keys[0]+'-01T00:00:00Z'); points.length < 1200; day.setUTCMonth(day.getUTCMonth()+1)) {
    const month = day.toISOString().slice(0,7)
    if (month > end) break
    points.push({label:month,value:counts.get(month) || 0})
  }
  return points
}
export function membershipActivity(data, f) {
  const programs = new Map(data.programs.map(row => [String(row.id),row]))
  const venues = new Map(data.venues.map(row => [String(row.id),row]))
  const search = f.search.trim().toLowerCase()
  const standings = new Map(), states = new Map(), trend = new Map()
  for (const row of data.enrolments) {
    const program = programs.get(String(row.program_id))
    if (!program || !dateMatches(row.day, f) || !selected(f.program,program.id) || !selected(f.status,row.status)) continue
    const venue = venues.get(String(program.venue_id))
    if (!locationMatches(venue,f) || !selected(f.venue,program.venue_id)) continue
    const name = program.name || 'Untitled membership'
    if (search && !(name+' '+(venue?.name || '')).toLowerCase().includes(search)) continue
    const result = standings.get(program.id) || {id:program.id,name,venue:venue?.name,members:0,active:0,visits:0}
    result.members += row.members
    if (row.status === 'active') result.active += row.members
    result.visits += row.visits
    standings.set(program.id,result)
    increment(states,label(row.status),row.members)
    if (row.day) increment(trend,row.day.slice(0,7),row.members)
  }
  const rows = [...standings.values()].sort((a,b) => b.members-a.members || a.name.localeCompare(b.name))
  return {rows,trend:months(trend),states:ranked(states),kpis:[
    ['Enrolments',total(rows,'members')],['Active now',total(rows,'active')],['Listings with enrolments',rows.length],['Present visits to date',total(rows,'visits')]]}
}
export function eventActivity(data, f) {
  const venues = new Map(data.venues.map(row => [String(row.id),row]))
  const states = new Map(), trend = new Map()
  const search = f.search.trim().toLowerCase()
  const rows = data.events.filter(event => {
    const venue = venues.get(String(event.location_id))
    const day = (event.game_date || '').slice(0,10)
    return dateMatches(day,f) && selected(f.status,event.status) && selected(f.sport,event.sport)
      && selected(f.paymentMode,eventPaymentTerms(event).mode)
      && selected(f.venue,event.location_id) && locationMatches({country_id:event.country_id ?? venue?.country_id,city_id:event.city_id ?? venue?.city_id},f)
      && (!search || [event.title,event.sport,venue?.name].join(' ').toLowerCase().includes(search))
  })
  for (const row of rows) {
    if (row.game_date) increment(trend,row.game_date.slice(0,7),1)
    increment(states,label(row.status),1)
  }
  const operating = rows.filter(row => row.status !== 'cancelled')
  const capped = operating.filter(row => row.max_players > 0)
  const capacity = total(capped,'max_players')
  const occupied = total(capped,'accepted')
  const accepted = total(operating,'accepted'), waiting = total(operating,'waitlisted')
  const registrations = [
    {label:'Accepted', value:accepted},
    {label:'Pending approval', value:total(operating,'pending')},
    {label:'Waitlisted', value:waiting},
  ]
  const cancelled = rows.length - operating.length
  return {rows,financials:eventFinancialTotals(rows),legacyCount:rows.filter(row=>eventPaymentTerms(row).mode==='legacy').length,trend:months(trend),states:ranked(states),registrations,cancelled,capacity,occupied,kpis:[
    ['Published events',rows.length],['Accepted players',accepted],['Waitlisted',waiting],
    ['Seats filled',capacity ? Math.round(occupied/capacity*100)+'%' : '—']]}
}
