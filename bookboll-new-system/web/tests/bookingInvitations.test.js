import test from 'node:test'
import assert from 'node:assert/strict'
import { eligibleIds, visibleRows, groupTimes, pickedTimes, planStats, shareUrl, takeInvitation } from '../src/events/invitations/schedule.js'

const rows = Array.from({length:100},(_,i)=>({
  id:i+1,booking_id:'BKN_'+String(i+1).padStart(3,'0'),
  venue:{id:7,name:'East Park'},listing:{id:4,name:'Padel',capacity:4},
  date:i<3?'2027-01-02':'2027-01-04',start_time:i%3===2?'11:00':'10:00',end_time:i%3===2?'12:00':'11:00',
  reason:({9:'pending',12:'transferred',77:'cancelled',89:'past'})[i]||null,
}))
test('A01 one selection supports one, two or six links and keeps simultaneous units distinct',()=>{
  const units=rows.slice(0,6)
  assert.deepEqual(['together','date','booking'].map(mode=>planStats(units,mode).links),[1,2,6])
  assert.deepEqual(groupTimes(units).map(g=>g.units.length),[2,1,2,1])
  assert.equal(planStats([], 'together').links,0)
})
test('A03 a search or page never drops hidden choices or selects ineligible bookings',()=>{
  assert.equal(eligibleIds(rows).length,96)
  const selected=[...eligibleIds(visibleRows(rows,'bkn_001')),...eligibleIds(visibleRows(rows,'100'))]
  assert.deepEqual(selected,[1,100])
  assert.deepEqual(pickedTimes(rows,[...selected,10,13,78,90,110]).map(r=>r.id),selected)
  assert.equal(visibleRows(rows,'East Park').length,100)
})
test('A06 venue player suggestions never supply a limit. Host allocations are shared',()=>{
  assert.equal(planStats(rows).limit,null)
  const reserved=[{places:12},...rows]
  assert.equal(planStats(reserved).limit,12)
  assert.equal(planStats([...reserved,{places:8}]).conflict,true)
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
