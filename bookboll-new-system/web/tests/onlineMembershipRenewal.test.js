import test, { after } from 'node:test'
import assert from 'node:assert/strict'
import { createSSRApp, h } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createServer } from 'vite'
import { cardSetupReturn, cardSetupResult } from '../src/lib/membershipCardSetup.js'

const server = await createServer({ server: { middlewareMode: true, hmr: false }, appType: 'custom' })
after(() => server.close())
const { default: OnlineMembershipCard } = await server.ssrLoadModule('/src/customer/components/OnlineMembershipCard.vue')

test('a fully paid dated term stays active through the programme end after Stripe finishes billing', async () => {
  const html=await card({access_type:'course_pass',access_window:'fixed',payment_option:'monthly',billing_mode:'automatic',
    auto_status:'canceled',billing_complete:true,package_months:2,package_total:160,first_amount:80,currency:'QAR',
    installment_dates:['2027-02-01','2027-03-01'],term_starts_on:'2027-02-10',term_ends_on:'2027-05-31',next_due_on:'2027-04-01'})
  assert.match(html,/Active/);assert.match(html,/All instalments have been paid/);assert.match(html,/QAR 160.00/)
  assert.match(html,/2027-03-01/);assert.match(html,/does not renew/)
  assert.doesNotMatch(html,/Next automatic payment|Paid once|Stop future instalments|>Ended</)
})

test('an upfront camp and a flexibly cancelled academy show the access and payments of that option', async () => {
  const term={access_type:'camp_pass',access_window:'fixed',term_starts_on:'2027-03-01',term_ends_on:'2027-05-31',package_months:2,currency:'QAR'}
  const upfront=await card({...term,payment_option:'upfront',first_amount:140,package_total:140})
  assert.match(upfront,/Paid upfront/);assert.match(upfront,/QAR 140.00/);assert.doesNotMatch(upfront,/Stop future instalments|Agreed payment dates|monthly payments/)
  const stopped=await card({...term,payment_option:'monthly',billing_mode:'automatic',auto_status:'active',package_cancel:'period_end',
    cancel_scheduled_for:'2027-03-31',next_due_on:'2027-04-01',installment_dates:['2027-03-01','2027-04-01'],first_amount:80,package_total:160})
  assert.match(stopped,/Cancellation scheduled/);assert.match(stopped,/Cancellation takes effect on/);assert.doesNotMatch(stopped,/Next automatic payment|Stop future instalments/)
})

test('membership directions are available only for a current or upcoming pass with a public venue pin', async () => {
  const directions_url = 'https://www.google.com/maps/search/?api=1&query=25.28,51.53'
  for (const status of ['active', 'upcoming', 'paused']) {
    const html = await card({ directions_url, status })
    assert.match(html, /Get directions/)
    assert.match(html, /query=25\.28,51\.53/)
    assert.match(html, /rel="noopener noreferrer"/)
  }
  for (const overrides of [{}, { directions_url, status:'expired' }, { directions_url, listing_visible:false }, { directions_url:'https://example.invalid' }]) {
    assert.doesNotMatch(await card(overrides), /Get directions/)
  }
})

async function card(overrides) {
  const membership = { id: 8, title: 'Tennis academy', program: 'tennis', status: 'active', ...overrides }
  const app = createSSRApp(OnlineMembershipCard, { membership })
  app.component('RouterLink', { props: ['to'], setup(props, { slots }) { return () => h('a', { href: props.to.path }, slots.default()) } })
  return (await renderToString(app)).replaceAll('\u00a0', ' ')
}

test('due instalments show the amount still owed and the period being purchased', async () => {
  const html = await card({ payment_action: { kind: 'renew', amount: 22.5, currency: 'QAR', due_on: '2026-12-02', charge_id: 12, period_start:'2026-12-02', period_end:'2026-12-08' } })
  assert.match(html, /Payment due/)
  assert.match(html, /Pay QAR 22.50/)
  assert.match(html, /Billing period/)
  assert.match(html, /datetime="2026-12-02"/)
})

test('an expired trial offers an intentional paid signup without an automatic charge', async () => {
  const html = await card({ trial:true, status:'expired', ends_on:'2026-12-01', payment_action:{kind:'convert_trial'} })
  assert.match(html, /Trial ended/)
  assert.match(html, /No payment was taken/)
  assert.match(html, /Choose a paid plan/)
  assert.ok(html.includes('href="/programs/tennis"'))
  assert.doesNotMatch(html, /Cancel membership|Pay QAR/)
})

test('a paid-up member sees the next amount and date; a closed trial offers no conversion', async () => {
  const paid = await card({ next_due_on:'2026-12-10', next_amount:50, currency:'QAR', payment_action:null })
  assert.match(paid,/Next payment/)
  assert.match(paid,/QAR 50.00/)
  assert.match(paid,/datetime="2026-12-10"/)
  assert.doesNotMatch(paid,/Pay QAR|Payment due/)
  const end = await card({ trial:true, status:'converted', payment_action:null, listing_visible:false })
  assert.match(end,/Converted to paid/)
  assert.doesNotMatch(end,/Choose a paid plan|Cancel membership|View plan/)
})


test('a saved-card trial identifies the first automatic charge and offers cancellation', async () => {
  const html = await card({ billing_mode:'automatic', auto_status:'trialing', trial:true, next_amount:80, currency:'QAR', trial_ends_on:'2027-01-05' })
  assert.match(html, /first automatic payment/)
  assert.match(html, /QAR 80.00/)
  assert.match(html, /datetime="2027-01-05"/)
  assert.match(html, /Cancel free trial/)
  assert.doesNotMatch(html, /Choose a paid plan/)
})

test('a failed renewal links to its Stripe invoice and a scheduled cancellation shows the effective date', async () => {
  const overdue = { billing_mode:'automatic', auto_status:'past_due', status:'paused', payment_action:{kind:'resolve_invoice',amount:80,currency:'QAR',url:'https://invoice.stripe.com/i/test'} }
  const html = await card(overdue)
  assert.match(html, /href="https:\/\/invoice.stripe.com\/i\/test"/)
  assert.match(html, /QAR 80.00 is due/)
  assert.match(html, /Pay this invoice in Stripe to restore membership access/)
  assert.match(html, /Pay overdue invoice/)
  assert.doesNotMatch(await card({...overdue, payment_action:{...overdue.payment_action, url:'https://example.org'}}), /Pay overdue invoice/)
  const scheduled = await card({ billing_mode:'automatic', auto_status:'active', cancel_scheduled_for:'2027-04-05' })
  assert.match(scheduled, /Cancellation takes effect/)
  assert.doesNotMatch(scheduled, /Cancel membership/)
})

test('saved-card setup is offered only when the membership allows future automatic charges', async () => {
  const term = {billing_mode:'automatic',payment_option:'monthly',can_change_payment_card:true}
  assert.match(await card(term), /Change card for future instalments/)
  assert.match(await card({...term,payment_option:null}), /Change card for renewals/)
  assert.doesNotMatch(await card({...term,can_change_payment_card:false}), /Change card for/)
  const overdue = await card({...term,status:'paused',auto_status:'past_due',payment_action:{kind:'resolve_invoice',amount:80,currency:'QAR',url:'https://invoice.stripe.com/i/test'}})
  assert.match(overdue,/Pay overdue invoice/)
  assert.match(overdue,/Change card for future instalments/)
})

test('a card return checks the authenticated member and request rather than trusting query success', () => {
  const request = 'a27301d4-a043-49eb-9133-0c81a9b6d525'
  assert.deepEqual(cardSetupReturn({card_setup:request,member:'45',success:'1'}),{member:'45',requestId:request,cancelled:false})
  assert.equal(cardSetupReturn({member:'45',card_setup:'https://example.org'}),null)
  assert.equal(cardSetupReturn({member:['45'],card_setup:request}),null)
  assert.equal(cardSetupReturn({member:'45',card_setup:request,card_setup_cancelled:'1'}).cancelled,true)
  assert.match(cardSetupResult({status:'applied',card_last4:'4444'}).message,/updated.*4444/)
  for (const status of ['open','superseded','ended','expired','cancelled','unexpected']) {
    assert.doesNotMatch(cardSetupResult({status}).message,/been updated/)
  }
  assert.equal(cardSetupResult({status:'open'}).retry,true)
})


test('fixed packages stop at their end date and only show a cancellation the plan offers', async () => {
  const shared = {package_months:3,package_ends_on:'2027-03-03',status:'active',currency:'QAR'}
  const prepaid=await card({...shared,payment_option:'upfront',billing_mode:'manual',can_cancel:false})
  assert.match(prepaid,/Paid upfront/);assert.match(prepaid,/ends automatically/);assert.doesNotMatch(prepaid,/Cancel membership|Next payment/)
  const monthly=await card({...shared,payment_option:'monthly',billing_mode:'automatic',auto_status:'active',package_cancel:'term_end',can_cancel:false})
  assert.match(monthly,/full package term/);assert.doesNotMatch(monthly,/Cancel membership/)
  const flexible=await card({...shared,payment_option:'monthly',billing_mode:'automatic',auto_status:'active',package_cancel:'period_end',can_cancel:true})
  assert.match(flexible,/Cancel membership/)
})


test('an unpaid first package invoice can be resumed before any access is purchased', async () => {
  const pending=await card({ package_months:3, payment_option:'monthly', billing_mode:'automatic', auto_status:'incomplete', can_cancel:false,
    payment_action:{kind:'resolve_invoice',url:'https://invoice.stripe.com/test',amount:80,currency:'QAR'} })
  assert.match(pending,/First payment due/);assert.match(pending,/Pay QAR 80.00 to start your package/)
  assert.match(pending,/Pay first instalment in Stripe/);assert.doesNotMatch(pending,/Cancel membership/)
})

test('a single visit shows the balance, repurchase option and public visibility of the listing', async () => {
  const dropIn = { access_type:'drop_in', session_count:1, sessions_remaining:1, can_cancel:false }
  const active = await card(dropIn)
  assert.match(active,/1 of 1 visit remaining/)
  assert.match(active,/Single visit · Paid once/)
  assert.doesNotMatch(active,/Buy another visit|End pass early|Next payment/)
  const used = {...dropIn,status:'exhausted',sessions_remaining:0,can_repurchase:true}
  assert.match(await card(used),/Buy another visit/)
  assert.match(await card(used),/All visits used/)
  assert.doesNotMatch(await card({...used,listing_visible:false}),/Buy another visit|View plan/)
})

test('My memberships uses the confirmed trial cutoff in the venue timezone', async () => {
  const trial={trial:true, trial_ends_at:'2027-01-07T11:25:00+03:00', timezone:'Asia/Qatar', billing_interval:'monthly', currency:'QAR'}
  const automatic=await card({...trial, billing_mode:'automatic', auto_status:'trialing', next_amount:80})
  assert.match(automatic,/Asia\/Qatar/)
  assert.match(automatic,/per month/)
  assert.match(automatic,/11:25/)
  assert.match(automatic,/Cancel before your trial ends and you will pay nothing/)
  const cardless=await card({...trial, trial_policy:'expires', billing_mode:'manual'})
  assert.match(cardless,/Your free access ends on/)
  assert.match(cardless,/cancel this trial in My memberships without charge/)
})
