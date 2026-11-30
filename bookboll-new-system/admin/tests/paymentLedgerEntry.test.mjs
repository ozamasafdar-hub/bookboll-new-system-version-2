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
  recipient_label:'Bookboll',channel:'marketplace',anchor:{method:'online',status:'paid'},
  can_request_refund:true,bookings:[] }
const render = props => renderToString(createSSRApp(Entry,{canCollect:()=>false,...props}))

test('selection checkboxes render only with explicit superadmin selection permission', async () => {
  const denied=await render({payment:group,selectable:false})
  assert.doesNotMatch(denied,/type="checkbox"/)
  const allowed=await render({payment:group,selectable:true,checked:true})
  assert.match(allowed,/aria-label="Select payment CHK-EXAMPLE-ONLINE"/)
  assert.match(allowed,/checked/)
})

test('shared checkout is one combined payment with a single details action and no direct refund action', async () => {
  const html=await render({payment:group,canRefund:true})
  assert.match(html,/Online deposit/)
  assert.match(html,/CHK-EXAMPLE-ONLINE/)
  assert.match(html,/2 bookings/)
  assert.match(html,/45\.00/)
  assert.equal((html.match(/aria-label="View details for payment CHK-EXAMPLE-ONLINE"/g)||[]).length,1)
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
  assert.match(html,/CHK-EXAMPLE-BAL/)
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
