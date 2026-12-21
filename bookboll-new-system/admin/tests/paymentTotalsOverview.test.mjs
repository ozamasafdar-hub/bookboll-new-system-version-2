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
test('isolates historical charges while keeping recorded net and fees visible for both roles',async()=>{
  const summary=[{currency:'QAR',collected_sales:100,platform_fees:14,commission_fees:10,system_fees:4,
    current_sales_net:88,current_provider_sales_net:90,sales_net_revenue:84,provider_sales_net_revenue:86}]
  for(const platform of [true,false]){
    const [cards,history]=(await render({platform,summary})).replaceAll('\u00a0',' ').split('<details')
    assert.ok(cards.includes('QAR 10.00') && cards.includes(platform?'QAR 88.00':'QAR 90.00'))
    assert.doesNotMatch(cards,/System fees|QAR 14\.00/)
    assert.ok(history.includes('QAR 14.00') && history.includes('QAR 4.00'))
    assert.ok(history.includes(platform?'QAR 84.00':'QAR 86.00'))
  }
})

test('each dashboard shows four named cards with accessible help and no disclosures',async()=>{
  for (const platform of [false,true]) {
    const html=await render({platform})
    assert.equal((html.match(/<article\b/g)||[]).length,4)
    for(const title of ['Total Sales','Bookboll Fees','Bank Charges',platform ? 'Net revenue' : 'Your Revenue']) {
      assert.ok(html.includes('>'+title+'</h2>'))
      assert.ok(html.includes('aria-label="About '+title+'"'))
    }
    assert.doesNotMatch(html,/<details\b/)
  }
})

test('uses the applicable fee payer and preserves signed amounts in their own currency',async()=>{
  const summary=[
    {currency:'QAR',collected_sales:100,platform_fees:10,bank_charges:2.34,provider_bank_charges:0,sales_net_revenue:87.66,provider_sales_net_revenue:90},
    {currency:'AUD',collected_sales:0,platform_fees:0,bank_charges:12.34,provider_bank_charges:12.34,sales_net_revenue:-12.34,provider_sales_net_revenue:-12.34}
  ]
  for(const platform of [false,true]) {
    const html=await render({platform,summary})
    assert.match(html,/-AUD 12\.34/)
    assert.ok(html.includes(platform ? 'QAR 87.66' : 'QAR 90.00'))
    assert.ok(!html.includes(platform ? 'QAR 90.00' : 'QAR 87.66'))
  }
})

test('keeps recorded fractional amounts even when locale defaults round the currency to whole units',async()=>{
  const html=await render({summary:[{currency:'PKR',collected_sales:25.75,platform_fees:1.03,provider_bank_charges:0,provider_sales_net_revenue:24.72}]})
  for(const amount of ['25.75','1.03','24.72']) assert.ok(html.includes('PKR '+amount))
})
test('distinguishes unknown costs from confirmed fees',async()=>{
  const html=await render({platform:true,summary:[
    {currency:'QAR',bank_charges:null,bank_charges_incomplete:true,sales_net_revenue:80},
    {currency:'AUD',bank_charges:0,bank_charges_incomplete:false,sales_net_revenue:0},
  ]})
  assert.match(html,/QAR · —/)
  assert.match(html,/Awaiting fee evidence/)
  assert.match(html,/AUD 0\.00/)
  assert.match(html,/Provisional/)
})

test('loading, unavailable and empty states never present stale totals',async()=>{
  for(const [props,message] of [[{loading:true},'Updating totals'],[{available:false},'Totals unavailable'],[{summary:[]},'No payments match']]) {
    const html=await render({summary:[{currency:'QAR',collected_sales:123}],...props})
    assert.ok(html.includes(message))
    assert.doesNotMatch(html,/QAR 123|QAR 0\.00/)
  }
})

test('ranks each card by its own displayed amounts with unknown values last', async () => {
  const summary = Object.freeze([
    {currency:'PKR',collected_sales:7885,platform_fees:0,bank_charges:null,provider_bank_charges:null,sales_net_revenue:-5,provider_sales_net_revenue:-5},
    {currency:'AUD',collected_sales:100,platform_fees:10,bank_charges:3.8,provider_bank_charges:3.8,sales_net_revenue:86,provider_sales_net_revenue:86},
    {currency:'QAR',collected_sales:12000,platform_fees:10,bank_charges:10,provider_bank_charges:0,sales_net_revenue:null,provider_sales_net_revenue:10000},
  ])
  for (const platform of [true,false]) {
    const html = await render({platform,summary})
    const cards = [...html.matchAll(/<article\b[\s\S]*?<\/article>/g)]
    const codes = cards.map(([card]) => [...card.matchAll(/<strong\b[^>]*>-?(AUD|QAR|PKR)/g)].map(match => match[1]))
    assert.deepEqual(codes, [
      ['QAR','PKR','AUD'], ['AUD','QAR','PKR'],
      platform ? ['QAR','AUD','PKR'] : ['AUD','QAR','PKR'],
      platform ? ['AUD','PKR','QAR'] : ['QAR','AUD','PKR'],
    ])
  }
})
