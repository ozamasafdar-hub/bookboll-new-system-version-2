import test from 'node:test'
import assert from 'node:assert/strict'
import { datedScheduleIssue, finalInstalmentDate, termIssue } from '../src/lib/membershipSchedule.js'
import { editMembership, changeMembershipFormat, membershipPayload, stepIssue } from '../src/lib/membershipPlanEditor.js'
import { passEndsOn } from '../src/lib/memberSuite.js'

test('the provider preview projects the final Stripe anniversary in venue time', () => {
  assert.equal(finalInstalmentDate('2027-01-31T22:00:00Z', 2, 'Asia/Qatar'), '2027-03-01')
  assert.equal(finalInstalmentDate('2027-01-31T22:00:00Z', 3, 'UTC'), '2027-03-31')
  assert.equal(finalInstalmentDate('2027-01-31T22:00:00Z', 1, 'UTC'), '')
})

test('a new academy term asks for dates and a single day may be its whole term', () => {
  const form = editMembership({location_id:12,name:'Junior academy',sport_category:'Basketball'})
  changeMembershipFormat(form,'course')
  assert.equal(form.listing_details.access_window,'fixed')
  assert.match(stepIssue('details',form,'QAR'),/first and last/)
  Object.assign(form.listing_details,{term_starts_on:'2027-03-15',term_ends_on:'2027-03-15'})
  const payload=membershipPayload(form,'QAR',false)
  assert.equal(payload.listing_details.duration_unit,null)
  assert.equal(stepIssue('details',payload,'QAR'),'')
  assert.equal(passEndsOn('2027-02-10',payload.listing_details),'2027-03-15')
})

test('earlier courses still sell a term relative to joining; discarded dates never reach the sale payload', () => {
  const form=editMembership({id:7,billing_interval:'term',listing_details:{type:'course',duration_unit:'weeks',duration_count:8}})
  assert.equal(form.listing_details.access_window,'rolling')
  Object.assign(form.listing_details,{term_starts_on:'2027-01-01',term_ends_on:'2027-02-12'})
  const t=membershipPayload(form,'AUD',false).listing_details
  assert.equal(t.term_starts_on,null)
  assert.equal(t.term_ends_on,null)
  assert.equal(t.duration_count,8)
})

test('venue calendar dates, weekly overlaps and back-to-back sessions', () => {
  const terms={access_window:'fixed',term_starts_on:'2027-03-01',term_ends_on:'2027-03-31'}
  assert.match(termIssue({...terms,term_ends_on:'2027-02-30'}),/first and last/)
  const weekly=[{weekday:1,start_time:'09:00',end_time:'10:00'}]
  const date={date:'2027-03-01',start_time:'10:00',end_time:'11:00'}
  assert.equal(datedScheduleIssue([date],weekly,terms),'')
  assert.match(datedScheduleIssue([{...date,start_time:'09:30'}],weekly,terms),/overlap/)
  assert.match(datedScheduleIssue([date,date],weekly,terms),/overlap/)
  assert.match(datedScheduleIssue([{...date,date:'2027-04-01'}],[],terms),/inside/)
})
