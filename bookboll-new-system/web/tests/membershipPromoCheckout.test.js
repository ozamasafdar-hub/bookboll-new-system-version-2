import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse, compileScript } from '@vue/compiler-sfc'
import { parse as parseJs } from '@babel/parser'
import * as vue from 'vue'
import * as billing from '../src/lib/membershipBilling.js'

let code = compileScript(parse(readFileSync(new URL('../src/customer/components/MembershipCheckoutPanel.vue', import.meta.url),'utf8')).descriptor,{id:'member-promo-test'}).content
for (const node of parseJs(code,{sourceType:'module'}).program.body.slice().reverse()) {
  if (node.type === 'ImportDeclaration') code=code.slice(0,node.start)+node.specifiers.map(s=>`const ${s.local.name}=imports[${JSON.stringify(node.source.value)}][${JSON.stringify(s.type==='ImportDefaultSpecifier'?'default':s.imported.name)}];`).join('\n')+code.slice(node.end)
  else if (node.type === 'ExportDefaultDeclaration') code=code.slice(0,node.start)+'return '+code.slice(node.declaration.start)
}
const factory = new Function('imports','window',code)
const tick = () => new Promise(resolve=>setImmediate(resolve))
function checkout(t) {
  const calls=[], purchases=[], scope=vue.effectScope(), props=vue.reactive({programId:'program',planId:null,packageTerms:null,hasTrial:false,checkingMemberships:false})
  const base={fingerprint:'regular',interval:'monthly',currency:'QAR',regular_amount:100,first_amount:100,amount_due_today:100,offer_cycles:0,automatic:true}
  const modules={vue:{...vue,onBeforeUnmount:()=>{}},'vue-router':{useRouter:()=>({push:()=>{}})},
    './CheckoutTax.vue':{default:{}},
    './ProviderPoints.vue':{default:{}},
    '../../lib/bookingPolicies.js':{useBookingPolicies:()=>({policies:vue.ref({}),failed:vue.ref(false),reload:()=>{}})},
    '../../lib/customerSession.js':{isCustomer:vue.ref(true)},'../../lib/authGate.js':{ensureSignedIn:async()=>true},
    '../../lib/membershipBilling.js':billing,'./TermPaymentDates.vue':{default:{}},'./BookingCredit.vue':{default:{}},'lucide-vue-next':{CreditCard:{},Wallet:{}},
    '../data.js':{loadMembershipBillingQuote:async(...args)=>{calls.push(args);return {success:true,data:{...base,fingerprint:args[4]?'discount':'regular',first_amount:args[4]?80:100}}},
      purchaseMembership:async(...args)=>{purchases.push(args);return {success:true,data:{url:'https://checkout.stripe.com/test'}}},startMembershipTrial:async()=>({success:true})}}
  const state=scope.run(()=>factory(modules,{location:{assign:()=>{}}}).setup(props,{expose:()=>{}}))
  t.after(()=>scope.stop())
  return {state,props,calls,purchases}
}
test('applying a membership promo requires new consent and submits the confirmed code and fingerprint',async t=>{
  const {state:s,calls,purchases}=checkout(t);await tick()
  s.checked.value=true;s.promoInput.value=' first20 ';await s.applyPromo();await tick()
  assert.equal(calls.at(-1)[4],'FIRST20');assert.equal(s.checked.value,false);assert.equal(s.quote.value.fingerprint,'discount')
  await s.submit();assert.equal(purchases.length,0)
  s.checked.value=true;await s.submit();assert.equal(purchases.length,1)
  assert.equal(purchases[0][4],'discount');assert.equal(purchases[0][7],'FIRST20')
  s.appliedPromo.value='';await tick();assert.equal(s.checked.value,false);assert.equal(s.quote.value.fingerprint,'regular')
})

test('submits the selected credit quote and future-credit preference alongside explicit membership consent',async t=>{
  const {state:s,purchases}=checkout(t);await tick()
  s.checked.value=true;s.useCredit.value=true;s.creditQuote.value='credit-quote';s.creditAmount.value=100;s.futureCredit.value=true
  await s.submit();assert.equal(purchases.length,1)
  assert.equal(purchases[0][8],'credit-quote');assert.equal(purchases[0][9],true)
})

test('provider points revise the first charge and need fresh consent', async t=>{
  const {state:s,purchases}=checkout(t);await tick()
  s.checked.value=true
  s.providerSelection.value={amount:5, proof:'signed-quote'}
  await tick()
  assert.equal(s.checked.value,false)
  assert.equal(s.netDue.value,95)
  assert.equal(s.quote.value.regular_amount,100)
  s.checked.value=true
  await s.submit()
  assert.equal(purchases[0][10],'signed-quote')
})

test('points lower exclusive tax and extract included tax only once', async t => {
  const {state:s}=checkout(t); await tick()
  s.quote.value = { ...s.quote.value, amount_due_today:105, first_amount:105, regular_amount:105,
    tax:{ factor:100, first:{price_minor:10000, rate_bps:500, pricing:'exclusive', total_minor:10500} } }
  s.providerSelection.value={amount:10, proof:'taxed'}
  assert.equal(s.firstTax.value.added_minor,450)
  assert.equal(s.netDue.value,94.5)
  s.quote.value = { ...s.quote.value, tax:{factor:100,first:{price_minor:10500, rate_bps:500, pricing:'inclusive', total_minor:10500}} }
  s.providerSelection.value={amount:21, proof:'included'}
  assert.equal(s.firstTax.value.included_minor,400)
  assert.equal(s.netDue.value,84)
})
