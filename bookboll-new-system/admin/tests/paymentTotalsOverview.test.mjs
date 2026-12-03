import { after, test } from 'node:test'
import assert from 'node:assert/strict'
import { createServer } from 'vite'
import { createSSRApp, h } from 'vue'
import { renderToString } from 'vue/server-renderer'

const server = await createServer({ server:{ middlewareMode:true, hmr:false }, appType:'custom' })
after(() => server.close())
const { default: Overview } = await server.ssrLoadModule('/src/components/PaymentTotalsOverview.vue')
async function render(props) {
  const app = createSSRApp(Overview,{platform:false,available:true,summary:[],...props})
  app.component('RouterLink',{props:['to'],setup:(p,{slots})=>()=>h('a',{href:p.to},slots.default?.())})
  return renderToString(app)
}
test('both roles see totals on entry and platform breakdowns start closed',async()=>{
  for(const [platform,count] of [[false,4],[true,6]]) {
    const html=await render({platform})
    assert.equal((html.match(/<article\b/g)||[]).length,count)
    assert.equal((html.match(/<details\b/g)||[]).length,2)
    assert.equal((html.match(/<details\b[^>]* open\b/g)||[]).length,platform ? 0 : 2)
    assert.ok(html.indexOf('<article')<html.indexOf('<details'))
    assert.match(html,/Payment totals &amp; breakdowns/)
    assert.match(html,/href="#ledger-heading"/)
    assert.equal(html.includes('href="/payment-setup"'),!platform)
    assert.equal(html.includes('External businesses'),platform)
  }
})
test('signed amounts and zero remain distinct in each recorded currency',async()=>{
  const html=await render({summary:[
    {currency:'QAR',provider_received:-12.34,provider_received_online:0,provider_received_offline:10},
    {currency:'AUD',provider_received:1234567890.12,provider_received_online:2.75,provider_received_offline:0},
  ]})
  assert.match(html,/-QAR 12\.34/);assert.match(html,/AUD 1,234,567,890\.12/)
  assert.match(html,/QAR 0\.00/);assert.match(html,/AUD 0\.00/)
  assert.doesNotMatch(html,/NaN|undefined/)
})
test('loading, unavailable and empty summaries are never presented as recorded earnings',async()=>{
  for(const [props,text] of [[{loading:true},'Updating totals'],[{available:false},'Totals unavailable'],[{summary:[]},'No recorded amounts']]) {
    const html=await render({summary:[{currency:'QAR',provider_received:123}],...props})
    assert.match(html,new RegExp(text)); assert.doesNotMatch(html,/QAR 123|QAR 0\.00/)
  }
})
test('missing processor data and a confirmed zero remain labelled for their own currencies',async()=>{
  const html=await render({platform:true,summary:[
    {currency:'QAR',bookboll_processing_fees:0,processing_costs_pending:2},
    {currency:'AUD',bookboll_received:100},
  ]})
  const stripeCard=html.match(/<article\b[^>]*>\s*<h3[^>]*>Stripe costs · Bookboll<\/h3>[\s\S]*?<\/article>/)?.[0]
  assert.ok(stripeCard);assert.match(stripeCard,/QAR 0\.00/);assert.match(stripeCard,/AUD · Not recorded/)
  assert.doesNotMatch(stripeCard,/AUD 0\.00/)
  assert.match(html,/Fee records awaiting confirmation/);assert.match(html,/QAR \(2\)/)
})
