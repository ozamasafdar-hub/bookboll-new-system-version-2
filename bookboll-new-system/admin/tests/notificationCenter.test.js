import { test } from 'node:test'
import assert from 'node:assert/strict'
import { teamPreview, overrides, visibleNotices } from '../src/lib/notificationCenter.js'

test('role and personal assignments overlap only once and honour opt-outs',()=>{
  const members=[{id:1,role:'owner',eligible:['booking'],email:['booking']},{id:2,role:'staff',eligible:['booking'],email:[]},{id:3,role:'staff',eligible:[],email:[]}]
  const rule={booking:{roles:['staff'],people:[1,2]}}
  assert.deepEqual(teamPreview(members,rule,'booking').recipients.map(p=>p.id),[1,2])
  assert.deepEqual(teamPreview(members,rule,'booking',true).recipients.map(p=>p.id),[1])
  assert.deepEqual(teamPreview(members,{},'booking').recipients.map(p=>p.id),[1])
})
test('reading a pending action keeps it visible',()=>{
  const n={action:true,read:true}
  assert.deepEqual(visibleNotices([n],'action'),[n])
  assert.deepEqual(visibleNotices([n],'unread'),[])
})
test('resetting one override keeps other changes and inherits future defaults',()=>{
  const parent={email:{on:true,body:'Hi'},whatsapp:{on:false}}
  assert.deepEqual(overrides({...parent,whatsapp:{on:true}},parent),{whatsapp:{on:true}})
  assert.equal(overrides(parent,parent),undefined)
})
