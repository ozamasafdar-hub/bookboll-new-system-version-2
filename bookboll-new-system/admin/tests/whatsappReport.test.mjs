import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { compileScript, parse } from '@vue/compiler-sfc'
import { parse as parseJs } from '@babel/parser'
import * as vue from 'vue'

const source = readFileSync(new URL('../src/components/WaDeliveryReport.vue', import.meta.url), 'utf8')
let script = compileScript(parse(source).descriptor, { id:'wa-report' }).content
for (const node of parseJs(script, {sourceType:'module'}).program.body.slice().reverse()) {
  if (node.type === 'ImportDeclaration') {
    const locals = node.specifiers.map(s => `const ${s.local.name}=imports[${JSON.stringify(node.source.value)}][${JSON.stringify(s.imported.name)}]`)
    script = script.slice(0,node.start) + locals.join('\n') + script.slice(node.end)
  } else if (node.type === 'ExportDefaultDeclaration') script = script.slice(0,node.start) + 'return ' + script.slice(node.declaration.start)
}
const report = new Function('imports', script)
const success = data => ({success:true,data})
const pagination = {current_page:1, per_page:15, total:200, last_page:14}
const tick = () => new Promise(resolve => setImmediate(resolve))

function mount(t, {view='sends', query={}, read}) {
  const scope = vue.effectScope(), calls = [], route = vue.reactive({path:'/whatsapp',query})
  const navigate = async target => { route.query = target.query }
  function call(name, params) { calls.push([name,params]); return read(name,params) }
  const component = report({
    vue:{...vue,onBeforeUnmount:()=>{}}, 'lucide-vue-next':{},
    'vue-router':{useRoute:()=>route,useRouter:()=>({push:navigate,replace:navigate})},
    '../lib/whatsapp.js':{loadWaCampaigns:q=>call('campaigns',q),loadWaOutbound:q=>call('outbound',q)},
  })
  t.after(()=>scope.stop())
  return {vm:scope.run(()=>component.setup({view},{expose:()=>{}})),calls,route}
}
test('recent sends request a server page and reset to the first page on a status change',async t=>{
  const {vm,calls} = mount(t,{query:{page:'3',per_page:'30'},read:async()=>success({outbound:[{id:11}],pagination})})
  await tick()
  assert.deepEqual(calls[0],['outbound',{page:3,per_page:30}])
  await vm.updateQuery({page:null,status:'failed'}); await tick()
  assert.deepEqual(calls.at(-1),['outbound',{page:1,per_page:30,status:'failed'}])
})
test('a filtered campaign retains its full summary, including unknown legacy audience size',async t=>{
  const campaign = {id:12,historical:true,recipient_count:null,delivery:{total:200,read:90,delivered:130,failed:4,untracked:null}}
  const {vm,calls} = mount(t,{view:'campaigns',query:{campaign:'12',status:'failed'},read:async()=>success({outbound:[],pagination,campaign})})
  await tick()
  assert.deepEqual(calls[0],['outbound',{page:1,per_page:15,campaign_id:'12',status:'failed'}])
  assert.equal(vm.campaign.value.id,12); assert.equal(vm.delivery.value.read,90)
  assert.equal(vm.recipientCount(campaign.recipient_count),'Audience size unavailable')
  assert.equal(vm.reason({error_code:130403}),'The business blocked this recipient.')
  assert.equal(vm.reason({error_code:'131050'}),'The recipient opted out of marketing messages.')
  assert.equal(vm.reason({error_code:131026,error:'Message undeliverable'}),'Message undeliverable')
})
test('campaign list preserves unlinked records separately and stale responses cannot overwrite a new page',async t=>{
  let initial
  const {vm,calls} = mount(t,{view:'campaigns',read:(name,q)=>q.page===1?new Promise(resolve=>{initial=resolve}):success({campaigns:[{id:9}],pagination})})
  await vm.updateQuery({page:2}); await tick()
  initial(success({campaigns:[{id:12}],pagination})); await tick()
  assert.ok(calls.every(([name])=>name==='campaigns'))
  assert.deepEqual(vm.rows.value.map(c=>c.id),[9])
  assert.equal(vm.campaignLink(9).query.list_page,2)
})
test('unavailable campaign details have no message rows or sender-wide fallback',async t=>{
  const {vm,calls} = mount(t,{view:'campaigns',query:{campaign:'12'},read:async()=>({success:false,status:404})})
  await tick()
  assert.equal(vm.error.value,'This campaign is unavailable.')
  assert.deepEqual(vm.rows.value,[]); assert.equal(calls.length,1)
})
test('read rate uses delivered messages and distinguishes zero reads from no delivery data',async t=>{
  const {vm} = mount(t,{view:'campaigns',read:async()=>success({campaigns:[],pagination})})
  await tick()
  assert.equal(vm.readRate({sent:10,delivered:8,read:2}),0.25)
  assert.equal(vm.readRate({delivered:8,read:0}),0)
  assert.equal(vm.rateLabel({delivered:0,read:0}),'—')
  assert.equal(vm.rateLabel({delivered:3,read:null}),'—')
  assert.equal(vm.rateLabel(null),'—')
})
test('campaign drilldown returns to the original page size and position',async t=>{
  const {vm,route} = mount(t,{view:'campaigns',query:{page:'3',per_page:'50'},read:async()=>success({campaigns:[],outbound:[],pagination})})
  await tick()
  route.query = vm.campaignLink(7).query
  await tick()
  assert.equal(vm.campaignId.value,'7')
  assert.equal(vm.page.value,1)
  await vm.updateQuery({page:2,per_page:30,status:'failed'})
  assert.deepEqual(vm.backLink.value,{path:'/whatsapp',query:{view:'campaigns',page:3,per_page:50}})
})
test('masked rows never fall back to the underlying recipient number',async t=>{
  const {vm} = mount(t,{read:async()=>success({outbound:[],pagination})})
  await tick()
  const row={recipient_masked:true,to_number:'private'}
  assert.equal(vm.recipient(row),'Masked')
  assert.equal(vm.recipient({...row,recipient_display:'•• 1234'}),'•• 1234')
  assert.equal(vm.recipient({to_number:'visible'}),'visible')
})
