import test from 'node:test'
import assert from 'node:assert/strict'
import {memberCountry,periodLabel} from '../src/lib/memberSuite.js'
test('membership phone defaults prefer venue country then browser region without changing a saved number',()=>{
  assert.equal(memberCountry('PK',['en-GB'],'Asia/Qatar'),'PK')
  assert.equal(memberCountry('', ['en-US'],'Asia/Qatar'),'QA')
  assert.equal(memberCountry('', ['en-GB'],'Unknown'),'GB')
  assert.equal(memberCountry('', ['en'],'Unknown'),'')
})
test('billing labels distinguish recurring fees and one-time fees',()=>{
  assert.equal(periodLabel('monthly'),'Every month');assert.equal(periodLabel('weekly'),'Every week');assert.equal(periodLabel('yearly'),'Every year');assert.equal(periodLabel('once'),'One-time')
})
