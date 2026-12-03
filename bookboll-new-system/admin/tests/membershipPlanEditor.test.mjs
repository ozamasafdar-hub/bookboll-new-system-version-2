import {test} from 'node:test'
import assert from 'node:assert/strict'
import {editMembership, membershipPayload, venueCurrency, scheduleIssue, stepIssue} from '../src/lib/membershipPlanEditor.js'
test('source currency comes from the chosen venue or its country and never defaults to a previous venue', () => {
  const countries=[{id:1,currency_code:'QAR'},{id:2,currency_code:'AUD'}],cities=[{id:8,country_id:2,currency_override:'NZD'}]
  assert.equal(venueCurrency({currency_override:'JPY',country_id:1},countries,cities),'JPY')
  assert.equal(venueCurrency({city_id:'8'},countries,cities),'AUD')
  assert.equal(venueCurrency({country_id:1},countries,cities),'QAR')
  assert.equal(venueCurrency({},countries,cities),'')
})
test('automatic terms clear conflicting manual settings and use bounded introductory periods', () => {
  const form=editMembership({name:'Academy',monthly_price:100,contact_phone:'old',listing_details:{billing_mode:'automatic',duration_unit:'days',duration_count:10,session_count:5,pause_mode:'allowed',cancel_mode:'immediate',promotion:'offer',offer_price:60,offer_cycles:3,commitment_months:12}})
  let p=membershipPayload(form,'QAR',false)
  assert.ok(!Object.hasOwn(p,'contact_phone'))
  assert.equal(p.listing_details.pause_mode,'disabled')
  assert.equal(p.listing_details.cancel_mode,'period_end')
  assert.equal(p.listing_details.duration_unit,null)
  assert.equal(p.listing_details.session_count,null)
  assert.equal(p.listing_details.commitment_months,12)
  assert.equal(stepIssue('offers',p,'QAR'),'')
  form.billing_interval='weekly'
  p=membershipPayload(form,'QAR',false)
  assert.equal(p.listing_details.commitment_months,null)
  assert.match(stepIssue('offers',p,'QAR'),/how many/)
})
test('free calendar months stay calendar months, manual trials expire and old offers retain their fee', () => {
  const form=editMembership({monthly_price:100,listing_details:{promotion:'trial',trial_months:1,trial_policy:'auto_charge',age_group:'Ages 4–5'}})
  const t=membershipPayload(form,'AUD',false).listing_details
  assert.equal(t.trial_months,1)
  assert.equal(t.trial_policy,'expires')
  const automatic=editMembership({listing_details:{billing_mode:'automatic',promotion:'trial',trial_months:2,trial_policy:'expires'}})
  assert.equal(membershipPayload(automatic,'AUD',false).listing_details.trial_policy,'expires')
  automatic.listing_details.trial_policy='auto_charge'
  assert.equal(membershipPayload(automatic,'AUD',false).listing_details.trial_policy,'auto_charge')
  assert.equal(t.age_group,'Ages 4–5')
  form.listing_details={...form.listing_details,promotion:'offer',offer_price:75}
  const offer=membershipPayload(form,'AUD',false)
  assert.equal(offer.listing_details.offer_price,75)
  assert.equal(offer.listing_details.offer_cycles,null)
  assert.equal(offer.listing_details.trial_months,null)
  assert.equal(stepIssue('offers',offer,'AUD'),'')
})
test('class timetable rejects overlaps on the same day and allows back-to-back sessions', () => {
 const monday={weekday:1,start_time:'09:00',end_time:'10:00'}
 assert.equal(scheduleIssue([monday,{...monday,start_time:'10:00',end_time:'11:00'}]),'')
 assert.match(scheduleIssue([monday,{...monday,start_time:'09:30'}]),/overlap on Monday/)
 assert.equal(scheduleIssue([monday,{...monday,weekday:2}]),'')
})
test('seven structured audiences continue to populate the existing age and gender filters', () => {
 const f=editMembership({audience:'kids',gender_policy:'women'})
 assert.equal(f.listing_details.audience_group,'kids_female')
 f.listing_details.audience_group='adults_male'
 const p=membershipPayload(f,'GBP',false)
 assert.equal(p.audience,'adults')
 assert.equal(p.gender_policy,'men')
})
