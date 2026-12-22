import { mapCustomerBooking } from '../../lib/customerBookingPresentation.js'
import { toMinutes } from '../../lib/slots.js'

const inactive = ['cancelled', 'canceled', 'refunded']
const ended = ['cancelled','rejected','declined','withdrawn','expired','removed','left']
export const eventClosed = game => game?.status === 'cancelled' || game?.moderation_status === 'removed'
export const gameUrl = game => (game.game_type === 'tournament' ? '/tournaments/' : '/games/') + encodeURIComponent(game.id)

export function accountBooking(row) {
  const ref = /^CHK-[0-7][0-9A-HJKMNP-TV-Z]{25}$/.test(row.checkout_reference) ? row.checkout_reference : ''
  return { ...mapCustomerBooking(row), gameSize:Number(row.game_size)||0, listingId: row.listing_id, venueId: row.venue_id,
    checkoutReference: ref, orderKey: ref || 'single-' + row.id, customerCancellation: !!row.customer_cancellation,
    sessionPricing: row.session_pricing,
    paid: row.paid_amount == null ? null : Number(row.paid_amount), credit: Number(row.booking_credit || 0),
    timezone: row.timezone, address: row.address, mapUrl: row.map_url, phone: row.phone, documents: row.documents || [] }
}

function localClock(now, zone) {
  try {
    const parts = Object.fromEntries(new Intl.DateTimeFormat('en-CA', {
      timeZone: zone || undefined, year:'numeric', month:'2-digit', day:'2-digit',
      hour:'2-digit', minute:'2-digit', hourCycle:'h23',
    }).formatToParts(now).map(({type,value}) => [type,value]))
    return [parts.year + '-' + parts.month + '-' + parts.day, +parts.hour * 60 + +parts.minute]
  } catch { return localClock(now) }
}

export function hasPass(event) {
  return event.period === 'upcoming' && !eventClosed(event.game) && event.playing &&
    (!event.rows.length || event.rows.some(r => r.period === 'upcoming' && r.booking_status === 'confirmed'))
}

export function participation(request, now) {
  if (!request) return ''
  if (ended.includes(request.status)) return request.status
  if (['refunded','refund_pending'].includes(request.payment_status)) return request.payment_status
  if (request.status === 'payment_pending' || request.checkout_required || request.payment_status === 'awaiting_payment') {
    return Date.parse(request.seat_reserved_until) <= now ? 'expired' : 'payment_pending'
  }
  return request.status
}

export function buildAccount(bookings, hosted, joined, now = Date.now(), visits = []) {
  const activities = new Map(), orders = new Map(), events = new Map(), links = new Map(), clocks = new Map()
  function period(day, start, end, zone) {
    if (!day) return 'upcoming'
    if (!clocks.has(zone)) clocks.set(zone,localClock(now, zone))
    const [date, minutes] = clocks.get(zone)
    let last = end ? toMinutes(end) : 1440
    if (end && start && last <= toMinutes(start)) last += 1440
    const elapsed = (Date.parse(date) - Date.parse(day)) / 60000 + minutes
    return elapsed >= last ? 'past' : 'upcoming'
  }
  function addEvent(game, isHost) {
    const event = {game, host:isHost, history:[], rows:[]}
    events.set(game.id, event)
    if (isHost) for (const id of game.booking_ids || []) links.set(String(id), event)
    return event
  }
  for (const game of hosted) addEvent(game,true)
  // The API orders attempts by creation time and then row ID, newest first.
  for (const req of joined) {
    const game = req.game || {id:'missing-'+req.id, status:'cancelled', unavailable:true}
    const event = events.get(game.id) || addEvent(game,false)
    if (event.request) event.history.push(req)
    else {
      event.request = req
      event.state = participation(req,now)
      event.playing = event.state === 'accepted'
    }
  }
  const units = bookings.map(accountBooking).sort((a,b)=> a.booking_date.localeCompare(b.booking_date)
    || a.start_time?.localeCompare(b.start_time) || a.id-b.id)
  for (const row of units) {
    const event = links.get(String(row.id))
    if (event) { row.eventId = event.game.id; event.rows.push(row) }
    if (!orders.has(row.orderKey)) orders.set(row.orderKey, [])
    orders.get(row.orderKey).push(row)
    row.period = inactive.includes(row.booking_status) ? 'cancelled' : row.booking_status === 'completed'
      ? 'past' : period(row.booking_date,row.start_time,row.end_time,row.timezone)
    const id = event ? ['event',event.game.id,row.booking_date] : ['order',row.orderKey,row.venueId,row.listingId,row.booking_date,row.period==='cancelled']
    const key = JSON.stringify(id)
    if (!activities.has(key)) activities.set(key, {key,event,rows:[],date:row.booking_date})
    activities.get(key).rows.push(row)
  }
  for (const [id,event] of events) {
    const g = event.game
    const cancelled = eventClosed(g) || (!event.host && (ended.includes(event.state) || ['refunded','refund_pending'].includes(event.state)))
    event.period = cancelled ? 'cancelled' : ['completed','archived','ended'].includes(g.status) ? 'past'
      : period(g.game_date,g.start_time,g.end_time,g.timezone)
    if (event.rows.length) continue
    const key = JSON.stringify(['event',id,g.game_date])
    activities.set(key,{ key,event,rows:[],date:g.game_date || '' })
  }
  const items = Array.from(activities.values())
  for (const item of items) {
    const {event, rows} = item
    const game = event?.game
    item.period = rows.some(r=>r.period==='upcoming') ? 'upcoming' : rows.some(r=>r.period==='past') ? 'past'
      : (rows.length ? 'cancelled' : event.period)
    const first = rows.find(r=>r.period===item.period)
    item.sort = (item.date || '9999-12-31') + ' ' + (first?.start_time || game?.start_time || '')
    item.roles = [rows.length && 'booked', event?.host && 'hosting', event?.request && 'joined'].filter(Boolean)
    item.title = game?.title || game?.sport || first?.listingName
    item.venue = first?.locationName || (game?.hide_location && !event?.playing && !event?.host ? '' : game?.locationName || game?.custom_location_name)
    item.search = [item.title,item.venue,game?.sport,item.date, ...rows.flatMap(r=>[r.listingName,r.bookingRef,r.checkoutReference])].join(' ').toLowerCase()
  }
  // A guest visit belongs in counts, sorting and search. Never create an
  // owner row for it, which would expose booking actions to a participant.
  visits.forEach(({host,windows,visit_id,admission}, index) => {
    if(!windows?.length)return
    const first=windows[0]
    items.push({
      visitId:visit_id, admission, key: JSON.stringify(['guest',visit_id||index,first.date,first.start_time]), date:first.date,
      guest:first, windows, host, rows:[], roles:['joined'], title:first.listing, venue:first.venue,
      period:windows.some(w=>period(w.date,w.start_time,w.end_time,w.timezone)==='upcoming')?'upcoming':'past',
      sort:first.date+' '+first.start_time, search:[first.listing,first.venue,first.date,host].join(' ').toLowerCase(),
    })
  })
  return {items,units,orders,events}
}

export function filterActivities(items,{role='all',type='all',q='',period='upcoming',page=1}, size=10) {
  const counts = {upcoming:0,past:0,cancelled:0}
  const text = q.trim().toLowerCase()
  const matched = items.filter(item => (role==='all'||item.roles.includes(role)) &&
    (type==='all'|| (type==='events' ? !!item.event : !!item.guest || !!item.rows.length)) && item.search.includes(text))
  for (const item of matched) counts[item.period]++
  const list = matched.filter(x=>x.period===period).sort((a,b)=>
    (period==='upcoming'?1:-1)*a.sort.localeCompare(b.sort) || a.key.localeCompare(b.key))
  const pages = Math.max(1, Math.ceil(list.length/size))
  const current = Math.min(pages, Math.max(1,Number(page)||1))
  return {counts,pages,current,visible:list.slice((current-1)*size,current*size)}
}
