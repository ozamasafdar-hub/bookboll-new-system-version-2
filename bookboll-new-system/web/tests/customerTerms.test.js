import test from 'node:test'
import assert from 'node:assert/strict'
import { eventMarketplacePath, formatServiceMoney, leaveEventMessage, membershipCancellation } from '../src/lib/customerTerms.js'
import { mapCustomerBooking } from '../src/lib/customerBookingPresentation.js'

test('provider event links retain invitations and drop the site preview parameters', () => {
  assert.equal(eventMarketplacePath({ path:'/games/abc-12', query:{ bid:'9', preview:'1', b:'demo' }, hash:'#player=sample' }), '/games/abc-12#player=sample')
  assert.equal(eventMarketplacePath({ path:'/ar/games/abc-12', query:{ invite:'join', chat:'1', returnTo:'/test' } }), '/ar/games/abc-12?invite=join&chat=1')
  for (const path of ['/listings/12','/programs/sample','/games/../account','//example.org']) assert.equal(eventMarketplacePath({path}), '')
})

test('payment currency and individual deadlines survive the account mapping', () => {
  const booked = mapCustomerBooking({ cancellation_terms: 'Cancel by 2 Jan', payments: [{ status: 'paid', method: 'online', currency: 'CAD' }] })
  assert.equal(booked.currency,'CAD')
  assert.equal(booked.cancellationTerms,'Cancel by 2 Jan')
  assert.equal(mapCustomerBooking({ currency:'QAR',commission_currency:'AUD' }).currency,'QAR')
  assert.equal(formatServiceMoney(5, ''),'Amount unavailable')
  for (const [currency, digits] of [['JPY',0],['QAR',2],['KWD',3]]) {
    const formatted = new Intl.NumberFormat(undefined, { style:'currency',currency,currencyDisplay:'code',minimumFractionDigits:digits }).format(2.005)
    assert.equal(formatServiceMoney(2.005,currency),formatted)
  }
})

test('event cancellation uses the recorded payment and includes the exact cutoff', () => {
  const now = Date.parse('2027-02-01T17:00:00Z')
  const paid = { payment_status:'paid', paid_mode:'full_online',credit_deadline:'2027-02-01T20:00:00+03:00', leaving_terms:'Leave by 20:00 (Asia/Qatar).' }
  assert.match(leaveEventMessage(paid,'deposit',now),/Asia\/Qatar/)
  assert.match(leaveEventMessage(paid,'deposit',now+1),/deadline has passed/)
  assert.match(leaveEventMessage({...paid,paid_mode:'deposit'},'full_online',now),/lose your deposit/)
  assert.doesNotMatch(leaveEventMessage({},'deposit'),/refund|deposit/)
})

test('membership terms distinguish free trials, commitments, instalments and paid access', () => {
  assert.match(membershipCancellation({trial:true,status:'active'}),/won’t be charged/)
  assert.match(membershipCancellation({billing_mode:'automatic',commitment_ends_on:'2028-01-01'}),/2028/)
  assert.match(membershipCancellation({payment_option:'monthly',package_cancel:'term_end'}),/remain due/)
  assert.match(membershipCancellation({payment_option:'monthly',package_cancel:'period_end',package_months:3}),/Future instalments stop/)
  assert.match(membershipCancellation({cancel_mode:'period_end',status:'active'}),/end of your paid period/)
  assert.match(membershipCancellation({cancel_mode:'immediate'}),/immediately/)
})
