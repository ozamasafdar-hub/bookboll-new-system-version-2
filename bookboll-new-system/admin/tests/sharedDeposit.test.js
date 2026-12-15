import test from 'node:test'
import assert from 'node:assert/strict'
import {listingPaymentSettings, listingPaymentPayload, paymentExample, depositError} from '../src/lib/listingPayments.js'
import {missingPricingSetup} from '../src/lib/pricingSetup.js'
test('editor and payload share one deposit while keeping cash permissions separate',()=>{
 const p=listingPaymentSettings({deposit_mode:'fixed',deposit_amount:40,site_deposit_amount:25,cash_on_arrival:true})
 assert.equal(p.shared_deposit,true);assert.equal(p.site_deposit_amount,40)
 const payload=listingPaymentPayload(p,false)
 assert.equal(payload.site_deposit_amount,40);assert.equal(payload.cash_on_arrival,undefined)
 assert.equal(listingPaymentPayload(p,true).cash_on_arrival,true)
})
test('shared deposit previews agree across differing fees, dynamic prices and currencies',()=>{
 for(const [price,amount,pct] of [[100,0,30],[100,35,null],[300,35,null],[40,35,null],[100,0,null]]) {
  const q=paymentExample(price,20,{site:10},amount,amount,'QAR',pct,pct,true)
  assert.equal(q.marketplaceDeposit,q.siteDep);assert.equal(q.marketplaceArrival,q.siteRest)
  assert.equal(q.fee,price*.2);assert.equal(q.siteFee,price*.1)
  assert.equal(q.marketplaceDeposit+q.marketplaceArrival,price)
 }
 const p=listingPaymentSettings({online_deposit_pct:9})
 assert.match(depositError(p,'',100,20,'QAR'),/20% and 70%/)
 p.online_deposit_pct=30;assert.equal(depositError(p,'',100,20,'QAR'),'')
})
test('pricing recommendations follow actual prices without an enable flag',()=>{
 const form={base_price:100,extension_value:10,extension_pricing:'percent',last_minute_offer:{enabled:true},comeback_offer:{enabled:true}}
 assert.deepEqual(missingPricingSetup({form,groups:[]}),['dynamic'])
 assert.deepEqual(missingPricingSetup({enabled:false,form,groups:[{price:120,days:'1',start_time:'18:00',end_time:'20:00'}]}),[])
 assert.deepEqual(missingPricingSetup({form,groups:[{price:100,days:'1'}]}),['dynamic'])
})
