import assert from 'node:assert/strict'
import { createSSRApp } from 'vue'
import { renderToString } from '@vue/server-renderer'
import { createServer } from 'vite'

const vite=await createServer({root:process.cwd(),server:{middlewareMode:true},appType:'custom',logLevel:'error'})
try {
 const {default:Costs}=await vite.ssrLoadModule('/src/components/PaymentCostBreakdown.vue')
 const {default:Promo}=await vite.ssrLoadModule('/src/components/PromotionBreakdown.vue')
 const {default:Handover}=await vite.ssrLoadModule('/src/components/HandoverReceiptDetails.vue')
 const html=await renderToString(createSSRApp(Costs,{costs:[
  {key:'processing',label:'Original processing fee',payer_label:'Provider',status:'confirmed',currency:'QAR',amount:6.22,settlement_currency:'AUD',settlement_amount:2.59,settlement_amount_minor:259},
  {key:'dispute',label:'Dispute fee',payer_label:'Provider',status:'confirmed',currency:'QAR',amount:60.01,settlement_currency:'AUD',settlement_amount:25,settlement_amount_minor:2500},
  {key:'return',label:'Dispute fee returned',payer_label:'Provider',status:'confirmed',currency:'QAR',amount:-60.01,settlement_currency:'AUD',settlement_amount:-25,settlement_amount_minor:-2500},
 ]}))
 assert.match(html,/Original processing fee/);assert.match(html,/2\.59/);assert.match(html,/6\.22/)
 assert.match(html,/Dispute fee/);assert.match(html,/25\.00/);assert.match(html,/60\.01/)
 assert.match(html,/Paid by Provider/);assert.match(html,/Returned to Provider/);assert.doesNotMatch(html,/66\.23/)
 const promo=await renderToString(createSSRApp(Promo,{promotion:{code:'RETURN20',funded_by:'provider',funding_name:'Saved provider',currency:'QAR',original_minor:10000,discount_minor:2000,customer_minor:8000,fee_basis_minor:10000,fee_rate:10}}))
 assert.match(promo,/Funded by Saved provider/);assert.match(promo,/100\.00/);assert.match(promo,/20\.00/);assert.match(promo,/80\.00/)
 const handover=await renderToString(createSSRApp(Handover,{handover:{from_name:'Original business',to_name:'Receiving business',payment_reference:'PAY-000123',currency:'AUD',original_currency:'QAR',original_minor:10000,transferred_minor:8700,current_entitlement_minor:-300,cost_payer:'Receiving business',future_collections:false}}))
 assert.match(handover,/PAY-000123/);assert.match(handover,/87\.00/);assert.match(handover,/After later adjustments/);assert.match(handover,/Receiving business/);assert.match(handover,/Unchanged/)
 for(const [currency,minor,factor,expected] of [['JPY',1000,1,/1,000/],['KWD',12345,1000,/12\.345/]]){
  const rendered=await renderToString(createSSRApp(Handover,{handover:{original_currency:currency,original_minor:minor,original_factor:factor,currency:'AUD',transferred_minor:8700,current_entitlement_minor:8700}}));assert.match(rendered,expected)
 }
 console.log('Payment costs, currency pairs, fee payer/returns, promo funding and handover evidence render correctly.')
} finally { await vite.close() }
