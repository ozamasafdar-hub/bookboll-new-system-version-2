import test from 'node:test'
import assert from 'node:assert/strict'
import * as vue from 'vue'
import { setupComponent } from './helpers/componentSetup.mjs'

const incomplete = { ready: false, missing: ['waba_id'], delivery_enabled: false }
const complete = { ready: true, missing: [], delivery_enabled: false }
const setup = { path: '/whatsapp', query: { view: 'setup', intent: 'campaign' } }
const audience = { path: '/customers', query: { campaign: 'whatsapp' } }
const tick = () => new Promise(resolve => setImmediate(resolve))

function mount(t, { owner = 25, query = {}, mayCreate = true, saved = incomplete, read, settingsError } = {}) {
  const routes = [], actions = []
  const route = vue.reactive({ path: '/whatsapp', fullPath: '/whatsapp', query })
  const router = { currentRoute: vue.ref(route), push: async target => { routes.push(target) } }
  let persisted = saved
  const wa = {
    webhookCallbackUrl: () => '', blankWhatsappConfig: () => ({}),
    readWhatsappSettings: async () => settingsError ? {error: settingsError} : {config:{}, readiness:persisted},
    loadWaCampaignReadiness: async () => { actions.push('read'); return read ? read() : persisted },
    saveWhatsappConfig: async (_owner, cfg) => { actions.push('save'); persisted = complete; return {config:cfg, readiness:persisted} },
    invokeWhatsapp: async ({action}) => { actions.push(action); return {ok:false} },
  }
  const component = setupComponent('../pages/WhatsApp', {}, {
    vue: { ...vue, onBeforeUnmount() {} }, 'vue-router': { useRoute: () => route, useRouter: () => router },
    '../lib/currentUser.js': { useCurrentUser: () => ({
      currentOwnerUserId: vue.ref(owner), currentUser: vue.ref({id: 1}), allUsers: vue.ref([]), can: () => mayCreate,
    }) },
    '../lib/permissions.js': {CAP: { MANAGE_CUSTOMERS: 'manage_customers' }}, '../lib/whatsapp.js': wa,
    '../lib/premium.js': {usePremium: () => ({ isPremium: vue.ref(true) })},
  })
  t.after(component.stop)
  return { state: component.state, routes, actions, route }
}

test('new campaign checks the signed-in sender and routes to setup or audience without sending', async t => {
  for (const owner of [null, 25]) {
    for (const [saved, target] of [[complete, audience], [incomplete, setup]]) {
      const { state, routes, actions } = mount(t, {owner, saved})
      await state.newCampaign()
      assert.deepEqual(routes, [target])
      assert.deepEqual(actions, ['read'])
    }
  }
})

test('campaign setup opens the missing step, and saving enables a return to the audience', async t => {
  const {state, routes, actions} = mount(t, {query: setup.query})
  await tick()
  assert.equal(state.openStep.value, 'product')
  assert.deepEqual(state.missingSettings.value, ['WhatsApp Business Account ID'])
  await state.save()
  assert.equal(state.readiness.value.ready, true)
  await state.newCampaign()
  assert.deepEqual(routes, [audience])
  assert.deepEqual(actions, ['save', 'read'])
})

test('an unavailable readiness check stays on the page and can be retried', async t => {
  let failed = true
  const {state, routes} = mount(t, {read: () => failed ? {error:'Unavailable'} : complete})
  await state.newCampaign()
  assert.equal(state.readiness.value.error, 'Unavailable')
  assert.deepEqual(routes, [])
  failed = false
  await state.newCampaign()
  assert.deepEqual(routes, [audience])
})

test('sender setup permission alone cannot open an audience and failed settings cannot be saved', async t => {
  const {state, routes, actions} = mount(t, {mayCreate:false, query:setup.query, settingsError:'Unavailable'})
  await tick()
  await state.newCampaign()
  await state.save()
  assert.equal(state.settingsError.value, 'Unavailable')
  assert.deepEqual(actions, [])
  assert.deepEqual(routes, [])
})

test('campaign setup never processes a waiting queue; ordinary template management retains authorized checks', async t => {
  for (const [canManage, ordinary, processes] of [[true, false, false], [false, true, false], [true, true, true]]) {
    let mounted
    const calls = []
    const component = setupComponent('WaTemplateManager', {ownerId:25, canManageCampaigns:canManage, checkQueueOnOpen:ordinary}, {
      vue: {...vue, onMounted: fn => { mounted = fn }, onBeforeUnmount() {}},
      '../lib/whatsapp.js': {
        listWaTemplates: async () => ({ok:true, templates:[]}),
        loadWaQueue: async () => [{id:5,status:'awaiting_approval'}],
        processWaQueue: async () => { calls.push('process'); return {} },
      },
    })
    t.after(component.stop)
    await mounted()
    assert.deepEqual(calls, processes ? ['process'] : [])
  }
})

test('sender review hides secrets, preserves edits and never sends in a delivery-disabled workspace', async t => {
  const {state, actions} = mount(t, {query:{view:'setup'}, saved:complete})
  await tick()
  assert.equal(state.deliveryOff.value, true)
  state.cfg.value.access_token = 'example-value'
  state.showToken.value = true
  await state.selectStep('test')
  assert.equal(state.showToken.value, false)
  assert.equal(state.cfg.value.access_token, 'example-value')
  assert.equal(state.stepMap.value.test.done, false)
  assert.equal(state.reviewFields.value.find(f => f.step === 'token').ok, true)
  assert.ok(!JSON.stringify(state.reviewFields.value).includes('example-value'))
  await state.sendTest()
  assert.deepEqual(actions, [])
  await state.save()
  assert.deepEqual(actions, ['save'])
  assert.equal(state.stepMap.value.test.done, true)
})

test('retrying a campaign check keeps the existing delivery restriction on errors', async t => {
  const {state} = mount(t, {query:{view:'setup'}, read: () => ({error:'Unavailable'})})
  await tick()
  await state.newCampaign()
  assert.equal(state.deliveryOff.value, true)
  assert.equal(state.readiness.value.error, 'Unavailable')
})
