import assert from 'node:assert/strict'
import test from 'node:test'
import {eventActivity, filtersForActivity, membershipActivity} from '../src/lib/programActivity.js'

const data = {
  venues:[{id:8,name:'Doha gym',country_id:1,city_id:2}],
  programs:[{id:3,name:'Winter camp',venue_id:8}],
  enrolments:[
    {program_id:3,day:'2026-12-03',status:'active',members:2,visits:5},
    {program_id:3,day:'2027-02-04',status:'paused',members:1,visits:2},
  ],
  events:[
    {id:1,title:'Friday doubles',sport:'Tennis',game_date:'2026-12-20',location_id:8,status:'open',max_players:10,accepted:3,waitlisted:1},
    {id:2,title:'Holiday doubles',sport:'Tennis',game_date:'2026-12-21',location_id:8,status:'cancelled',max_players:10,accepted:2,waitlisted:4},
  ],
}
test('cohort dates, states, geography and listing filters use register counts',() => {
  const f = {...filtersForActivity(),country:'1',city:'2',venue:'8',program:'3',search:'camp'}
  const report = membershipActivity(data,f)
  assert.deepEqual(report.kpis.map(([,v])=>v),[3,2,1,7])
  assert.deepEqual(report.trend.map(p=>p.value),[2,0,1])
  assert.equal(membershipActivity(data,{...f,from:'2027-01-01',status:'paused'}).rows[0].members,1)
  assert.equal(membershipActivity(data,{...f,country:'4'}).rows.length,0)
})
test('cancelled events stay visible and contribute no seats or registrations to capacity totals',() => {
  const f = {...filtersForActivity(),sport:'Tennis',city:'2',from:'2026-12-20',to:'2026-12-21'}
  assert.deepEqual(eventActivity(data,f).kpis.map(([,v])=>v),[2,3,1,'30%'])
  assert.deepEqual(eventActivity(data,{...f,status:'cancelled'}).kpis.map(([,v])=>v),[1,0,0,'—'])
  assert.equal(eventActivity(data,{...f,sport:'Football'}).rows.length,0)
})

test('cancellation keeps the published record and removes its roster from demand and seat utilisation',() => {
  const filter={...filtersForActivity(),search:'Friday doubles'}
  const before=eventActivity(data,filter)
  assert.deepEqual([before.occupied,before.capacity,before.cancelled],[3,10,0])
  const after=eventActivity({...data,events:data.events.map(event=>({...event,status:'cancelled'}))},filter)
  assert.deepEqual([after.occupied,after.capacity,after.cancelled],[0,0,1])
  assert.deepEqual(after.registrations.map(r=>r.value),[0,0,0])
  assert.equal(after.rows[0].accepted,3)
})
