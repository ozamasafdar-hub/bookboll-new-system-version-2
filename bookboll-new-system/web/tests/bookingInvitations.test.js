import test from 'node:test'
import assert from 'node:assert/strict'
import { validHeadcount, shareUrl, takeInvitation } from '../src/events/invitations/schedule.js'
import { buildAccount, filterActivities } from '../src/events/account/activities.js'
import { quoteBooking } from '../src/customer/booking.js'
import { reviewDays } from '../src/events/checkout/review.js'

test('independent court sessions have one extension each and agree with order review',()=>{
  const listing={listing_type:'per_space',extension_pricing:'percent',extension_value:20}
  for (const [counts,totals] of [[[2,2],[180,180]],[[2,1],[180,100]],[[1,2],[180,100]],[[1,1,1],[280]]]){
    const windows=counts.map((count,i)=>({start_time:(10+i)+':00',end_time:(11+i)+':00',slot_count:count,price:100}))
    const q=quoteBooking(listing,windows)
    const [day]=reviewDays({perDay:[{sessions:q.sessions}]})
    assert.deepEqual(day.lines.flatMap(line=>line.units.map(u=>u.amount)),totals)
    assert.equal(q.savings,totals.filter(x=>x>100).length*20)
  }
})
test('paid places can exceed the suggested venue capacity',()=>{
  assert(validHeadcount(12))
  for(const n of [0,-1,2.1,'',NaN,Infinity]) assert(!validHeadcount(n))
})
test('a fragment is stripped before routing. No token in requests, paths or query strings',()=>{
  const token='ef'.repeat(32)
  for(const arabic of [true,false]){
    const url=new URL(shareUrl('https://preview.invalid',token,arabic))
    assert.equal(url.search,'')
    assert.equal(url.pathname,arabic?'/ar/invitation':'/invitation')
    const history={state:{position:1},replaceState(value,_,path){this.state=value;this.path=path}}
    takeInvitation(url,history)
    assert.deepEqual(history.state,{position:1,invitation:token})
    assert.equal(history.path,url.pathname)
    url.hash='invite=not-a-link'
    takeInvitation(url,history)
    assert.equal(history.state.invitation,null)
  }
  assert.equal(shareUrl('https://preview.invalid','?private=1'), '')
})

test('a guest visit counts as a joined booking, with no host actions or payment access',()=>{
  const visits=[{host:'Ali',windows:[{venue:'Al Sadd',listing:'Padel',date:'2027-01-08',start_time:'18:00',end_time:'20:00',timezone:'Asia/Qatar'}]}]
  const {items,orders}=buildAccount([],[],[],Date.parse('2027-01-08T15:05Z'),visits)
  assert.equal(orders.size,0)
  assert.equal(filterActivities(items,{role:'joined',type:'bookings',q:'sadd'}).counts.upcoming,1)
  assert.equal(filterActivities(items,{role:'booked'}).visible.length,0)
  assert.equal(filterActivities(items,{type:'events'}).visible.length,0)
  assert.deepEqual(items[0].rows,[])
  assert.equal(buildAccount([],[],[],Date.parse('2027-01-08T17:00Z'),visits).items[0].period,'past')
})
test('rehearsal credentials are removed before routing and never reused as free invitations',()=>{
  const secret='ab'.repeat(32)
  const history={state:{invitation:secret},replaceState(value,_,path){this.state=value;this.path=path}}
  const url=new URL('https://preview.invalid/ar/invitation#trial=12.'+secret)
  takeInvitation(url,history)
  assert.equal(history.path,'/ar/invitation')
  assert.equal(history.state.invitation,null)
  assert.equal(history.state.trial,'12.'+secret)
  url.hash='invite='+secret
  takeInvitation(url,history)
  assert.equal(history.state.invitation,secret)
  assert.equal(history.state.trial,null)
})
test('a guest with two parallel visits can reopen the right one without exposing the owner receipt',()=>{
  const visits=['free','paid'].map(admission=>({host:'Ali',admission,visit_id:'opaque-'+admission,
    windows:[{venue:'Al Sadd',listing:'Padel',date:'2027-01-08',start_time:'18:00',end_time:'20:00',timezone:'Asia/Qatar'}]}))
  const {items,orders}=buildAccount([],[],[],Date.parse('2027-01-08T15:05Z'),visits)
  assert.equal(orders.size,0)
  assert.equal(new Set(items.map(i=>i.key)).size,2)
  assert.equal(items.find(i=>i.visitId==='opaque-paid').admission,'paid')
})
