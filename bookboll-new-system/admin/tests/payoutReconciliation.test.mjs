import test from 'node:test'
import assert from 'node:assert/strict'
import { payoutLines, payoutStatus } from '../src/lib/payoutCheck.js'

const holds = { credit_minor: 3700, company_held_minor: 100, provider_held_minor: 200, debit_minor: 1000 }
test('decision holds divide protected credit while other pending refunds are additional', () => {
  const lines = payoutLines({...holds, bank_minor:5500, awaiting_decision_minor:1200, card_requested_minor:500,
    pending_refund_minor:500, remaining_minor:0})
  assert.deepEqual(lines.map(([,value])=>value),[5500,-2000,-1200,-500,-500,-100,-200,-1000,0])
  assert.equal(lines.reduce((total,[,value])=>total+value,0),0)
})
test('an unchecked bank balance cannot imply payout coverage', () => {
  assert.equal(payoutStatus(holds), 'Bank check needed')
  assert.equal(payoutStatus(holds, false, true), 'Bank balance unavailable')
  assert.equal(payoutStatus(holds, true), 'Verify bank funds manually')
  assert.equal(payoutLines(holds).some(([name]) => name.includes('Free')), false)
})
test('the review shows the entire debit once, preserving zero remaining cash', () => {
  const checked = { ...holds, bank_minor: 5000, remaining_minor: 0 }
  assert.deepEqual(payoutLines(checked).map(([, value]) => value), [5000,-3700,-100,-200,-1000,0])
  assert.equal(payoutStatus(checked), 'Payout covered at review')
  assert.equal(payoutStatus({...checked, debit_minor:0, max_debit_minor:0}), 'No funds available for payout')
  assert.equal(payoutStatus({...checked, blocked_reason:'Refund mismatch'}), 'Payout on hold')
})
