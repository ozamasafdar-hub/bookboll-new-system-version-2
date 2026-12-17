import {test} from 'node:test'
import assert from 'node:assert/strict'
import {movement, effect, poolQuote, poolExchange, traceAmounts, refundTitle, refundReason} from '../src/lib/walletMovements.js'
import {walletAmountLabels,walletEarningsQuote} from '../src/lib/walletAmounts.js'

test('refund labels distinguish customer payouts from disputes, holds and fee costs',()=>{
  const row={type:'receipt',refund_status:'Fully refunded',amount_minor:-54,bookboll_processing_minor:54,fee_payer:'bookboll'}
  for(const product of ['Booking','Membership','Event']){
    assert.equal(refundTitle({...row,product}),product+' refunded')
    assert.equal(movement({...row,product},'company')[0],'refund')
  }
  assert.match(refundReason(row),/Only the Stripe/)
  assert.match(refundReason({...row,fee_payer:'provider',stripe_fee_minor:54}),/provider/)
  assert.match(refundReason({...row,refund_status:'Refund pending'}),/being processed/)
  assert.equal(refundTitle({...row,product:'Booking',refund_status:'Partially refunded'}),'Booking partially refunded')
  assert.equal(refundTitle({description:'Dispute fee'}),'Dispute fee')
})

test('incomplete historical conversions show the recorded wallet amount alone',()=>{
  assert.equal(walletEarningsQuote({type:'system_fee_collection'}),null)
  assert.equal(walletEarningsQuote({metadata:{conversion:{amount_minor:420},original_amount_minor:1000}}),null)
  for(const quote of [{factor:100},{currency:'QAR'},{currency:'?',factor:100}]){
    const amounts=walletAmountLabels({minor:420,signed:true,quote,recordedMinor:1000})
    assert.match(amounts.primary,/^\+AUD\s4\.20$/)
    assert.equal(amounts.secondary,'')
  }
})

test('a protected credit purchase shows opposite movements for pool and seller',()=>{
  const row={credit_kind:'spent',amount_minor:-4000,native_minor:-10000,native_currency:'QAR',native_factor:100,provider_name:'Northside Club'}
  assert.equal(movement(row,'pool')[1],'Credit spent')
  assert.match(movement(row,'pool')[2],/Northside Club/)
  assert.match(effect(row,'pool'),/Reduces the protected pool/)
  assert.match(effect({amount_minor:3600},'provider'),/Increases the provider wallet/)
  const labels=walletAmountLabels({minor:row.amount_minor,quote:poolQuote(row),recordedMinor:row.native_minor,signed:true})
  assert.match(labels.primary,/^-QAR\s100\.00/)
  assert.match(labels.secondary,/^-AUD\s40\.00/)
  assert.equal(poolQuote({...row,native_minor:10000}),null)
})
test('checkout differences belong to Bookboll and never change the recorded pool movement',()=>{
  const use={credit_kind:'spent',amount_minor:-170,sale_minor:171,balance_after_minor:58097}
  assert.deepEqual(poolExchange(use),{label:'Bookboll covers',minor:1})
  assert.deepEqual(poolExchange({...use,sale_minor:167}),{label:'Bookboll receives',minor:3})
  for(const sale_minor of [170,null,0,undefined])assert.equal(poolExchange({...use,sale_minor}),null)
  assert.equal(poolExchange({...use,credit_kind:'reserved'}),null)
  assert.equal(traceAmounts(use).delta,-170)
  assert.equal(movement({type:'card_settlement_difference'},'company')[1],'Card refund')
})

test('holds keep the balance flat and a card return changes it only on settlement',()=>{
  const hold={amount_minor:0,credit_kind:'bank',native_currency:'QAR',native_minor:5000,balance_after_minor:10000}
  assert.equal(poolQuote(hold),null)
  assert.deepEqual(traceAmounts(hold),{before:10000,delta:0,after:10000})
  assert.equal(movement(hold,'pool')[0],'hold')
  assert.equal(movement({...hold,state:'Credit restored'},'pool')[0],'release')
  assert.equal(movement({...hold,amount_minor:-2000},'pool')[0],'refund')
})
test('host earnings stay distinct from refundable credit after reuse',()=>{
  assert.equal(movement({credit_kind:'host'},'pool')[0],'host')
  assert.match(movement({source_type:'event_earnings'},'customer')[2],/spent on Bookboll/)
  assert.equal(movement({credit_kind:'returned'},'pool')[0],'reversal')
  assert.equal(movement({type:'booking_credit_fx_return',credit_kind:'returned'},'company')[0],'exchange')
})
test('provider recoveries take precedence over the historical fee collection record type',()=>{
  const row={type:'system_fee_collection',amount_minor:520}
  assert.equal(movement(row,'company')[0],'history')
  assert.equal(movement({...row,credit_kind:'advance'},'company')[0],'recovery')
  assert.equal(movement({...row,credit_kind:'advance',type:'system_fee_reversal',amount_minor:-520},'company')[0],'reversal')
  assert.equal(movement({kind:'offline_fee'},'provider')[0],'history')
  assert.equal(movement({type:'receipt',ownership:'Bookboll fee',amount_minor:10},'company')[0],'fee')
})
test('each running balance is derived only from that ledger entry, even with filters',()=>{
  assert.deepEqual(traceAmounts({amount_minor:'-420',balance_after_minor:'-100'}),{before:320,delta:-420,after:-100})
  assert.equal(traceAmounts({amount_minor:20}),null)
  assert.equal(traceAmounts({amount_minor:null,balance_after_minor:0}),null)
  assert.equal(traceAmounts({amount_minor:1.5,balance_after_minor:5}),null)
  assert.equal(effect({debit_minor:333},'transfers'),'')
  assert.equal(movement({kind:'payout_return'},'provider')[0],'reversal')
})
