import test from 'node:test'
import assert from 'node:assert/strict'
import { payoutLines, payoutStatus } from '../src/lib/payoutCheck.js'

const holds = { credit_minor: 3700, company_held_minor: 100, provider_held_minor: 200, debit_minor: 1000 }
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
