import test from 'node:test'
import assert from 'node:assert/strict'
import { creditInfo, walletRows, walletFilters, movements, paymentRef, walletMoney } from '../src/lib/myWallet.js'

const refund = { id:1, source_type:'refund_credit', state:'available', currency:'QAR', amount_minor:10000, remaining_minor:10000, created_at:'2026-12-16' }
const host = { ...refund,id:2,source_type:'event_earnings',state:'pending' }

test('Automatic card refunds remain unavailable through processing, failure and retry', () => {
  const row = (state,status,remaining_minor=0) => creditInfo({ ...refund, state, decision_state:state, remaining_minor,
    bank_refunds:[{ status,amount_minor:10000 }] })
  const processing = row('card_processing','pending')
  assert.equal(processing.returning,10000)
  assert.equal(processing.available,false)
  const failed = row('card_failed','failed',10000)
  assert.equal(failed.available,false)
  assert.equal(failed.held,true)
  assert.equal(failed.label,'Card refund failed')
  const done = row('card_returned','succeeded')
  assert.equal(done.pending,false)
  assert.equal(done.returned,10000)
  assert.equal(done.available,false)
})

test('Wallet separates currencies and distinguishes pending host earnings from refunds', () => {
  const rows = walletRows([host,refund,{ ...refund, currency:'CAD' }],'QAR')
  assert.deepEqual(walletFilters(rows).map(([, ,items])=>items.map(r=>r.id)),[[2,1],[1],[1],[2],[2]])
  assert.equal(rows[0].info.available,false)
  assert.equal(rows[1].info.available,true)
})
test('Partial returns, spending and holds leave only the recorded remainder', () => {
  const entry = { ...refund,remaining_minor:3000,uses:[
    { state:'spent',amount_minor:3500 },{ state:'returned',amount_minor:700 },{ state:'reserved',amount_minor:500 }
  ],bank_refunds:[
    { status:'succeeded',amount_minor:2500 },{ status:'processing',amount_minor:500 },
    { status:'failed',amount_minor:500 },{ status:'canceled',amount_minor:500 }
  ] }
  const info = creditInfo(entry)
  assert.equal(info.returned,2500)
  assert.equal(info.returning,500)
  assert.equal(info.spent,3500)
  assert.equal(info.locked,500)
  assert.equal(info.returned+info.spent+info.locked+info.returning+entry.remaining_minor,entry.amount_minor)
  assert.equal(info.label,'Returning to card')
  assert.equal(info.available,true)
})
test('Exhausted credits distinguish card returns, spending and reversals', () => {
  const used = { ...refund,remaining_minor:0 }
  const spent = { ...used,uses:[{ state:'spent',amount_minor:10000 }] }
  assert.equal(creditInfo(spent).label,'Spent')
  assert.equal(creditInfo({ ...used,bank_refunds:[{status:'succeeded',amount_minor:10000}] }).label,'Returned to card')
  assert.equal(creditInfo({ ...used,state:'adjusted',reversed_minor:10000 }).label,'Reversed')
  assert.equal(creditInfo({ ...refund,state:'adjusted',reversed_minor:2000,remaining_minor:8000 }).label,'Adjusted')
  assert.equal(creditInfo({ ...used,uses:[{state:'refund_pending',amount_minor:10000}] }).label,'Returning to wallet')
})
test('Unresolved decisions are held, first in the list and never spendable', () => {
  for (const [decision_state,label] of [['awaiting_decision','Awaiting choice'],['card_requested','Card refund requested'],['needs_review','Under review']]) {
    const [first] = walletRows([host,{ ...refund,decision_state,created_at:'2026-01-01' }],'QAR')
    assert.equal(first.info.label,label)
    assert.equal(first.info.available,false)
    assert.equal(first.info.pending,true)
    assert.equal(first.info.held,true)
  }
  assert.equal(creditInfo({ ...refund,decision_state:'credit_accepted' }).available,true)
  assert.equal(creditInfo({ ...refund,state:'on_hold' }).available,false)
})
test('Card and wallet history show latest first without changing source records', () => {
  const entry = { ...refund,uses:[{id:3,state:'returned',created_at:'2026-01-01',booking_id:99}],
    bank_refunds:[{id:3,status:'failed',created_at:'2026-02-01'}] }
  const history = movements(entry)
  assert.deepEqual(history.map(m=>m.key),['card-3','use-3'])
  assert.equal(history[1].detail,'Booking #99')
  assert.equal(entry.uses[0].label,undefined)
})
test('Wallet formats the checkout currency and the original payment reference', () => {
  assert.equal(paymentRef(12),'PAY-000012')
  assert.match(walletMoney(2500,'QAR',100),/QAR.*25[.,]00/)
  assert.match(walletMoney(125,'JPY'),/JPY.*125/)
  assert.match(walletMoney(125,'KWD'),/KWD.*0[.,]125/)
})
