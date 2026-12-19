import { test } from 'node:test'
import assert from 'node:assert/strict'
import { reportFields, matchingGroups } from '../src/lib/reportExport.js'

test('payment preferences cannot bring back restricted wallet columns or duplicate totals',()=>{
  const groups = {Payment:{reference:'Payment reference'},Amounts:{amount:'Payment amount'}}
  assert.deepEqual(reportFields(groups,[],JSON.stringify(['treasury','amount','amount','reference'])),['reference','amount'])
  assert.deepEqual(reportFields({Refunds:{portion:'Refund portion'}},['portion'],'["net","treasury"]'),['portion'])
})

test('find membership fields by localized name or group without selecting unrelated records',()=>{
  const groups = {Billing:{paid:'Amount paid',balance:'Outstanding balance'},Membership:{member:'Member ID'}}
  assert.deepEqual(matchingGroups(groups,'المستحق',s=>s==='Outstanding balance'?'الرصيد المستحق':s)[0].fields,[['balance','Outstanding balance']])
  assert.equal(matchingGroups(groups,'billing')[0].fields.length,2)
})
