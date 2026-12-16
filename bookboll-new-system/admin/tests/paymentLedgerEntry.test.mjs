import { after, test } from 'node:test'
import assert from 'node:assert/strict'
import { createServer } from 'vite'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'

const server = await createServer({ server:{ middlewareMode:true, hmr:false }, appType:'custom' })
after(() => server.close())
globalThis.localStorage ??= { getItem:()=>null }
globalThis.sessionStorage ??= { getItem:()=>null }
const { default:Breakdown } = await server.ssrLoadModule('/src/components/CheckoutPaymentBreakdown.vue')
const { default:Entry } = await server.ssrLoadModule('/src/components/PaymentLedgerEntry.vue')
const group = { id:'online:test',row_kind:'online_group',kind:'online',title:'Online deposit',payment_id:'CHK-EXAMPLE-ONLINE',currency:'QAR',amount:45,status:'paid',
  booking_count:2,allocation_count:2,customer_name:'Example customer',venue_name:'Example court',
  recipient_label:'Bookboll',channel:'marketplace',anchor:{id:24094,method:'online',status:'paid'},
  can_request_refund:true,bookings:[] }
const render = props => renderToString(createSSRApp(Entry,{canCollect:()=>false,...props}))

test('separates paid status, review instructions and waiting for processor evidence',async()=>{
  const row = {id:44,member_receipt_id:44,method:'account_credit',currency:'QAR',amount:4,status:'paid'}
  const html=await render({payment:{...row,review_reason:'Credit payment not linked.'}})
  assert.match(html,/Membership · Bookboll credit/)
  assert.match(html,/Review/)
  assert.match(html,/Credit payment not linked/)
  assert.match(html,/pay-status-paid/)
  assert.doesNotMatch(html,/After fees/)
  const waiting=await render({payment:{...group,bookboll_processing_pending:true}})
  assert.match(waiting,/Awaiting processor/)
  const classified=await render({payment:{...group,bookboll_net_amount:0,membership_receipts:'MR-002939'}})
  assert.match(classified,/MR-002939/)
  assert.doesNotMatch(classified,/review-payment/)
})

test('selection checkboxes render only with explicit superadmin selection permission', async () => {
  const denied=await render({payment:group,selectable:false})
  assert.doesNotMatch(denied,/type="checkbox"/)
  const allowed=await render({payment:group,selectable:true,checked:true})
  assert.match(allowed,/aria-label="Select payment PAY-024094"/)
  assert.match(allowed,/checked/)
})

test('shared checkout is one combined payment with a single details action and no direct refund action', async () => {
  const html=await render({payment:{...group,display_reference:'PAY-024098'},canRefund:true})
  assert.match(html,/Online deposit/)
  assert.match(html,/PAY-024098/)
  assert.doesNotMatch(html,/CHK-EXAMPLE-ONLINE/)
  assert.match(html,/2 bookings/)
  assert.match(html,/45\.00/)
  assert.equal((html.match(/aria-label="View details for payment PAY-024098"/g)||[]).length,1)
  assert.doesNotMatch(html,/aria-label="Review refund/)
  assert.doesNotMatch(html,/Separate arrival balance/)
})
test('provider and partial views do not claim a full charge or offer a parent refund', async () => {
  const provider=await render({payment:{...group,scoped:true,can_request_refund:false},canRefund:false})
  assert.match(provider,/Business records/)
  assert.doesNotMatch(provider,/Business share/)
  assert.doesNotMatch(provider,/aria-label="Review refund/)
  const partial=await render({payment:{...group,partial:true,amount:25,can_request_refund:false},canRefund:true})
  assert.match(partial,/Filtered amount/)
  assert.doesNotMatch(partial,/aria-label="Review refund/)
})
test('remaining checkout shows its total and the outstanding amount', async () => {
  const html=await render({payment:{...group,row_kind:'remaining_group',kind:'remaining',title:'Remaining payment',payment_id:'CHK-EXAMPLE-BAL',amount:180,status:'partially_paid',paid_amount:100,pending_amount:80,can_request_refund:false},canRefund:true})
  assert.match(html,/Remaining payment/)
  assert.match(html,/PAY-024094/)
  assert.doesNotMatch(html,/CHK-EXAMPLE-BAL/)
  assert.match(html,/180\.00/)
  assert.match(html,/80\.00 pending/)
  assert.match(html,/Partly collected/)
  assert.doesNotMatch(html,/aria-label="Review refund/)
})

test('fixed fee labels identify the website or marketplace without presenting a percentage', async () => {
 for (const channel of ['site','marketplace']) {
  const row={id:1,payment_id:'QA-FIXED',currency:'QAR',amount:35,status:'paid',channel,
   category:'provider_booking_fee',recipient_label:'Bookboll',fee_type:'fixed_deposit',fee_rate:10}
  const app=createSSRApp(Breakdown,{payment:{bookings:[{id:1,reference:'BKN-FIXED',allocations:[row]}]}})
  app.component('RouterLink',{render(){return this.$slots.default?.()}})
  const html=await renderToString(app)
  assert.match(html,new RegExp(`Fixed ${channel==='site'?'website':'marketplace'} deposit`))
  assert.doesNotMatch(html,/10%/)
 }
})


test('provider statements show customer amount and net earnings with no separate platform allocation row', async () => {
  const html=await render({provider:true,payment:{...group,row_kind:'provider_payment',provider_payment:true,title:'Online payment',source_payment_id:'10',amount:100,net_amount:87,fee_amount:10,processing_amount:3}})
  assert.match(html,/100\.00/);assert.match(html,/87\.00/)
  assert.match(html,/After fees &amp; refunds/);assert.doesNotMatch(html,/Bookboll platform/)
  assert.equal((html.match(/<tr /g)||[]).length,1)
  const refund=await render({provider:true,payment:{...group,row_kind:'provider_payment',provider_payment:true,net_amount:-3,status:'refunded'}})
  assert.match(refund,/-.*3\.00/);assert.match(refund,/Refunded/)
})

test('booking breakdown keeps each allocation amount and one shared refund status',async()=>{
 const rows=[{id:1,payment_id:'FEE-1',category:'provider_booking_fee',amount:10,currency:'QAR',status:'refunded',fee_rate:10},
  {id:2,payment_id:'SHARE-1',category:'provider_online',amount:90,currency:'QAR',status:'refunded',recipient_label:'Example business'}]
 const app=createSSRApp(Breakdown,{payment:{bookings:[{id:5,reference:'BKN-5',listing_name:'Football court',allocations:rows}]}})
 app.component('RouterLink',{render(){return this.$slots.default?.()}})
 const html=await renderToString(app)
 assert.match(html,/Bookboll fee/);assert.match(html,/Provider share/)
 assert.match(html,/10\.00/);assert.match(html,/90\.00/);assert.match(html,/10% agreed fee/)
 assert.equal((html.match(/pay-status-refunded/g)||[]).length,1)
 assert.match(html,/View booking/);assert.match(html,/BKN-5/);assert.match(html,/FEE-1/);assert.match(html,/SHARE-1/)
})

test('mixed booking allocations retain separate statuses and cannot be presented as all refunded',async()=>{
 const rows=[{id:1,category:'provider_booking_fee',amount:10,currency:'QAR',status:'paid'},
  {id:2,category:'provider_online',amount:90,currency:'QAR',status:'refunded'}]
 const app=createSSRApp(Breakdown,{payment:{bookings:[{id:5,reference:'BKN-5',allocations:rows}]}})
 app.component('RouterLink',{render(){return this.$slots.default?.()}})
 const html=await renderToString(app)
 assert.equal((html.match(/pay-status-paid/g)||[]).length,1)
 assert.equal((html.match(/pay-status-refunded/g)||[]).length,1)
})

test('shows the recorded creation time with a zone and preserves a different reporting date', async () => {
  const html = await render({payment:{...group,created_at:'2026-12-27T12:00:00+03:00',payment_date:'2026-12-29'}})
  assert.match(html, /Created <time datetime="2026-12-27T12:00:00\+03:00">27 Dec 2026, 12:00:00 GMT\+3/)
  assert.match(html, /Payment date · 2026-12-29/)
  const historical = await render({payment:{...group,payment_date:'2026-12-27'}})
  assert.match(historical, /Creation time unavailable/)
  assert.doesNotMatch(historical, /00:00/)
})
