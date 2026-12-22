import { test } from 'node:test'
import assert from 'node:assert/strict'
import { promoStatus, promoValue, redemptionTotals } from '../src/lib/promoDisplay.js'

test('enabled codes display their effective availability, including both boundary days', () => {
  const code = { status: 'active', valid_from: '2026-01-15', valid_to: '2026-01-17', usage_limit: 0, usage_count: 3 }
  assert.equal(promoStatus(code, '2026-01-14'), 'Scheduled')
  assert.equal(promoStatus(code, '2026-01-15'), 'Active')
  assert.equal(promoStatus(code, '2026-01-17'), 'Active')
  assert.equal(promoStatus(code, '2026-01-18'), 'Expired')
  assert.equal(promoStatus({ ...code, usage_limit: 3 }, '2026-01-17'), 'Fully used')
  assert.equal(promoStatus({ ...code, status: 'inactive' }, '2026-01-17'), 'Inactive')
})

test('voucher distinguishes percentage, fixed and legacy amounts', () => {
  assert.equal(promoValue({ discount_type: 'percentage', discount_value: '20.00', currency: 'AUD' }), '20%')
  assert.equal(promoValue({ discount_type: 'fixed', discount_value: '20.00', currency: 'AUD' }), 'AUD 20')
  assert.equal(promoValue({ discount_type: 'fixed', discount_value: 75 }), '75')
})

test('redemption totals keep currencies and unattributed legacy rows separate', () => {
  assert.deepEqual(redemptionTotals([
    { currency: 'QAR', discount_amount: '5', order_amount: '100.00' },
    { currency: 'AUD', discount_amount: '3', order_amount: '110.00' },
    { currency: 'qar', discount_amount: '8.50', order_amount: '30' },
    { currency: null, discount_amount: '10', order_amount: '60' },
  ]), [
    { currency: 'QAR', discounts: 13.5, orders: 130 },
    { currency: 'AUD', discounts: 3, orders: 110 },
    { currency: '', discounts: 10, orders: 60 },
  ])
})
