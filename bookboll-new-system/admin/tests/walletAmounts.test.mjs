import test from 'node:test'
import assert from 'node:assert/strict'
import {walletAmountLabels, walletEntryQuote, walletEarningsQuote} from '../src/lib/walletAmounts.js'

const quote={currency:'QAR',factor:100,originalMinor:10000,audMinor:4000}
const labels=options=>JSON.parse(JSON.stringify(walletAmountLabels(options)).replace(/\\u00a0/g,' '))
const clean=value=>value.replace(/\s/g,' ')

test('checkout currency is primary and the actual wallet movement is secondary',()=>{
  const result=labels({minor:3600,quote,signed:true})
  assert.equal(clean(result.primary),'≈ +QAR 90.00')
  assert.equal(clean(result.secondary),'+AUD 36.00')
  assert.equal(clean(labels({minor:-400,quote,signed:true}).primary),'≈ -QAR 10.00')
})
test('recorded fees and allocated costs retain their own precision and signs',()=>{
  assert.equal(clean(labels({minor:-400,quote,recordedMinor:-999}).primary),'-QAR 9.99')
  assert.equal(clean(labels({minor:-100,quote,allocatedMinor:-251}).primary),'≈ -QAR 2.51')
  assert.equal(clean(labels({minor:500,quote:{...quote,currency:'JPY',factor:1},recordedMinor:1270}).primary),'JPY 1,270')
  assert.equal(clean(labels({minor:-500,quote:{...quote,currency:'KWD',factor:1000},recordedMinor:-1270}).primary),'-KWD 1.270')
})
test('AUD checkouts show an explicitly labelled wallet line without an estimate',()=>{
  const q=walletEntryQuote({kind:'payment',metadata:{original_currency:'AUD'}},'AUD')
  const result=labels({minor:8620,quote:q,signed:true})
  assert.equal(clean(result.primary),'+AUD 86.20')
  assert.equal(result.primary,result.secondary)
})
test('unavailable amounts are not represented as zero and non-checkout transfers stay wallet-only',()=>{
  assert.equal(labels({minor:null,quote}).primary,'—')
  assert.equal(labels({minor:1000}).secondary,'')
  assert.equal(walletEntryQuote({kind:'payout',metadata:{original_currency:'QAR'}},'AUD'),null)
  assert.equal(walletEntryQuote({kind:'payout_return',metadata:{original_currency:'AUD'}},'AUD'),null)
  assert.equal(clean(labels({minor:0,quote,recordedMinor:0}).primary),'QAR 0.00')
})
test('credit purchases never borrow the original funding receipt rate',()=>{
  const entry={kind:'credit_payment',metadata:{credit_use_id:1,original_currency:'AUD'},payment:{currency:'AUD'}}
  assert.equal(walletEntryQuote(entry,'AUD'),null)
  assert.equal(walletEarningsQuote({...entry,currency:'AUD',original_currency:'AUD'}),null)
  assert.deepEqual(walletEntryQuote({...entry,statement_conversion:quote},'AUD'),quote)
  assert.equal(clean(labels({minor:-3600,quote:walletEarningsQuote({...entry,statement_conversion:quote})}).primary),'≈ -QAR 90.00')
})
test('partial system fee recoveries use the saved full-fee ratio instead of the full original fee',()=>{
  const q=walletEarningsQuote({metadata:{original_currency:'QAR',original_amount_minor:1000,conversion:{amount_minor:400}}})
  assert.equal(clean(labels({minor:100,quote:q}).primary),'≈ QAR 2.50')
})
