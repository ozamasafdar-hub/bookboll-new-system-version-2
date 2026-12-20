import test from 'node:test'
import assert from 'node:assert/strict'
import { overrideChanges, scopeQuery, scheduleError, utcStamp } from '../src/lib/ruleScopes.js'
import { serviceRules } from '../src/lib/serviceRules.js'

const bookings = serviceRules.bookings.fields
test('an inherited field stays live until explicitly overridden, including zero', () => {
  const current = { rules:{ cancellation_hours:0 }, own:{} }
  assert.deepEqual(overrideChanges(bookings,current.rules,{},current),[])
  assert.deepEqual(overrideChanges(bookings,current.rules,{cancellation_hours:true},current),
    [{key:'cancellation_hours',expected:null,value:'0',action:'set'}])
})

test('using inherited rules withdraws only the chosen override with its original version', () => {
  const current = { rules:{ booking_hold_minutes:9, cancellation_hours:0 }, own:{booking_hold_minutes:3,cancellation_hours:7} }
  assert.deepEqual(overrideChanges(bookings,current.rules,{booking_hold_minutes:true,payment_timeout_grace_minutes:true},current),
    [{key:'cancellation_hours',expected:7,action:'inherit'}])
})

test('empty membership and event notices can explicitly replace a parent notice', () => {
  for (const [module,key] of [['memberships','trial_cancel_policy'],['events','event_join_notice']]) {
    const current = { rules:{ [key]:'Parent' }, own:{} }
    assert.deepEqual(overrideChanges(serviceRules[module].fields,{[key]:''},{[key]:true},current),
      [{key,value:'',action:'set',expected:null}])
  }
})
test('venue selection does not grant providers a choice of business', () => {
  assert.equal(scopeQuery({venue:2,target:3}),'/admin/service-rules?scope=platform&venue=2')
  assert.equal(scopeQuery({scope:'city',target:3}),'/admin/service-rules?scope=city&target=3')
})
test('schedule validation rejects elapsed or inverted ranges and sends UTC times', () => {
  const date = '2026-12-23T08:15'
  const now = Date.parse(date)
  assert.ok(scheduleError(date,'',now))
  assert.ok(scheduleError('',date,now))
  assert.ok(scheduleError(date,date,now-1))
  assert.equal(scheduleError('',date,now-1),'')
  assert.equal(Date.parse(utcStamp(date)),now)
  assert.equal(utcStamp(''),null)
})
