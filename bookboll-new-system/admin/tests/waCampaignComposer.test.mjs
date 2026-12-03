import test from 'node:test'
import assert from 'node:assert/strict'
import { reactive, ref } from 'vue'
import { setupComponent } from './helpers/componentSetup.mjs'
import { CAP } from '../src/lib/permissions.js'

const ready = { ready: true, missing: [], delivery_enabled: true, is_provider: true }
const approved = { name: 'court_news', language: 'en_US', bodyText: 'Hello {{1}}', varCount: 1, status: 'APPROVED' }
const audience = { selected_count: 2, recipients: [{ id: '2', full_name: 'Sam Example', phone: '97450000000' }], skipped_no_consent: 1, over_limit: 0 }
const tick = () => new Promise(resolve => setImmediate(resolve))

function composer(t, opts = {}) {
  const calls = [], routes = [], premium = ref(opts.premium ?? true)
  const route = reactive({ query: { campaign: 'whatsapp' } })
  let readiness = opts.readiness || ready
  const caps = opts.caps || [CAP.MANAGE_CUSTOMERS]
  const component = setupComponent('../pages/Customers', {}, {
    'vue-router': { useRoute: () => route, useRouter: () => ({ push: url => routes.push(url) }) },
    '../lib/currentUser.js': { useCurrentUser: () => ({
      can: cap => caps.includes(cap), currentUser: ref({ id: 5 }), currentOwnerUserId: ref(7),
      allUsers: ref([]), role: ref('provider_admin'), isSuperAdmin: ref(false), isCountryAdmin: ref(false),
    }) },
    '../lib/jurisdiction.js': { useJurisdiction: () => ({ allowedLocationIds: ref(null) }) },
    '../lib/premium.js': { usePremium: () => ({ isPremium: premium, requirePremium: () => premium.value }) },
    '../lib/permissions.js': { CAP },
    '../lib/emailSender.js': { useProviderSmtp: () => ({}) },
    '../lib/customers.js': { fetchCustomersDashboard: async () => ({ success: true, data: { customers: [] } }) },
    '../lib/customerModal.js': { requestEditCustomerId: ref(null), requestBlockCustomerId: ref(null) },
    '../lib/waCampaignAudience.js': {
      resolveWaAudience: async ids => { calls.push(['audience', [...ids]]); return opts.audience || audience },
      loadWaCampaignTemplates: async () => { calls.push(['templates']); return opts.templates || { ok: true, templates: [approved, { ...approved, status: 'REJECTED' }] } },
    },
    '../lib/whatsapp.js': {
      loadWaCampaignReadiness: async () => { calls.push(['readiness']); return readiness },
      personalizeVariable: (v, c) => v.replace('{name}', c.full_name), renderTemplateBody: (body, vars) => body.replace('{{1}}', vars[0]),
      invokeWhatsapp: async payload => { calls.push(['send', payload]); return { ok: true, sent: 1 } },
      queueWaCampaign: async payload => { calls.push(['queue', payload]); return { row: {id: 71} } },
    },
    '../lib/marketing.js': { recordCampaign: async payload => { calls.push(['record', payload]); return { data: { id: 20 } } } },
  })
  t.after(component.stop)
  return { vm: component.state, calls, routes, setReadiness: value => { readiness = value } }
}

test('direct campaign entry checks its sender, handles read failure and sends managers to the scoped setup', async t => {
  const { vm, calls, routes, setReadiness } = composer(t, { caps: [CAP.MANAGE_CUSTOMERS, CAP.MANAGE_PLATFORM_WEBSITE], readiness: {error: 'Try again'} })
  await tick()
  assert.deepEqual(calls, [['readiness']])
  assert.equal(vm.waReadiness.value.error, 'Try again')
  setReadiness({ ready: false, missing: ['waba_id'] })
  await vm.checkWaSender()
  vm.goToWhatsappSetup()
  assert.deepEqual(routes, [{path:'/whatsapp',query:{view:'setup',intent:'campaign'}}])
  assert.deepEqual(vm.buildCustomerQuery().marketing, ['whatsapp'])
})

test('customer staff can review without settings access and only explicitly send the reviewed consented audience', async t => {
  const { vm, calls, routes } = composer(t)
  await tick()
  vm.goToWhatsappSetup(); assert.deepEqual(routes, [])
  vm.selectedIds.value = new Set(['1','2'])
  vm.customers.value = [{id:'1'}] // selected customer 2 lives on a different directory page
  await vm.openWaDialog()
  assert.deepEqual(vm.waTemplates.value.map(t => t.status), ['APPROVED'])
  vm.pickWaTemplate(vm.waTemplates.value[0])
  assert.equal(vm.waMayReview.value, false)
  vm.waVariables.value=['{name}']
  await vm.sendWaCampaign()
  await vm.reviewWaCampaign()
  assert.equal(vm.waReviewing.value, true)
  assert.deepEqual(calls.filter(c => c[0]==='audience').map(c=>c[1]),[['1','2'],['1','2']])
  assert.ok(!calls.some(([name])=>['send','record','queue'].includes(name)))
  await Promise.all([vm.sendWaCampaign(), vm.sendWaCampaign()])
  assert.equal(vm.waResult.value.campaignId,20)
  const sends = calls.filter(c=>c[0]==='send')
  assert.equal(sends.length,1)
  assert.deepEqual(sends[0][1].recipients,[{customerId:'2',to:'97450000000',variables:['Sam Example']}])
})

test('a delivery lock allows mock-template review but prevents sending or queueing', async t => {
  const { vm, calls } = composer(t, { readiness: { ...ready, delivery_enabled: false }, templates: {ok:true,templates:[{...approved,status:'PENDING'}]} })
  await tick()
  vm.selectedIds.value=new Set(['2'])
  await vm.openWaDialog()
  vm.pickWaTemplate(vm.waTemplates.value[0]); vm.waVariables.value=['Hi']
  await vm.reviewWaCampaign(); await vm.sendWaCampaign()
  assert.equal(vm.waReviewing.value,true)
  assert.ok(!calls.some(([name])=>['send','record','queue'].includes(name)))
})

test('a missing approved template, lost readiness, Free plan or missing permission cannot send', async t => {
  const { vm, calls, setReadiness } = composer(t, { templates: {ok:false,error:'Templates unavailable'} })
  await tick(); vm.selectedIds.value = new Set(['2']); await vm.openWaDialog()
  assert.equal(vm.waMayReview.value,false)
  assert.equal(vm.waTemplatesError.value,'Templates unavailable')
  setReadiness({ready:false,missing:['access_token']})
  await vm.openWaDialog()
  assert.equal(vm.waConfigured.value,false)
  assert.deepEqual(calls.filter(([name])=>name==='templates'),[['templates']])
  for (const opts of [{premium:false},{caps:[]}]) {
    const restricted = composer(t,opts)
    restricted.vm.selectedIds.value = new Set(['2'])
    await restricted.vm.openWaDialog()
    assert.equal(restricted.vm.showWaDialog.value,false)
    assert.deepEqual(restricted.calls,[])
  }
})
