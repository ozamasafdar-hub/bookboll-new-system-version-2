import test from 'node:test'
import assert from 'node:assert/strict'
import { findPlayers, ownerRoster } from '../src/events/invitations/ownerRoster.js'

const slot={
  date:'2027-01-09',start_time:'19:00:00',end_time:'21:00:00',
  timezone:'Asia/Qatar',listing:'Padel',venue:'Al Sadd',
}
const players=['Amina','علي','', 'Aziz'].map((name,i)=>({
  name,admission:i===2?'paid':'free',joined_at:'2027-01-08T22:30:00.000Z',
}))
const counts={ total:4, free:3, paid:1 }

test('the owner sees a single booking and read-only admission details',()=>{
  const roster=ownerRoster({
    windows:[{...slot,booking_id:44}],counts,token:'private',
    players:players.map(row=>({...row,payment_id:24,phone:'private',email:'private',user_id:4})),
  })
  assert.deepEqual(roster.slot,slot)
  assert.deepEqual(roster.counts,counts)
  assert.deepEqual(roster.players,players.map((row,i)=>({...row,number:i+1})))
  assert.deepEqual(findPlayers(roster.players,'paid',''),[roster.players[2]])
  assert.deepEqual(findPlayers(roster.players,'total','  MINA '),[roster.players[0]])
  assert.deepEqual(findPlayers(roster.players,'free','علي'),[roster.players[1]])
  assert.equal(findPlayers(roster.players,'paid','علي').length,0)
})

test('loading a valid empty roster is distinct from a malformed or incomplete response',()=>{
  const empty={players:[],counts:{total:0,free:0,paid:0},windows:[slot]}
  assert.deepEqual(ownerRoster(empty).players,[])
  const roster={players,counts,windows:[slot]}
  for (const bad of [null,{}, {...empty,counts}, {...roster,windows:[slot,slot]},
    {...roster,counts:{total:4,free:4,paid:0}},
    {...roster,players:players.map(x=>({...x,admission:'unknown'}))}]) {
    assert.equal(ownerRoster(bad),null)
  }
})
