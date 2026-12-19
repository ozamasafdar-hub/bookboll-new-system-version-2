import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

// Exercise the template model without a browser/network transport.
const source = readFileSync(new URL('../src/lib/notificationTemplates.js', import.meta.url), 'utf8')
  .replace("import { apiFetch } from './api.js'", 'const apiFetch = async () => ({success:false})')
const templates = await import(`data:text/javascript;base64,${Buffer.from(source).toString('base64')}`)
test('saved subscription automation cannot reappear in the manual membership model', () => {
  const settings = templates.currentNotificationSettings({ ...templates.builtinSettings(), events: {
    booking_confirmation:{client:{email:{on:true,body:'Keep my custom booking message'}}},
    membership_payment:{client:{email:{on:true,body:'Charge card automatically'}}},
    trial_ending:{client:{email:{on:true}}},
    membership_winback:{client:{email:{on:true}}},
  }})
  assert.deepEqual(Object.keys(settings.events), ['booking_confirmation'])
  assert.equal(settings.events.booking_confirmation.client.email.body,'Keep my custom booking message')
  assert.ok(templates.NOTIFICATION_EVENTS.every(e => !e.key.startsWith('membership_') && e.key !== 'trial_ending'))
})

test('reviews are fail-closed for saved overrides, builtins and editor variables', () => {
  const old = templates.builtinSettings(true)
  assert.ok(old.events.review_request)
  const active = templates.currentNotificationSettings(old)
  assert.equal(active.events.review_request, undefined)
  assert.equal(templates.builtinSettings().events.review_request, undefined)
  assert.equal(templates.notificationEvents(active).length, 5)
  assert.doesNotMatch(JSON.stringify(templates.templateVars(active)), /review_link/)
  assert.equal(templates.currentNotificationSettings(old, 'false').events.review_request, undefined)
  assert.ok(templates.currentNotificationSettings(old, true).events.review_request)
  assert.ok(templates.templateVars(old).some(g => g.vars.some(v => v.code === '[review_link]')))
})

test('a stale review request never dispatches or logs delivery alongside a valid reminder', async () => {
  const runner = readFileSync(new URL('../src/customer/notificationSweep.js', import.meta.url), 'utf8')
    .replace(/^import .*$/gm, '')
    .replace('export async function', 'async function')
  const sent = [], logged = []
  const sweep = new Function('apiFetch', 'loadProviderNotificationSettings', 'notifyBookingReminder',
    'notifyReviewRequest', runner + '\nreturn runNotificationSweep')(
    async (url, opts) => {
      if (url.endsWith('/sent')) return logged.push(opts.body.event_key)
      return { success: true, data: { bookings: ['review_request','booking_reminder','unknown'].map(event_key => ({event_key})) } }
    },
    async () => ({settings: templates.builtinSettings()}),
    () => sent.push('booking_reminder'), () => sent.push('review_request')
  )
  await sweep(1)
  assert.deepEqual(sent, ['booking_reminder'])
  assert.deepEqual(logged, sent)
})
