import { after, test } from 'node:test'
import assert from 'node:assert/strict'
import { createServer } from 'vite'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { currentFeeOptions, serviceRevenue, share } from '../src/lib/serviceAnalytics.js'
import { bookbollFeeTypes } from '../src/lib/bookbollFeeTypes.js'

const vite = await createServer({server:{middlewareMode:true,hmr:false},appType:'custom'})
after(() => vite.close())
async function render(name, props) {
  const {default:component} = await vite.ssrLoadModule('/src/components/'+name+'.vue')
  return renderToString(createSSRApp(component,props))
}
test('customers count once overall while restricted services have no count or bar',async()=>{
  const data = {directory_customers:200,customer_activity:{
    unique_customers:10, multi_service_customers:3, venue_bookers:9, membership_customers:4, event_joiners:null,
  }}
  const html = await render('CustomerServices',{data})
  assert.match(html,/10<\/strong> unique customers/)
  assert.match(html,/3 used multiple services/)
  assert.match(html,/Venue bookers.*90%/)
  assert.match(html,/Membership customers.*40%/)
  assert.doesNotMatch(html,/Event joiners/)
  data.customer_activity.event_joiners=0
  data.customer_activity.unlinked_event_places=1
  assert.match(await render('CustomerServices',{data}),/1 confirmed event place has no linked account/)
  assert.match(await render('CustomerServices',{data}),/Event joiners.*0<\/strong>/)
})
test('cancellation rate uses reservations only and actors use cancellations as denominator',async()=>{
  const data = {matched:75, cancelled:15, reservations:{total:50,confirmed:20,completed:18,pending:1,no_show:1,other:0},
    cancellations:{total:10,customer:6,provider:2,platform:0,automated:1,unknown:1}}
  const html = await render('BookingOutcomes',{data})
  assert.match(html,/20% of reservations/)
  assert.match(html,/Customer.*60%/)
  assert.match(html,/Provider.*20%/)
  assert.match(html,/Platform.*0%/)
  assert.match(html,/Automatic.*10%/)
  assert.match(html,/Not recorded.*10%/)
  assert.match(html,/No show/)
  data.cancellations.total = 0
  assert.match(await render('BookingOutcomes',{data}),/No cancellations match/)
  assert.equal(share(0,0),'—')
  assert.equal(share(1,20000),'<0.1%')
})
test('sales after refunds and net figures are read directly from the correct currency and perspective',async()=>{
  const row = {currency:'QAR',collected_sales:100,customer_refunded:20,commission_fees:10,
    bank_charges:4,provider_bank_charges:1,current_sales_net:86,current_provider_sales_net:89}
  const groups = [{key:'venue',summary:[{currency:'CAD',collected_sales:960},row]},
    {key:'subscription',summary:[{currency:'QAR',bank_charges:null, bank_charges_incomplete:true, collected_sales:0}]},
    {key:'event',summary:[{currency:'CAD',collected_sales:200}]}]
  const [venue,member,event] = serviceRevenue(groups,'QAR',true)
  assert.deepEqual([venue.sales,venue.refunds,venue.fees,venue.bank,venue.net],[100,20,10,4,86])
  assert.equal(member.bank,null)
  assert.ok(member.provisional)
  assert.equal(event.sales,0)
  const provider = serviceRevenue(groups,'QAR',false)[0]
  assert.deepEqual([provider.bank,provider.net],[1,89])
  const html=await render('ServiceRevenue',{summary:[row],groups,currency:'QAR',platform:true})
  assert.match(html,/Venue bookings.*Memberships.*Events/)
  assert.match(html,/100\.00/)
  assert.match(html,/Provisional/)
  assert.doesNotMatch(html,/960|NaN|undefined/)
})
test('the analytics filter offers active fee types and leaves the historical register intact',async()=>{
  const types=currentFeeOptions(bookbollFeeTypes)
  assert.deepEqual(types.map(t=>t.value),['online_collection_fee','booking_platform_fee','membership_platform_fee','event_fee'])
  assert.ok(bookbollFeeTypes.some(t=>t.value==='retained_refund_fee'))
  const html=await render('FeeTypeBreakdown',{types,groups:[{key:'booking_platform_fee',summary:[{currency:'QAR',earned_fees:13}]}],currency:'QAR'})
  assert.match(html,/13\.00/)
  assert.doesNotMatch(html,/Retained refund fee|system fee|Membership commission/)
})
