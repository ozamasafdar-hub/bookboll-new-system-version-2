import test from 'node:test'
import assert from 'node:assert/strict'
import { availablePackageOptions, billingDate, billingTime, completeTermQuote, hasCurrentAccess, membershipFormat, membershipPriceUnit, paymentSchedule, trialDisclosure } from '../src/lib/membershipBilling.js'
import { membershipAudience, audienceFilterOptions } from '../src/lib/membershipCategories.js'

const plan = { interval:'monthly', currency:'QAR', regular_amount:100, first_amount:80, offer_cycles:3, commitment_months:3, minimum_total:240 }
test('a first-payment promo shows the regular price for all later manual and automatic renewals',()=>{
  for (const automatic of [false,true]) {
    const rows=schedule({...plan,automatic,offer_cycles:1,promotion_snapshot:{first_payment_only:true}})
    assert.equal(rows['First payment'],'QAR 80.00 per month')
    assert.equal(rows['Payment 2 onwards'],'QAR 100.00 per month')
  }
})
const academy = { type:'course', access_type:'course_pass', promotion:'package', access_window:'fixed', term_starts_on:'2027-02-10', term_ends_on:'2027-05-20', currency:'QAR', package_payments:'both', package_months:3, package_total:240, first_amount:80, payment_option:'monthly', available_payment_options:['monthly','upfront'], installment_dates:['2027-01-31','2027-02-28','2027-03-31'] }
test('a dated academy keeps its format and signed instalments when billing ends months before access', () => {
  assert.equal(membershipFormat(academy),'Course or academy term')
  assert.deepEqual(availablePackageOptions(academy), ['monthly','upfront'])
  assert.ok(completeTermQuote(academy,'monthly'))
  assert.equal(schedule(academy)['Payment plan'],'3 monthly payments of QAR 80.00')
  assert.equal(schedule(academy)['Full-term total'],'QAR 240.00')
  assert.equal(schedule(academy)['Programme dates'],billingDate(academy.term_starts_on)+' – '+billingDate(academy.term_ends_on))
  assert.ok(hasCurrentAccess({...academy,status:'active',billing_complete:true,billing_mode:'automatic',auto_status:'canceled'}))
})
test('late customers see only options still available, and inconsistent signed dates cannot be accepted', () => {
  assert.deepEqual(availablePackageOptions({...academy,available_payment_options:['upfront']}), ['upfront'])
  assert.deepEqual(availablePackageOptions({...academy,package_payments:'monthly',available_payment_options:[]}), [])
  assert.equal(completeTermQuote({...academy,available_payment_options:['upfront']},'monthly'),false)
  for (const dates of [[], ['2027-01-31','2027-01-31','2027-03-31'], ['2027-01-31','2027-02-28','2027-05-21']]) {
    assert.equal(completeTermQuote({...academy,installment_dates:dates},'monthly'),false)
  }
  const upfront={...academy,payment_option:'upfront',first_amount:225,package_total:225,installment_dates:undefined}
  assert.ok(completeTermQuote(upfront,'upfront'))
  assert.equal(schedule(upfront)['Payment plan'],'One upfront payment')
  assert.equal(completeTermQuote(upfront,'monthly'), false)
})
function schedule(quote, trial = false) {
  return Object.fromEntries(paymentSchedule(quote, trial).map(({label, value}) => [label, value.replaceAll('\u00a0',' ')]))
}

test('a calendar-based membership always displays its exact dates and included visits', () => {
  const fixed={interval:'session',access_type:'session_pack',access_window:'fixed',term_starts_on:'2027-07-01',term_ends_on:'2027-07-31',session_count:4,first_amount:40,regular_amount:40,currency:'AUD'}
  const labels=schedule(fixed)
  assert.equal(labels['Programme dates'],billingDate(fixed.term_starts_on)+' – '+billingDate(fixed.term_ends_on))
  assert.equal(labels['Visits included'],'4')
  assert.equal(labels['Valid until'],undefined)
  assert.equal(labels['Last day if paid today'],undefined)
})

test('a one-time pass shows the inclusive last day, exact discount and no renewal schedule', () => {
  const quote = {interval:'term', currency:'QAR', regular_amount:120, first_amount:90, offer_percent:25,
    access_type:'time_pass', duration_count:2, duration_unit:'weeks', access_last_on_if_paid_today:'2027-01-04'}
  const rows = schedule(quote)
  assert.equal(rows['Access period'], '2 weeks from the day of payment')
  assert.equal(rows['Last day if paid today'], billingDate('2027-01-04'))
  assert.equal(rows.Offer, '25% off the regular price of QAR 120.00')
  assert.equal(rows['Recurring price'], undefined)
  assert.equal(schedule({...quote, access_type:'session_pack', duration_unit:null, session_count:5})['Valid until'], 'All included visits have been used')
  assert.equal(membershipFormat(quote), 'Prepaid time pass')
})

test('active access follows the purchased plan and lets an exhausted or expired pass be purchased again', () => {
  const pass={plan_id:null, access_type:'drop_in', billing_mode:'manual', billing_interval:'once', status:'active'}
  assert.equal(hasCurrentAccess(pass,null),true)
  assert.equal(hasCurrentAccess(pass,2),false)
  for(const status of ['expired','exhausted','cancelled']) assert.equal(hasCurrentAccess({...pass,status},null),false)
  assert.equal(hasCurrentAccess({...pass,access_type:null},null),false)
  assert.equal(hasCurrentAccess({...pass,access_type:null,payment_action:{kind:'renew'}},null),true)
})

test('finite offers show both instalment amounts and the minimum paid term', () => {
  const labels = schedule(plan)
  assert.equal(labels['Payments 1–3'], 'QAR 80.00 per month')
  assert.equal(labels['Payment 4 onwards'], 'QAR 100.00 per month')
  assert.equal(labels['Minimum paid term'], '3 months · QAR 240.00 minimum')
})

test('trial consent uses the venue deadline and explains what happens at expiry', () => {
  const quote = {start_trial:true, trial_days:7, trial_timing:'fixed', trial_ends_at:'2027-01-07T00:00:00+03:00', timezone:'Asia/Qatar',
    first_amount:80, regular_amount:80, interval:'monthly', currency:'QAR'}
  const saved = trialDisclosure({...quote, trial_policy:'auto_charge'})
  assert.equal(saved.end, billingTime('2027-01-06T21:00:00Z','Asia/Qatar'))
  assert.match(saved.end, /Asia\/Qatar/)
  assert.notEqual(saved.end,billingTime('2027-01-06T21:00:00Z','UTC'))
  assert.match(saved.consent.replaceAll('\u00a0',' '), /authorise QAR 80.00 per month.*unless I cancel/)
  assert.match(saved.cancellation, /My memberships.*pay nothing/)
  const manual=trialDisclosure({...quote, interval:'session',session_count:4,trial_policy:'expires'})
  assert.match(manual.outcome.replaceAll('\u00a0',' '), /access ends automatically.*QAR 80.00 for 4 sessions/)
  assert.match(manual.consent,/only pay if I choose a paid membership/)
  assert.equal(trialDisclosure({...quote, trial_ends_at:null, trial_policy:'expires'}),null)
})

test('a confirmation-timed trial never promises a fixed advance cutoff', () => {
  const quote = {start_trial:true, trial_policy:'auto_charge', trial_days:1, trial_end:'2027-01-07', trial_timing:'from_confirmation',
    timezone:'Asia/Qatar', currency:'QAR', first_amount:20, regular_amount:20, interval:'weekly'}
  const trial=trialDisclosure(quote)
  assert.equal(trial.end,'1 day after you confirm your card in Stripe')
  assert.equal(trial.estimated,billingDate('2027-01-07'))
  assert.match(trial.consent.replaceAll('\u00a0',' '),/QAR 20.00 per week/)
  assert.deepEqual(paymentSchedule(quote,true),[])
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
