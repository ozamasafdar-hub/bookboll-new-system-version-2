import { after, test } from 'node:test'
import assert from 'node:assert/strict'
import { createServer } from 'vite'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'

const server=await createServer({server:{middlewareMode:true,hmr:false},appType:'custom'})
after(()=>server.close())
const {default:Refund}=await server.ssrLoadModule('/src/components/RefundAttribution.vue')
const render=refund=>renderToString(createSSRApp(Refund,{refund,showReceipt:true}))
test('distinguishes provider policy initiator from the staff member submitting a refund',async()=>{
 const html=await render({requested_for:'provider',requested_for_label:'Provider',submitted_by:'QA platform admin',status:'succeeded',receipt_url:'https://pay.stripe.com/receipts/qa'})
 assert.match(html,/Provider-requested refund/)
 assert.match(html,/Submitted by QA platform admin/)
 assert.match(html,/Open Stripe refund receipt/)
})
test('shows Bookboll attribution and does not invent a receipt for a pending refund',async()=>{
 const html=await render({requested_for:'bookboll',requested_for_label:'Bookboll',submitted_by:'QA operator',status:'pending'})
 assert.match(html,/Bookboll-requested refund/)
 assert.match(html,/awaiting confirmation/)
 assert.doesNotMatch(html,/href=/)
})
test('unrecorded actor and unsafe receipt URLs remain explicitly unavailable',async()=>{
 const html=await render({status:'succeeded',receipt_url:'https://example.com/fake-stripe-receipt'})
 assert.match(html,/Refund initiator not recorded/)
 assert.match(html,/Submitted by Not recorded/)
 assert.match(html,/not available for this record/)
 assert.doesNotMatch(html,/href=/)
})
