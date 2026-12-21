import { after, test } from 'node:test'
import assert from 'node:assert/strict'
import { createServer } from 'vite'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'

const server = await createServer({ server:{ middlewareMode:true, hmr:false }, appType:'custom' })
after(() => server.close())
const { default: Overview } = await server.ssrLoadModule('/src/components/PaymentTotalsOverview.vue')
async function render(props) {
  const app = createSSRApp(Overview,{platform:false,available:true,summary:[],...props})
  return renderToString(app)
}
const { orderedCurrencies, reportCurrency, revenueFigures } = await server.ssrLoadModule('/src/lib/serviceAnalytics.js')
const totals = html => [...html.matchAll(/<tr [^>]*class="[^"]*pt-row[^"]*"[^>]*>(.*?)<\/tr>/gs)].map(([,row]) =>
  [...row.matchAll(/<bdi[^>]*>(.*?)<\/bdi>/g)].map(match=>match[1]))
const codes = html => [...html.matchAll(/aria-label="([A-Z]{3}) breakdown"/g)].map(match=>match[1])

test('isolates historical charges and uses the applicable net even on legacy reports',async()=>{
  const source={currency:'QAR',collected_sales:100,platform_fees:14,commission_fees:10,system_fees:4,
    current_sales_net:88,current_provider_sales_net:90,sales_net_revenue:84,provider_sales_net_revenue:86}
  for(const platform of [true,false]){
    for(const row of [source,{...source,commission_fees:null,current_sales_net:null,current_provider_sales_net:null}]){
      const html=await render({platform,summary:[row]})
      assert.deepEqual(totals(html),[['100.00','10.00','—',platform?'88.00':'90.00']])
      const history=html.split('Historical offline fees')[1]
      assert.ok(history.includes('14.00') && history.includes('4.00'))
      assert.ok(history.includes(platform?'84.00':'86.00'))
      assert.match(html,/aria-expanded="false"[^>]+aria-controls=/)
      assert.match(html,/display:\s*none/)
    }
  }
})

test('one table, accessible column help, one analytics link, and no pointless single-currency choice',async()=>{
  for (const platform of [false,true]) {
    const html=await render({platform,summary:[{currency:'QAR'}],currency:'QAR',analyticsLink:true})
    assert.equal((html.match(/<table\b/g)||[]).length,1)
    for(const title of ['Sales','Bookboll fees','Bank charges',platform ? 'Net revenue' : 'Your revenue'])
      assert.ok(html.includes('aria-label="About '+title+'"'))
    assert.equal((html.match(/View analytics/g)||[]).length,1)
    assert.doesNotMatch(html,/type="radio"/)
  }
})

test('preserves the correct fee payer, signs and fractional amounts, without currency conversion',async()=>{
  const summary=[
    {currency:'QAR',collected_sales:100,platform_fees:10,bank_charges:2.34,provider_bank_charges:0,sales_net_revenue:87.66,provider_sales_net_revenue:90},
    {currency:'AUD',collected_sales:0,platform_fees:0,bank_charges:12.34,provider_bank_charges:12.34,sales_net_revenue:-12.34,provider_sales_net_revenue:-12.34},
    {currency:'PKR',collected_sales:25.75,platform_fees:1.03,provider_bank_charges:0,bank_charges:0,provider_sales_net_revenue:24.72,sales_net_revenue:24.72},
    {currency:'KWD',collected_sales:0.455,commission_fees:0.005,provider_bank_charges:0,bank_charges:0,current_sales_net:0.45,current_provider_sales_net:0.45}
  ]
  for(const platform of [false,true]) {
    const html=await render({platform,summary})
    assert.deepEqual(codes(html),['QAR','AUD','KWD','PKR'])
    assert.deepEqual(totals(html),[
      ['100.00','10.00',platform?'2.34':'0.00',platform?'87.66':'90.00'],
      ['0.00','0.00','12.34','-12.34'],['0.455','0.005','0.000','0.450'],['25.75','1.03','0','24.72'],
    ])
  }
})

test('unknown, partially confirmed and zero costs are distinct, including the breakdown',async()=>{
  const html=await render({platform:true,summary:[
    {currency:'QAR',bank_charges:null,bank_charges_incomplete:true,gateway_fees:999,commission_fees:1,sales_net_revenue:80},
    {currency:'AUD',bank_charges:0,bank_charges_incomplete:false,commission_fees:0,sales_net_revenue:0},
    {currency:'CAD',bank_charges:2,bank_charges_incomplete:true,owned_unallocated:1,commission_fees:2},
  ]})
  assert.deepEqual(totals(html).map(row=>row[2]),['—','0.00','2.00'])
  assert.doesNotMatch(html,/999\.00/)
  assert.match(html,/Awaiting fee evidence/)
  assert.match(html,/Confirmed fees only/)
  assert.match(html,/Known fees only/)
  assert.equal(html.match(/Provisional/g).length,2)
  assert.equal(revenueFigures({bank_charges:null,commission_fees:5},true).provisional,true)
})

test('shows tax, host credit and service details without subtracting them from reported net again',async()=>{
  const row={currency:'QAR',collected_sales:100,booking_sales:50,membership_sales:30,event_sales:20,
    provider_tax_collected:9,provider_tax_returned:1,provider_tax_net:8,commission_fees:10,
    provider_bank_charges:3,event_host_credits:4,current_provider_sales_net:83}
  const html=await render({summary:[row]})
  assert.deepEqual(totals(html),[['100.00','10.00','3.00','83.00']])
  for(const value of ['Venue bookings','Memberships','Events','Host booking credit','Tax refunded','Net tax','8.00'])
    assert.ok(html.includes(value))
})

test('loading, unavailable and empty states never present stale totals',async()=>{
  for(const [props,message] of [[{loading:true},'Updating totals'],[{available:false},'Totals unavailable'],[{summary:[]},'No payments match']]) {
    const html=await render({summary:[{currency:'QAR',collected_sales:123}],...props})
    assert.ok(html.includes(message))
    assert.doesNotMatch(html,/<table|123\.00/)
  }
})

test('currency rows keep one stable order independent of each amount, and chart selection is validated',async()=>{
  const summary = Object.freeze([
    {currency:'PKR',collected_sales:7885,commission_fees:0},
    {currency:'AUD',collected_sales:100,commission_fees:98},
    {currency:'QAR',collected_sales:1,commission_fees:1},
  ])
  const html=await render({summary,currency:'AUD'})
  assert.deepEqual(codes(html),['QAR','AUD','PKR'])
  assert.deepEqual(totals(html).map(row=>row[0]),['1.00','100.00','7,885'])
  assert.equal(html.match(/type="radio"/g).length,3)
  assert.equal(html.match(/<input [^>]*checked/g).length,1)
  assert.match(html,/<input [^>]*checked[^>]*aria-label="Show charts in AUD"/)
  assert.doesNotMatch(html,/View analytics/)
  assert.equal(reportCurrency(summary,'AUD',['QAR','AUD']),'AUD')
  assert.equal(reportCurrency(summary,'CAD',['PKR','AUD']),'PKR')
  assert.equal(reportCurrency(summary,'CAD'),'QAR')
  assert.equal(reportCurrency(summary.slice(0,2),'QAR'),'AUD')
  assert.equal(reportCurrency([],'QAR'),'')
  assert.deepEqual(orderedCurrencies(summary).map(row=>row.currency),codes(html))
})
