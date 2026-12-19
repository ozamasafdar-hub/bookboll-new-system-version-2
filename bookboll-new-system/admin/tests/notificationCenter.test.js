import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { teamPreview, overrides, visibleNotices, groupNotices, deliveryCsv } from '../src/lib/notificationCenter.js'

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
test('daily digest keeps actions separate and preserves every link',()=>{
  const base={ts:'2026-12-17T10:00:00Z',to:'/bookings'}
  const items=[base,{...base,action:true},base]
  assert.equal(groupNotices(items,false)[0].rows.length,3)
  const groups=groupNotices(items,true)
  assert.equal(groups[0].rows[0].action,true)
  assert.equal(groups[1].rows.length,2)
})
test('delivery export only includes masked display data and escapes cells',()=>{
  const csv=deliveryCsv([{id:1,label:'=1+1',recipient:'Team ••11',email:'private@example.com',body:'hidden'}])
  assert.match(csv,/'=1/)
  assert.doesNotMatch(csv,/example|hidden/)
})

test('Arabic delivery exports keep the same masked fields and preserve formula protection',()=>{
  const csv=deliveryCsv([{id:12,label:'=Unsafe',recipient:'عميل ••82',email:'secret@example.com'}],{
    headers:['الرقم','المرجع','الرسالة','المستلم','القناة','الحالة','الوقت','المحاولات','الإعادة'],
    format:row=>({...row,state:'تم التسليم'}),
  })
  assert.ok(csv.includes('تم التسليم') && csv.includes("'=Unsafe") && !csv.includes('secret'))
})

test('every delivery title and category has an Arabic label',()=>{
  const ar=JSON.parse(readFileSync(new URL('../src/locales/notifications.ar.json',import.meta.url)))
  for(const source of ['Document','Booking','Booking link','Payment','Member link','Member access','Subscription','Event host','Event player','Event credit','Payout','Payout schedule','Refund update','Credit return','Team access','Approval decision']){
    assert.match(ar[source]||'',/\p{Script=Arabic}/u,source)
  }
  for(const file of ['NotificationOutbox','ServiceNotices','EventNotices','PayoutNotifications','RequestNotices','RefundNotifications','DeliveryOperations']){
    const php=readFileSync(new URL('../../../bookboll-BACKEND/app/Services/'+file+'.php',import.meta.url),'utf8')
    const definitions=php.match(/public const (?:EVENTS|TITLES|LABELS)\s*=\s*\[([^\]]+)\]/)[1]
    for(const [,title] of definitions.matchAll(/=>\s*'([^']+)'/g))assert.match(ar[title]||'',/\p{Script=Arabic}/u,title)
  }
})
