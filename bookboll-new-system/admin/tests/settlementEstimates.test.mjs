import test from 'node:test'
import assert from 'node:assert/strict'
import { earningsQuote, entryQuote, equivalentLabel, netEquivalent, originalEntryFee, paymentQuote } from '../src/lib/settlementEstimates.js'

const cost = {status: 'confirmed', balance_transaction_id: 'txn_test', settlement_currency: 'AUD', currency: 'QAR',
  charge_amount_minor: 8000, settlement_amount_minor: 3316, amount_minor: 511, settlement_fee_minor: 212}
const entry = {kind: 'payment', original_minor_factor: 100, gross_minor: 3316, amount_minor: 2772,
  platform_minor: -332, processing_minor: -212, metadata: {original_currency: 'QAR', original_amount_minor: 8000, original_fee_minor: 800},
  payment: {currency: 'QAR', processing_cost: cost}}
const label = (...args) => equivalentLabel(...args).replace(/\s/g, ' ')

test('distinguishes recorded checkout amounts from net proceeds and allocated Stripe costs', () => {
  const q = entryQuote(entry, 'AUD')
  assert.equal(label(3316, q, 8000), 'QAR 80.00')
  assert.equal(label(2772, q, null, netEquivalent(entry)), '≈ QAR 66.89')
  assert.equal(label(-212, q, null, -511), '≈ -QAR 5.11')
  assert.equal(label(-100, q), '≈ -QAR 2.41')
  assert.equal(label(0, q), '≈ QAR 0.00')
  assert.equal(label(null, q), '')
})

test('uses the allocation pair when a shared checkout hides full-charge amounts', () => {
  const q = paymentQuote({...cost, charge_amount_minor: undefined, settlement_amount_minor: undefined,
    payment_amount_minor: 1000, settlement_payment_minor: 400}, 'QAR', 100)
  assert.equal(label(25, q), '≈ QAR 0.63')
  assert.equal(label(-25, q), '≈ -QAR 0.63')
})

test('uses the combined checkout conversion for grouped wallet net amounts', () => {
  const grouped = {...entry, gross_minor: 5326, amount_minor: 4470,
    statement_conversion: {currency: 'CAD', factor: 100, originalMinor: 5000, audMinor: 5326}}
  const q = entryQuote(grouped, 'AUD')
  assert.equal(netEquivalent(grouped), null)
  assert.equal(label(grouped.gross_minor, q, q.originalMinor), 'CAD 50.00')
  assert.equal(label(grouped.amount_minor, q, null, netEquivalent(grouped)), '≈ CAD 41.96')
  assert.equal(entryQuote({...grouped, statement_conversion: {...q, currency: 'AUD'}}, 'AUD'), null)
})

test('uses each record’s currency and precision, including offline fees and reversals', () => {
  for (const [currency, factor, amount, expected] of [['JPY', 1, 715, 'JPY 715'], ['KWD', 1000, 127, 'KWD 0.127']]) {
    const fee = {kind: 'offline_fee', amount_minor: -50, original_minor_factor: factor,
      metadata: {original_currency: currency, original_amount_minor: amount, amount_minor: 50}}
    const q = entryQuote(fee, 'AUD')
    assert.equal(label(-50, q, originalEntryFee(fee)), '-' + expected)
    const reversed = {...fee, amount_minor: 50}
    assert.equal(label(50, q, originalEntryFee(reversed)), expected)
  }
})

test('never borrows a rate for a balance, AUD-only transfer, or unverified record', () => {
  for (const kind of ['payout', 'payout_return'])
    assert.equal(entryQuote({...entry, kind}, 'AUD'), null)
  assert.equal(entryQuote(entry, 'QAR'), null)
  assert.equal(paymentQuote({...cost, status: 'pending'}, 'QAR', 100), null)
  assert.equal(paymentQuote({...cost, currency: 'AUD'}, 'AUD', 100), null)
  assert.equal(earningsQuote({currency: 'AUD', amount_minor: 500}), null)
  assert.equal(label(100, earningsQuote({stripe_transaction: 'txn_test', currency: 'AUD', original_currency: 'JPY',
    original_factor: 1, original_minor: 500, gross_minor: 200})), '≈ JPY 250')
})
