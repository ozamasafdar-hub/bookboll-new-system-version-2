import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { bookingEditorChanges, membershipMarketplaceStatus, pendingListingContent } from '../src/lib/approvalState.js'
import { editMembership, membershipPayload } from '../src/lib/membershipPlanEditor.js'

const approved = {
  id: 41, approval_status: 'approved', status: 'active', show_on_marketplace: true,
  marketplace_live: true, name: 'Club pass', description: 'Gym access', monthly_price: '90',
  photo_url: '/live.jpg', images: ['/live.jpg'], billing_interval: 'monthly', location_id: '27',
  listing_details: { type: 'ongoing', billing_mode: 'manual', schedule: [] },
}

test('the provider resumes a submitted membership update without modifying the live row', () => {
  const schedule = [{weekday: 4, start_time: '09:00', end_time: '10:00'}]
  const proposal = {
    name: 'Weekend pass', description: '', monthly_price: 110, photo_url: null, images: [],
    listing_details: { ...approved.listing_details, schedule },
  }
  const row = { ...approved, pending_content: proposal }
  const form = editMembership(row)
  assert.equal(form.name, proposal.name)
  assert.equal(form.description, '')
  assert.equal(form.photo_url, '')
  assert.deepEqual(form.images, [])
  assert.equal(form.monthly_price, 110)
  assert.equal(form.location_id, '27')
  assert.deepEqual(form.listing_details.schedule, schedule)
  const payload = membershipPayload(form, 'QAR', false)
  assert.equal(payload.is_draft, false)
  assert.equal(payload.name, proposal.name)
  assert.equal(payload.monthly_price, 110)
  assert.equal(Object.hasOwn(payload, 'pending_content'), false)
  form.listing_details.schedule[0].weekday = 5
  assert.equal(schedule[0].weekday, 4)
  assert.equal(row.name, 'Club pass')
  assert.equal(editMembership(row, false).name, 'Club pass')
})

test('only actual updates to approved listings resume in the editor', () => {
  for (const pending_content of [null, {}, [], '', undefined]) {
    assert.equal(pendingListingContent({ ...approved, pending_content }), null)
  }
  for (const state of [{is_draft:true}, {approval_status:'pending'}, {approval_status:'rejected'}]) {
    const row = { ...approved, ...state, pending_content:{name:'Unused'} }
    assert.equal(editMembership(row).name, approved.name)
  }
})

test('marketplace visibility stays distinct from a pending edit or first submission', () => {
  const row = { ...approved, pending_content: {name:'Proposed name'} }
  assert.equal(membershipMarketplaceStatus(row), 'Live')
  assert.equal(membershipMarketplaceStatus({...row, marketplace_live:false}), 'Not visible')
  assert.equal(membershipMarketplaceStatus({...row, approval_status:'pending', marketplace_live:false}), 'Awaiting review')
  assert.equal(membershipMarketplaceStatus({...row, show_on_marketplace:false}), 'Not selected')
  assert.equal(membershipMarketplaceStatus({...row, eligibility_status:'paused'}), 'Paused by Bookboll')
  assert.equal(membershipMarketplaceStatus({...row, is_draft:true}), 'Draft')
})

test('reopening a booking update respects removed photos and retains untouched fields', () => {
  const live = {name:'Court', description:'Original', photos:['/original.jpg'], photo_url:'/original.jpg'}
  const cleared = bookingEditorChanges({name:'New court', description:'', photos:[], photo_url:null})
  assert.deepEqual({...live,...cleared}, {name:'New court', description:'', photos:[], photo_url:''})
  assert.deepEqual(bookingEditorChanges({name:'Another name'}), {name:'Another name'})
  assert.deepEqual(bookingEditorChanges({photo_url:'/new.jpg'}), {photo_url:'/new.jpg', photos:['/new.jpg']})
})

test('existing published memberships offer Cancel and never save as drafts', () => {
  const editor = readFileSync(new URL('../src/components/MembershipListingEditor.vue', import.meta.url), 'utf8')
  assert.match(editor, /editingPublished = Boolean\(props.program.id && !props.program.is_draft\)/)
  assert.match(editor, /v-if="editingPublished"[^>]*@click="close">Cancel<\/button>\s*<button v-else[^>]*@click="save\(true\)"/)
  assert.match(editor, /if \(busy.value \|\| \(draft && editingPublished\)\) return/)
})
