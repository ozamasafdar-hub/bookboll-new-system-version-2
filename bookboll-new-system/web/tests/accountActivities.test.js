import { test } from 'node:test'
import assert from 'node:assert/strict'
import { buildAccount,filterActivities,participation,hasPass } from '../src/events/account/activities.js'

const day='2027-02-05', tomorrow='2027-02-06', timezone='Asia/Qatar'
const now=Date.parse(day+'T09:00:00+03:00')
const game={id:'game',title:'Friday game',game_date:day,timezone,start_time:'10:00',end_time:'11:00',booking_ids:[1,2]}
const unit=(id,date=day,extra={})=>({id,date,booking_id:'BKN_'+id,venue_id:1,listing_id:1,timezone,
  listing:{name:'Court'},venue:{name:'Club'},start_time:'10:00',end_time:'11:00',
  status:'confirmed',checkout_reference:'CHK-01KH0000000000000000000001',...extra})

test('groups only an explicit order, venue, listing and day and retains cancellation history',()=>{
  const data=buildAccount([unit(1),unit(2),unit(3,tomorrow),unit(4,day,{listing_id:2}),
    unit(5,day,{checkout_reference:null}),unit(6,day,{checkout_reference:null}),unit(7,day,{status:'cancelled'})],[],[],now)
  assert.equal(data.orders.size,3)
  assert.equal(data.orders.get(data.units[0].orderKey).length,5)
  assert.deepEqual(filterActivities(data.items,{}).counts,{upcoming:5,past:0,cancelled:1})
  assert.deepEqual(filterActivities(data.items,{q:'BKN_2'}).visible[0].rows.map(r=>r.id),[1,2])
})

test('all checkout windows belong to one guest visit until the final time ends',()=>{
  const windows=[{start_time:'10:00',end_time:'11:00',units:1},{start_time:'13:00',end_time:'15:00',units:2}]
    .map(w=>({...w,date:day,timezone,listing:'Court',venue:'Club'}))
  const visit={windows,visit_id:7,admission:'paid',host:'Salma'}
  const feed=hour=>buildAccount([],[],[],Date.parse(day+'T'+hour+':00:00+03:00'),[visit])
  const result=filterActivities(feed(12).items,{role:'joined'})
  assert.equal(result.counts.upcoming,1)
  assert.deepEqual(result.visible[0].windows,windows)
  assert.equal(feed(16).items[0].period,'past')
  assert.equal(feed(12).orders.size,0)
})

test('a playing host has one activity with all actions and the latest attempt',()=>{
  const requests=[{id:'new',status:'accepted',game},{id:'old',status:'cancelled',game}]
  const data=buildAccount([unit(1),unit(2)],[game],requests,now)
  assert.equal(data.items.length,1)
  assert.equal(data.items[0].event.playing,true)
  assert.equal(hasPass(data.items[0].event),true)
  assert.deepEqual(data.events.get('game').history.map(x=>x.id),['old'])
  for(const role of ['hosting','joined','booked']) assert.equal(filterActivities(data.items,{role}).visible.length,1)
  const asGuest=buildAccount([],[],requests,now)
  assert.equal(asGuest.items[0].rows.length,0)
  assert.equal(asGuest.orders.size,0)
  assert.equal(filterActivities(asGuest.items,{role:'hosting'}).visible.length,0)
})

test('venue-local end, including a midnight crossing, determines the period independently of the device',()=>{
  const bookings=[unit(1),unit(2,tomorrow),unit(3,day,{listing_id:3,start_time:'23:00',end_time:'02:00'})]
  const at=time=>buildAccount(bookings,[],[],Date.parse(time)).units.map(b=>b.period)
  assert.deepEqual(at(day+'T08:00:00Z'),['past','upcoming','upcoming'])
  assert.deepEqual(at(day+'T23:00:00Z'),['past','past','upcoming'])
})

test('parallel events stay separate and pagination operates on activities, not individual roles',()=>{
  const games=Array.from({length:23},(_,i)=>({...game,id:'event-'+i,booking_ids:[]}))
  const data=buildAccount([],games,[{game:games[1],status:'pending'}],now)
  const result=filterActivities(data.items,{type:'events',page:999})
  assert.deepEqual([result.current,result.pages,result.visible.length,result.counts.upcoming],[3,3,3,23])
  assert.equal(filterActivities(data.items,{q:'missing'}).visible.length,0)
  assert.equal(filterActivities(data.items,{role:'joined'}).visible.length,1)
})

test('a cancelled event does not cancel the owned venue booking and unpaid holds have no pass',()=>{
  const data=buildAccount([unit(1)],[{...game,status:'cancelled'}],[],now)
  assert.equal(data.items[0].period,'upcoming')
  assert.equal(data.events.get('game').period,'cancelled')
  assert.equal(participation({status:'payment_pending',seat_reserved_until:new Date(now).toISOString()},now),'expired')
  assert.equal(participation({status:'accepted',checkout_required:true},now),'payment_pending')
  assert.equal(participation({status:'accepted',payment_status:'refunded'},now),'refunded')
  assert.equal(buildAccount([],[],[],now).items.length,0)
})

test('only an active accepted place exposes confirmation and old requests never restore entry',()=>{
  const eligible=(current,hosted=[],rows=[])=>hasPass(buildAccount(rows,hosted,[
    {id:'new',game,...current},{id:'old',status:'accepted',game}
  ],now).events.get(game.id))
  assert.equal(eligible({status:'accepted'}),true)
  for(const status of ['pending','rejected','waitlisted','cancelled','payment_pending']) assert.equal(eligible({status}),false)
  assert.equal(eligible({status:'accepted',game:{...game,moderation_status:'removed'}}),false)
  assert.equal(eligible({status:'accepted'},[game],[unit(1,day,{status:'pending'})]),false)
  assert.equal(eligible({status:'accepted'},[game],[unit(1,day,{status:'cancelled'})]),false)
})
