import test from 'node:test'
import assert from 'node:assert/strict'
import { billingDate, membershipPriceUnit, paymentSchedule } from '../src/lib/membershipBilling.js'
import { membershipAudience, audienceFilterOptions } from '../src/lib/membershipCategories.js'

const plan = { interval:'monthly', currency:'QAR', regular_amount:100, first_amount:80, offer_cycles:3, commitment_months:3, minimum_total:240 }
function schedule(quote, trial = false) {
  return Object.fromEntries(paymentSchedule(quote, trial).map(({label, value}) => [label, value.replaceAll('\u00a0',' ')]))
}

test('finite offers show both instalment amounts and the minimum paid term', () => {
  const labels = schedule(plan)
  assert.equal(labels['Payments 1–3'], 'QAR 80.00 per month')
  assert.equal(labels['Payment 4 onwards'], 'QAR 100.00 per month')
  assert.equal(labels['Minimum paid term'], '3 months · QAR 240.00 minimum')
})

test('a saved-card trial shows the actual charge date and an expiring trial requires a later choice', () => {
  const quote = {...plan, trial_days:7, first_charge_on:'2027-01-07'}
  assert.equal(schedule({...quote, trial_policy:'auto_charge'}, true)['First charge'], 'QAR 80.00 on ' + billingDate('2027-01-07'))
  const manual = schedule({...quote, trial_policy:'expires'}, true)
  assert.equal(manual['Free trial'], '7 days')
  assert.equal(manual['First charge'], undefined)
  assert.match(manual['After the trial'], /Access ends/)
})

test('new groups and historical age-unspecified audiences remain independently filterable', () => {
  const records = [{audience_group:'adults_female'}, {audience_group:'female'}, {audience:'kids', gender:'women'}, {audience:'everyone'}]
  assert.deepEqual(records.map(membershipAudience), ['adults_female','legacy_women','kids_female','everyone'])
  const options = audienceFilterOptions(records)
  assert.ok(options.some(o => o.key === 'legacy_women'))
  assert.ok(!options.some(o => o.key === 'legacy_men'))
})


test('four included visits are priced once for the whole pack', () => {
  assert.equal(membershipPriceUnit('session', 4), 'for 4 sessions')
  assert.equal(membershipPriceUnit('monthly', 4), '/month')
  assert.equal(schedule({...plan, interval:'session', regular_amount:120, first_amount:120, offer_cycles:null, commitment_months:0, session_count:4})['One-time pack price'], 'QAR 120.00 for 4 sessions')
})


test('fixed packages show the agreed total and expiry for both payment choices', () => {
  const fixed = { currency:'QAR', package_months:3, first_amount:80, package_total:240, package_ends_on:'2027-03-03', payment_option:'monthly' }
  assert.equal(schedule(fixed)['Payment schedule'], '3 monthly payments of QAR 80.00')
  assert.equal(schedule(fixed)['Full-term total'], 'QAR 240.00')
  assert.equal(schedule(fixed)['Package ends'], billingDate(fixed.package_ends_on))
  const upfront = schedule({...fixed, payment_option:'upfront', first_amount:225, package_total:225})
  assert.equal(upfront['Payment schedule'], 'One payment for the full 3-month package')
  assert.equal(upfront['Recurring price'], undefined)
})
