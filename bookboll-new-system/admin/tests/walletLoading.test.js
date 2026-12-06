import { test } from 'node:test'
import assert from 'node:assert/strict'
import * as vue from 'vue'
import { setupComponent } from './helpers/componentSetup.mjs'
import * as directory from '../src/lib/walletDirectory.js'
import * as payoutState from '../src/lib/payoutState.js'

const fixture = { can_manage_payouts: true, businesses: [{id:25,name:'One'},{id:30,name:'Two'}],
  wallets: [{id:2,business_id:25,currency:'AUD'},{id:3,business_id:30,currency:'AUD'}], pending_payouts:[], countries:[] }
const flush = async () => { await vue.nextTick(); await new Promise(resolve=>setTimeout(resolve,10)); await vue.nextTick() }
function mount(t, apiFetch, query={business:'25',wallet:'2'}) {
  const route = vue.reactive({query}), cleanup=[]
  const router = { replace:({query})=>{route.query=query}, push:({query})=>{route.query=query} }
  const {state,stop}=setupComponent('../pages/BusinessWallet',{}, {
    vue:{...vue,onMounted(){},onUnmounted(fn){cleanup.push(fn)}},
    'vue-router':{useRoute:()=>route,useRouter:()=>router},
    '../lib/api.js':{apiFetch}, '../lib/walletDirectory.js':directory, '../lib/payoutState.js':payoutState,
  })
  t.after(()=>{cleanup.forEach(fn=>fn());stop()})
  return {page:state,route,router}
}

test('selected wallet loads one scoped index and one statement despite selection watchers',async t=>{
  const calls=[]
  const {page}=mount(t,async(path,options)=>{calls.push({path,...options});return {success:true,data:path.endsWith('/entries')?{entries:{data:[],total:0},balances:{}}:fixture}})
  await page.load(); await flush()
  assert.equal(calls.length,2)
  assert.equal(calls[0].query.business_id,'25')
  assert.equal(calls[1].path,'/admin/business-wallets/2/entries')
  assert.equal(page.walletId.value,'2')
})

test('overlapping statements coalesce and superseded results cannot replace the selected wallet',async t=>{
  const pending=[]
  const {page}=mount(t,(path,options)=>path.endsWith('/entries')?new Promise(resolve=>pending.push({path,options,resolve})):Promise.resolve({success:true,data:fixture}))
  const loading=page.load();await flush()
  const first=page.entries(),same=page.entries()
  assert.equal(first,same);assert.equal(pending.length,1)
  page.filters.value.search='new selection'
  const latest=page.entries();assert.equal(pending.length,2);assert.equal(pending[0].options.signal.aborted,true)
  pending[1].resolve({success:true,data:{entries:{data:[{id:2}]},balances:{}}});await latest
  pending[0].resolve({success:true,data:{entries:{data:[{id:1}]},balances:{}}});await first;await loading
  assert.deepEqual(page.detail.value.entries.data,[{id:2}])
})

test('a directory deep link keeps its requested wallet and booking while loading another business',async t=>{
  const calls=[]
  const {page,router,route}=mount(t,async(path,options)=>{calls.push({path,...options});return {success:true,data:path.endsWith('/entries')?{entries:{data:[],total:0},balances:{}}:{...fixture,wallets:fixture.wallets.filter(w=>!options.query.business_id||String(w.business_id)===options.query.business_id)}}},{})
  await page.load();await flush()
  assert.equal(calls[0].query.directory,1)
  router.push({query:{business:'30',wallet:'3',booking:'99',entry:'7'}});await flush()
  assert.equal(page.businessId.value,'30');assert.equal(page.walletId.value,'3')
  assert.equal(route.query.entry,'7');assert.equal(route.query.booking,'99')
  assert.equal(calls.filter(c=>c.path.endsWith('/entries')).length,1)
  assert.equal(calls.at(-1).query.booking_id,'99')
  assert.equal(calls.at(-1).query.entry_id,'7')
})
