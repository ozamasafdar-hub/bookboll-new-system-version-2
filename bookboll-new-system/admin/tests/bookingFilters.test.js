import test from 'node:test'
import assert from 'node:assert/strict'
import { appliedRules, bookingRanges, filterKind, newRule, operators, paymentTone, readRules, ruleError } from '../src/lib/bookingFilters.js'
import { reportFilters } from '../src/lib/reportExport.js'

test('booking day and record day can be independently bounded, combined, and cleared', () => {
  assert.deepEqual(bookingRanges('2026-11-28','','','2026-11-15','booking'), ['2026-11-28','','','2026-11-15'])
  assert.deepEqual(bookingRanges('','','','','booking'), ['','','',''])
  assert.deepEqual(bookingRanges('2026-11-10','2026-11-20','2026-11-14','2026-11-21','created'), ['','','2026-11-14','2026-11-20'])
  assert.deepEqual(bookingRanges('','2026-11-20','','','created'), ['','','','2026-11-20'])
})

test('report comparisons preserve zeroes and the filtered export carries both ranges and all rules', () => {
  const rules = [newRule('payer'),{field:'refund',op:'min',value:0},{...newRule('reference'),value:' BK_12 '},{field:'total',op:'max',value:'25.50'}]
  const saved = appliedRules(rules)
  assert.equal(saved.length, 3)
  assert.equal(saved[0].value, '0')
  assert.equal(saved[1].value, 'BK_12')
  const filters = {field_filters:JSON.stringify(saved), date_from:'2026-12-23',created_to:'2026-12-17'}
  assert.deepEqual(reportFilters({...filters, per_page:10, page:2, with_activity:1}), filters)
  assert.deepEqual(readRules(filters.field_filters), saved)
  assert.equal(readRules('invalid'), null)
  assert.equal(readRules('[{"field":"payer","op":"contains","value":"2"}]'), null)
})

test('ID, date, time, text and money filters offer applicable operators', () => {
  assert.deepEqual(Object.keys(operators('treasury_entries')), ['eq'])
  assert.equal(newRule('extras').op,'contains')
  assert.equal(filterKind('created_time'),'time')
  assert.equal(filterKind('created_date'),'date')
  assert.equal(operators('extras_total').min,'At least')
  assert.ok(ruleError([{...newRule('payments'),value:'1.2'}]))
  assert.ok(ruleError([{...newRule('id'),value:'0'}]))
  assert.equal(ruleError([{...newRule('payer'),value:'1000'}]),'')
})

test('payment tag tone distinguishes refunds, partial receipts and outstanding amounts', () => {
  assert.equal(paymentTone('Refunded / adjusted'),'refund')
  assert.equal(paymentTone('Paid'),'paid')
  assert.equal(paymentTone('Deposit paid'),'partial')
  assert.equal(paymentTone('Unpaid'),'pending')
  assert.equal(paymentTone('Cancelled'),'cancelled')
  assert.equal(paymentTone('Skipped'),'neutral')
})
