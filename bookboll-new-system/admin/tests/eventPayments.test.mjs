import assert from 'node:assert/strict'
import test from 'node:test'
import { eventFinancialTotals, eventMoney, eventPaymentTerms } from '../src/lib/eventPayments.js'
import { eventActivity, filtersForActivity } from '../src/lib/programActivity.js'

test('legacy events retain their terms and are never reclassified from their price', () => {
  assert.equal(eventPaymentTerms({price_per_person:100,payment_mode:'full_online'}).mode,'legacy')
  const current={payment_model_version:2,payment_mode:'deposit',currency:'QAR',payment_policy:{spotPrice:100,onlineDue:30,arrivalDue:70,platformFee:30,hostCredit:0,eventFeeRate:30}}
  assert.deepEqual(eventPaymentTerms(current),{mode:'deposit',label:'Deposit + on arrival',rate:30,currency:'QAR',price:100,online:30,arrival:70,platform:30,credit:0,minimum:0})
})

test('financial totals preserve currencies and count a receipt summary once', () => {
  const event={id:1,payment_totals:[{currency:'QAR',online_collected_minor:10000,online_refunded_minor:1000,online_net_minor:9000,platform_fee_minor:1800,host_credit_minor:7200,paid_spots:1,refunded_spots:1}]}
  const other={id:2,payment_totals:[{currency:'AUD',online_collected_minor:3000,online_net_minor:3000,platform_fee_minor:3000,arrival_due_minor:7000,paid_spots:1}]}
  const totals=eventFinancialTotals([event,event,other])
  assert.equal(totals.length,2)
  assert.deepEqual(totals.map(r=>[r.currency,r.online_net_minor,r.platform_fee_minor,r.host_credit_minor,r.arrival_due_minor]),[['AUD',3000,3000,0,7000],['QAR',9000,1800,7200,0]])
})

test('payment option and event date filters apply to the same financial rows', () => {
  const events=[
    {id:1,payment_model_version:2,payment_mode:'full_online',game_date:'2027-01-01',status:'open',payment_totals:[{currency:'QAR',online_net_minor:10000}]},
    {id:2,payment_model_version:2,payment_mode:'deposit',game_date:'2027-01-02',status:'cancelled',payment_totals:[{currency:'QAR',online_refunded_minor:3000}]},
    {id:3,game_date:'2027-01-02',status:'open'},
  ]
  const filtered=eventActivity({venues:[],events},{...filtersForActivity(),paymentMode:'deposit'})
  assert.deepEqual(filtered.rows.map(r=>r.id),[2])
  assert.equal(filtered.financials[0].online_refunded_minor,3000)
  assert.equal(filtered.legacyCount,0)
  assert.equal(eventActivity({venues:[],events},{...filtersForActivity(),paymentMode:'legacy'}).legacyCount,1)
  assert.equal(eventActivity({venues:[],events},{...filtersForActivity(),from:'2027-01-03'}).financials.length,0)
})

test('minor unit formatting supports currencies with zero and three decimals', () => {
  assert.match(eventMoney(1235,'BHD',true),/1\.235/)
  assert.match(eventMoney(1000,'JPY',true),/1,000/)
})
