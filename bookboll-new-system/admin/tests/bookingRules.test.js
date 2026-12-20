import { test } from 'node:test'
import assert from 'node:assert/strict'
import { serviceRules, customerPreview, changesFor, validateRule } from '../src/lib/serviceRules.js'
import { canAccessPage } from '../src/lib/permissions.js'
import { searchFeatures } from '../src/lib/featureSearch.js'

const base = {
  booking_hold_minutes: 10, deposit_payment_timeout_minutes: 10, cancellation_hours: 48, payment_timeout_grace_minutes: 2,
  event_hold_minutes: 20, event_credit_hours: 48, event_join_notice: 'Check your spot.',
  membership_checkout_notice: 'Review the schedule.', trial_cancel_policy: 'Trial only.', noshow_policy: 'Call reception.',
}

test('booking previews use the selected window, channel and live notes without staff grace', () => {
  const sample = { ...base, cancellation_hours: 0, booking_hold_minutes: 1, deposit_payment_timeout_minutes: 3, payment_timeout_grace_minutes: 77 }
  const preview = option => customerPreview('bookings', sample, option).join(' ')
  assert.match(preview('online'), /held for 1 minute\./)
  assert.match(preview('online'), /by the scheduled start/)
  assert.match(preview('online'), /within 3 minutes/)
  assert.doesNotMatch(preview('online'), /77|grace|Trial only/)
  assert.doesNotMatch(preview('venue'), /within 3 minutes|My Wallet/)
  assert.match(preview('venue'), /Call reception/)
  assert.match(preview('deposit'), /non-refundable.*within 3 minutes/)
  assert.doesNotMatch(preview('deposit'), /for a refund|My Wallet|scheduled start/)
  sample.cancellation_hours = 1
  assert.match(preview('online'), /at least 1 hour before/)
})

test('membership examples keep paid notices separate from both trial outcomes', () => {
  for (const [key] of serviceRules.memberships.options) {
    const text = customerPreview('memberships',base,key).join(' ')
    const trial = key.endsWith('Trial')
    assert.equal(text.includes('Trial only.'),trial)
    assert.equal(text.includes('Review the schedule.'),!trial)
    assert.equal(text.includes('No card is required'),key === 'freeTrial')
    assert.equal(text.includes('will be charged'),key === 'autoTrial')
    assert.doesNotMatch(text,/48 hours|deposit|reception/)
  }
})

test('paid events use their own deadline and refund deposits on whole-event cancellation', () => {
  const event = option => customerPreview('events',{...base,cancellation_hours:12},option).join(' ')
  assert.match(event('full'), /at least 48 hours/)
  assert.doesNotMatch(event('full'), /12 hours/)
  assert.match(event('deposit'), /non-refundable.+including any deposit/)
  assert.match(event('deposit'), /Check your spot/)
  assert.doesNotMatch(event('private'), /refund|Check your spot/)
})

test('only changed editable keys in the current service are submitted', () => {
  const draft = { ...base, event_hold_minutes: 25, event_credit_hours: 1, membership_checkout_notice: '', cancellation_hours: 0 }
  for(const [section,key] of [['bookings','cancellation_hours'],['memberships','membership_checkout_notice'],['events','event_hold_minutes']]){
    const fields = serviceRules[section].fields
    assert.deepEqual(changesFor(fields,draft,base),[{key,value:String(draft[key])}])
    for (const f of fields) {
      assert.equal(validateRule(f,base[f.key]),'')
      if (f.limit) {
        assert.ok(validateRule(f,'x'.repeat(f.limit+1)))
        assert.ok(validateRule(f,'تنبيه'))
      } else {
        for(const invalid of [f.min-1,f.max+1,1.2,'',NaN]) assert.ok(validateRule(f,invalid))
      }
    }
  }
})

test('service rules are discoverable to providers and staff, without opening the policy publisher', () => {
  for (const role of ['provider_admin','platform_viewer','facility_admin']) {
    assert.equal(canAccessPage('/service-rules',role),true)
    assert.equal(canAccessPage('/platform-policies',role),false)
    assert.ok(searchFeatures('cancellation rules',{role}).some(item=>item.to==='/service-rules'))
  }
  assert.equal(canAccessPage('/service-rules','data_room'),false)
})
