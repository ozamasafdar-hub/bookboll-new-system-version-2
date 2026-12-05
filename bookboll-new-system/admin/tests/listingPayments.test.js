import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse } from '@vue/compiler-sfc'
import { parse as parseJs } from '@babel/parser'
import { ref } from 'vue'
import { depositError, fixedDepositBounds, listingPaymentPayload, listingPaymentSettings, paymentExample, websiteCommissionRate } from '../src/lib/listingPayments.js'
import { missingPricingSetup, pricingSetupGate } from '../src/lib/pricingSetup.js'
import { LISTING_STEPS } from '../src/lib/creationFlow.js'

test('website previews use the shared local rate including zero, independently of marketplace', () => {
  const example = paymentExample(200,20,{site:8.25})
  assert.equal(example.siteDep,16.5)
  assert.equal(example.siteRest,183.5)
  assert.equal(example.fee,40)
  assert.equal(paymentExample(200,20,{site:0}).siteDep,0)
  assert.equal(websiteCommissionRate(24,{site:null}),10)
  assert.equal(websiteCommissionRate(24,{}),10)
})
test('marketplace and website examples identify the correct fee and balance', () => {
  const example = paymentExample(450,20)
  assert.equal(example.fee,90)
  assert.equal(example.share,360)
  assert.equal(example.siteDep,45)
  assert.equal(example.siteRest,405)
  assert.equal(example.siteDep + example.siteRest,450)
  assert.equal(paymentExample(100,0).siteDep,10)
  assert.equal(paymentExample('',20).isReal,false)
})
// Exercise the listing form's actual validation and save boundary with an API
// spy. No real account, consent or payment settings are changed by these tests.
const script = parse(readFileSync(new URL('../src/pages/Listings.vue',import.meta.url),'utf8')).descriptor.scriptSetup.content
const ast = parseJs(script,{sourceType:'module'}).program.body
function actualFunction(name, bindings = {}) {
  const node = ast.find(node => node.type === 'FunctionDeclaration' && node.id.name === name)
  return new Function(...Object.keys(bindings),script.slice(node.start,node.end)+'; return '+name)(...Object.values(bindings))
}
test('pricing recommendations are offered at final save and an explicit skip continues that save', async () => {
  const bindings = { listingSaving:ref(false),listingStep:ref('pricing'),LISTING_STEPS,validateListingSteps:()=>true,
    dynamicPricing:ref(false),groups:ref([]),form:ref({base_price:100}),editingExisting:ref(true),listingDraftKey:()=>1,
    missingPricingSetup,pricingGate:pricingSetupGate(),pricingReminder:ref(null),openSection:ref('pricing'),payChannel:ref('marketplace'),locationIsBookbollOwned:ref(false) }
  actualFunction('selectListingStep',bindings)('review')
  assert.equal(bindings.pricingReminder.value,null)
  await actualFunction('save',bindings)()
  assert.deepEqual(bindings.pricingReminder.value.features,['dynamic','extension'])
  let saved=false
  actualFunction('skipPricingSetup',{...bindings, closePricingReminder:()=>bindings.pricingReminder.value=null, saveAndClose:()=>saved=true})()
  assert.equal(saved,true)
  assert.deepEqual(bindings.pricingGate.missing(['dynamic','extension']),[])
})

test('pricing setup focuses the visible extension field, not its hidden availability duplicate', async () => {
  let focused='',dirty=false,selected=''
  const field=name=>({getClientRects:()=>name==='visible'?[{}]:[],scrollIntoView(){},focus(){focused=name}})
  const bindings={closePricingReminder(){},selectListingStep:step=>selected=step,dynamicPricing:ref(false),toggleExtension(){},markDirty:()=>dirty=true,nextTick:async()=>{},listingBodyEl:ref({querySelectorAll:()=>[field('hidden'),field('visible')]})}
  await actualFunction('setupSuggestedPricing',bindings)('extension')
  assert.equal(selected,'pricing'); assert.equal(focused,'visible'); assert.equal(dirty,true)
})
test('new listings have full online and a shared deposit with cash off', () => {
  assert.deepEqual(listingPaymentSettings(), {
    online_payment_enabled: true, site_online_enabled: true,
    deposit_enabled: true, site_deposit_enabled: true,
    online_deposit_pct: null, site_online_deposit_pct: null,
    deposit_mode: 'percentage', site_deposit_mode: 'percentage',
    cash_on_arrival: false, site_cash_enabled: false, deposit_amount: 0, site_deposit_amount: 0,
  })
})

test('old settings use marketplace, legacy deposit, then website to initialize the shared switch', () => {
  for (const [stored, expected] of [
    [{ deposit_enabled: '0', site_deposit_enabled: true }, false],
    [{ deposit: { enabled: false }, site_deposit_enabled: true }, false],
    [{ site_deposit_enabled: 1 }, true],
    [{ site_deposit_enabled: false }, false],
    [{}, true],
  ]) {
    const result = listingPaymentSettings({ ...stored, online_payment_enabled: false, site_online_enabled: false })
    assert.equal(result.deposit_enabled, expected)
    assert.equal(result.site_deposit_enabled, expected)
    assert.equal(result.online_payment_enabled, true)
    assert.equal(result.site_online_enabled, true)
  }
})

test('providers change both deposit switches at once and retain read-only cash grants', () => {
  const pay = ref(listingPaymentSettings({ cash_on_arrival: true, site_cash_enabled: false }))
  let dirty = 0
  const change = actualFunction('updatePaymentMethod', { pay, isSuperAdmin: ref(false), markDirty: () => dirty++ })
  change('deposit_enabled', false)
  change('cash_on_arrival', false)
  change('site_cash_enabled', true)
  change('online_payment_enabled', false)
  assert.equal(dirty, 1)
  assert.deepEqual(listingPaymentPayload(pay.value, false), {
    online_deposit_pct: null, site_online_deposit_pct: null,
    deposit_mode: 'percentage', site_deposit_mode: 'percentage',
    deposit_amount: 0, site_deposit_amount: 0,
    online_payment_enabled: true, site_online_enabled: true, deposit_enabled: false, site_deposit_enabled: false,
  })
  assert.equal(pay.value.cash_on_arrival, true)
  assert.equal(pay.value.site_cash_enabled, false)
})

test('superadmin can independently grant, revoke and reopen either cash option without changing fixed deposits', () => {
  const pay = ref(listingPaymentSettings({ deposit: { amount: 100 }, deposit_amount: 99, site_deposit_amount: 60 }))
  const change = actualFunction('updatePaymentMethod', { pay, isSuperAdmin: ref(true), markDirty: () => {} })
  for (const [marketplace, site] of [[false,true],[true,true],[true,false],[false,false]]) {
    change('cash_on_arrival', marketplace)
    change('site_cash_enabled', site)
    const reopened = listingPaymentSettings(listingPaymentPayload(pay.value, true))
    assert.equal(reopened.cash_on_arrival, marketplace)
    assert.equal(reopened.site_cash_enabled, site)
    assert.equal(reopened.deposit_amount, 100)
    assert.equal(reopened.site_deposit_amount, 60)
  }
})

test('provider draft restores preserve current grants and fees from the server', () => {
  const pay = ref(listingPaymentSettings({ deposit_amount: 67, site_cash_enabled: true }))
  const form = ref({location_id: 7, commission_rate: 15, website_commission_rate: 11, offline_commission_rate: 0})
  const restore = actualFunction('applyListingDraft', {
    pay, form, isSuperAdmin: ref(false), canChooseOnline: ref(false), listingPaymentSettings, syncSlotModeFromForm() {}, prevLocationId: ref(''),
  })
  restore({ form: {commission_rate: 0, offline_commission_rate: 4, name: 'Restored title'}, pay: {deposit_enabled: false, site_cash_enabled: false, deposit_amount: 0} })
  assert.deepEqual(form.value, {location_id: 7, commission_rate: 15, website_commission_rate: 11, offline_commission_rate: 0, name: 'Restored title'})
  assert.deepEqual([pay.value.site_deposit_enabled, pay.value.site_cash_enabled, pay.value.deposit_amount], [false,true,0])
})

test('opening a new listing checks its sole or preset venue and leaves multiple venues for selection', async () => {
  for (const [venues,preset,expected] of [[[21],null,21],[[21,22],22,22],[[21,22],null,'']]) {
    const checks = []
    const bindings = {
      hasUsableLocation:ref(true),needLocationModal:ref(false),
      pricingGate:{reset:()=>{}},closePricingReminder:()=>{},
      listingFormLocations:ref(venues.map(id=>({id}))),listingStep:ref(''),editing:ref({id:59}),editingExisting:ref(true),
      contentUnderReview:ref(false),form:ref({}),prevLocationId:ref(''),hours:ref([]),groups:ref([]),cells:ref([]),
      pattern:ref(''),dynamicPricing:ref(false),pay:ref({}),connectedAddons:ref([]),connectedResources:ref([]),
      locationHours:ref([]),openSection:ref(''),payChannel:ref(''),listingTriedSave:ref(false),listingSaveError:ref(''),view:ref('list'),
      defaultForm:actualFunction('defaultForm'),listingPaymentSettings,
      defaultHours:()=>[],hoursFromLocation:()=>[],syncFixedFromTimes:()=>{},syncSlotModeFromForm:()=>{},loadLocationHours:async id=>checks.push(id),
      clearDirty:()=>{},offerListingDraft:async()=>{},registerDraftSaver:()=>{},
    }
    await actualFunction('openNewListingForm',bindings)(preset)
    assert.equal(bindings.form.value.location_id,expected)
    assert.deepEqual(checks, expected ? [expected] : [])
    assert.equal(bindings.pay.value.site_deposit_enabled,true)
    assert.equal(bindings.view.value,'editor')
  }
})

test('fixed marketplace deposit survives preview without altering online or website percentage splits', () => {
 const ex=paymentExample(350,15,{site:10},100)
 assert.equal(ex.marketplaceDeposit,100); assert.equal(ex.marketplaceArrival,250)
 assert.equal(ex.fee,52.5); assert.equal(ex.share,297.5)
 assert.equal(ex.siteDep,35); assert.equal(ex.siteRest,315)
 assert.equal(paymentExample(50,15,{site:10},100).marketplaceDeposit,35)
 assert.equal(paymentExample(350,15,{site:10},0).marketplaceDeposit,52.5)
})

test('deposit percentage sets the online amount independently of the commission on each channel', () => {
  const quote = paymentExample(100, 7, {site: 8.5}, 0, 0, 'QAR', 20, 25)
  assert.equal(quote.marketplaceDeposit, 20)
  assert.equal(quote.marketplaceArrival, 80)
  assert.equal(quote.fee, 7)
  assert.equal(quote.siteDep, 25)
  assert.equal(quote.siteRest, 75)
  assert.equal(quote.siteFee, 8.5)
  const bounded = paymentExample(100, 7, {site: 8.5}, 0, 0, 'QAR', 1, 110)
  assert.equal(bounded.marketplaceDeposit, 7)
  assert.equal(bounded.siteRest, 30)
})

test('website fixed deposit is independent from marketplace and full-online fees', () => {
 const ex=paymentExample(350,15,{site:10},100,60)
 assert.equal(ex.siteDep,60); assert.equal(ex.siteRest,290)
 assert.equal(ex.siteFee,35); assert.equal(ex.siteShare,315)
 assert.equal(ex.marketplaceDeposit,100); assert.equal(ex.marketplaceArrival,250)
 assert.equal(paymentExample(40,15,{site:10},100,60).siteDep,28)
 assert.equal(paymentExample(350,15,{site:10},100,0).siteDep,35)
})

test('fee examples round once in the currency minor unit and add back to the booking price', () => {
  const kwd = paymentExample(10.05, 10, {site: 10}, 0, 0, 'KWD')
  assert.equal(kwd.siteFee, 1.005)
  assert.equal(kwd.siteRest, 9.045)
  assert.equal(paymentExample(15,10,{},0,0,'JPY').marketplaceDeposit, 2)
  assert.equal(paymentExample(10.05,10,{},0,0,'QAR').marketplaceDeposit, 1.01)
})

test('the listing save boundary uses the permission-aware payload and omits per-channel full payment toggles', () => {
  const save = ast.find(node => node.type === 'FunctionDeclaration' && node.id.name === 'save')
  const body = save.body.body.flatMap(node => node.declarations || []).find(node => node.id?.name === 'body')
  const payment = body.init.properties.find(prop => prop.key?.name === 'payment').value
  const write = new Function('pay','isSuperAdmin','listingPaymentPayload','return ' + script.slice(payment.start,payment.end))
  const example = ref({cash_on_arrival: true, site_cash_enabled: true, deposit_amount: 9, site_deposit_amount: 5, online_payment_enabled: false})
  assert.equal(write(example, ref(true), listingPaymentPayload).site_deposit_amount, 5)
  const provider = write(example, ref(false), listingPaymentPayload)
  assert.equal(provider.online_payment_enabled, true)
  assert.equal(provider.deposit_amount, 9)
  assert.equal(provider.site_deposit_amount, 5)
  for (const key of ['cash_on_arrival','site_cash_enabled']) assert.equal(key in provider, false)
})

test('deposit limits use the listing currency and the channel fee', () => {
  assert.deepEqual(fixedDepositBounds(10.01, 7, 'QAR'), {min: 0.71, max: 7, step: 0.01})
  assert.deepEqual(fixedDepositBounds(10.01, 7, 'KWD'), {min: 0.701, max: 7.007, step: 0.001})
  assert.deepEqual(fixedDepositBounds(101, 7, 'JPY'), {min: 8, max: 70, step: 1})
  const pay = listingPaymentSettings({deposit_amount: 70, site_online_deposit_pct: 15})
  assert.equal(depositError(pay, '', 100, 7, 'QAR'), '')
  assert.match(depositError(pay, 'site_', 100, 16, 'QAR'), /16%/)
  assert.match(depositError({...pay, deposit_amount:70.01}, '', 100, 7, 'QAR'), /70/)
  const changed = listingPaymentPayload({...pay, deposit_mode:'percentage', online_deposit_pct:42}, false)
  assert.equal(changed.deposit_amount, 0)
  assert.equal(changed.online_deposit_pct, 42)
})

test('only an authorized editor can switch off full online payment without changing deposit or cash', () => {
  const pay = ref(listingPaymentSettings())
  const canChooseOnline = ref(false)
  const change = actualFunction('updatePaymentMethod', { pay, canChooseOnline, isSuperAdmin: ref(false), markDirty() {} })
  change('full_online_disabled', true)
  assert.ok(!pay.value.full_online_disabled)
  canChooseOnline.value = true
  change('full_online_disabled', true)
  assert.equal(listingPaymentSettings(pay.value).full_online_disabled, true)
  assert.equal(pay.value.deposit_enabled, true)
  assert.equal(pay.value.cash_on_arrival, false)
  change('full_online_disabled', false)
  assert.ok(!listingPaymentSettings(pay.value).full_online_disabled)
})
