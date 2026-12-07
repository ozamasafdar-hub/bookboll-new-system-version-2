import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse, compileScript } from '@vue/compiler-sfc'
import { parse as parseJs } from '@babel/parser'
import * as vue from 'vue'
import { renderToString } from '@vue/server-renderer'
import { eventSpotAmounts, eventPaymentSummary, suggestedSpotPrice } from '../src/lib/eventPayments.js'

const source = readFileSync(new URL('../src/customer/components/EventFeeSummary.vue', import.meta.url), 'utf8')
let code = compileScript(parse(source).descriptor, { id: 'event-fee-test', inlineTemplate: true }).content
for (const node of parseJs(code, { sourceType: 'module' }).program.body.slice().reverse()) {
  if (node.type === 'ImportDeclaration') {
    const declarations = node.specifiers.map(s => `const ${s.local.name} = imports[${JSON.stringify(node.source.value)}][${JSON.stringify(s.imported.name)}];`).join('\n')
    code = code.slice(0, node.start) + declarations + code.slice(node.end)
  } else if (node.type === 'ExportDefaultDeclaration') code = code.slice(0, node.start) + 'return ' + code.slice(node.declaration.start)
}
const icon = { render: () => vue.h('svg') }
const component = new Function('imports', code)({ vue, 'lucide-vue-next': {CreditCard:icon, Info:icon}, '../../lib/eventPayments.js':{eventSpotAmounts} })
const render = props => renderToString(vue.createSSRApp(component, {currency:'QAR', price:100, unit:'player', ...props}))

test('full online payment gives exactly 90% host credit without an upfront fee', async () => {
  const html=await render({mode:'full_online'})
  assert.match(html,/Guest pays online<\/dt><dd>QAR 100/)
  assert.match(html,/Bookboll fee<\/dt><dd>QAR 10/)
  assert.match(html,/Your booking credit<\/dt><dd>QAR 90/)
  assert.match(html,/includes processing costs/)
  assert.match(html,/available after the event/i)
  assert.match(html,/cannot be withdrawn/)
  assert.doesNotMatch(html,/fee due at publish|your Stripe/)
})

test('deposit is Bookboll fee and only the remaining 90% is paid to the host',async()=>{
 const html=await render({mode:'deposit'})
 assert.match(html,/Guest pays online<\/dt><dd>QAR 10/)
 assert.match(html,/Bookboll fee<\/dt><dd>QAR 10/)
 assert.match(html,/You collect on arrival<\/dt><dd>QAR 90/)
 assert.doesNotMatch(html,/Your booking credit/)
})

test('splits conserve minor units including fractional and zero-decimal prices',()=>{
 for(const [price,factor] of [[17.37,100],[1.01,100],[17,1],[1.001,1000]]) for(const mode of ['full_online','deposit']){
  const p=eventSpotAmounts(price,mode,factor)
  assert.equal(Math.round((p.platformFee+p.hostCredit+p.arrivalDue)*factor),Math.round(price*factor))
  assert.equal(Math.round((p.onlineDue+p.arrivalDue)*factor),Math.round(price*factor))
 }
})

test('legacy events do not inherit the new payment contract',()=>{
 assert.equal(eventPaymentSummary({price_per_person:100,charge:{ticketMode:'stripe'}}),null)
 const summary=eventPaymentSummary({payment_model_version:2,payment_mode:'deposit',currency:'QAR',payment_summary:{onlineDue:30,arrivalDue:70,platformFee:30,hostCredit:0}})
 assert.equal(summary.mode,'deposit');assert.equal(summary.nonRefundable,true);assert.equal(summary.onlineDue,30)
})


test('custom deposit shows host credit separately from arrival cash',async()=>{
 const html=await render({mode:'deposit',deposit:50})
 assert.match(html,/Guest pays online<\/dt><dd>QAR 50/)
 assert.match(html,/Bookboll fee<\/dt><dd>QAR 10/)
 assert.match(html,/You collect on arrival<\/dt><dd>QAR 50/)
 assert.match(html,/Your booking credit<\/dt><dd>QAR 40/)
 assert.doesNotMatch(html,/30% deposit|remaining 70%|not paid out to you/)
})
test('suggested prices cover venue cost after per-spot rounding',()=>{
 for(const mode of ['deposit','full_online']) for(const spots of [1,3,8,17]) for(const factor of [1,100,1000]) {
  const cost=137.23; const price=suggestedSpotPrice(cost,spots,mode,factor)
  const split=eventSpotAmounts(price,mode,factor)
  assert.ok(Math.round((split.hostCredit+split.arrivalDue)*factor)*spots >= Math.ceil(cost*factor))
 }
 assert.equal(suggestedSpotPrice(100,0),0)
})

test('whole-number suggestions include confirmed direct contributions without charging them fees',()=>{
 assert.equal(suggestedSpotPrice(250,9,'full_online',100,10),31)
 assert.equal(suggestedSpotPrice(250,9,'full_online',100,10,1),28)
 assert.equal(suggestedSpotPrice(250,0,'full_online',100,10,10),25)
 for(const rate of [0,10,12.5,30,100]) {
  const price=suggestedSpotPrice(250.17,9,'deposit',100,rate,1)
  assert.ok(Number.isInteger(price))
  const split=eventSpotAmounts(price,'deposit',100,null,rate)
  assert.ok((split.hostCredit+split.arrivalDue)*9+price>=250.17)
 }
})
