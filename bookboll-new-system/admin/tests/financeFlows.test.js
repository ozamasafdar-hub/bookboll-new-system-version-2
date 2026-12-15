import test from 'node:test'
import { setupComponent } from './helpers/componentSetup.mjs'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse, compileScript } from '@vue/compiler-sfc'
import { parse as parseJs } from '@babel/parser'
import * as vue from 'vue'
import * as finance from '../src/lib/finance.js'
import * as permissions from '../src/lib/permissions.js'

function setup(t,file,props={},handler=async()=>({ok:false,message:'Unavailable'})){
  let code=compileScript(parse(readFileSync(new URL(`../src/components/${file}.vue`,import.meta.url),'utf8')).descriptor,{id:'finance-flow'}).content
  for(const node of parseJs(code,{sourceType:'module'}).program.body.slice().reverse()){
    if(node.type==='ImportDeclaration')code=code.slice(0,node.start)+node.specifiers.map(s=>`const ${s.local.name}=imports[${JSON.stringify(node.source.value)}][${JSON.stringify(s.type==='ImportDefaultSpecifier'?'default':s.imported.name)}];`).join('\n')+code.slice(node.end)
    else if(node.type==='ExportDefaultDeclaration')code=code.slice(0,node.start)+'return '+code.slice(node.declaration.start)
  }
  const requests=[],events=[],noop=()=>{}
  const imports=new Proxy({vue:{...vue,onMounted:noop},'../lib/finance.js':finance,'../lib/permissions.js':permissions,'../lib/financeApi.js':{financeRequest:async(path,options={})=>{requests.push({path,...options});return handler(path,options)}}},{get:(o,k)=>o[k] || new Proxy({},{get:()=>noop})})
  const scope=vue.effectScope();t.after(()=>scope.stop())
  const state=scope.run(()=>new Function('imports',code)(imports).setup(vue.reactive(props),{expose:noop,emit:(...args)=>events.push(args)}))
  return {state,requests,events}
}
const options={capabilities:{reports:true,marketing_costs:true},currencies:['QAR'],countries:[{id:1,name:'Qatar'}]}
function transfer(t, handler) {
  const requests = []
  const {state,stop} = setupComponent('VenueTransfer',{venueId:1}, {
    vue:{...vue,onMounted(){}},
    '../lib/api.js':{apiFetch:async(path,{body})=>{
      requests.push({path,body})
      return {success:true,data:await handler(path,body)}
    }},
  })
  t.after(stop)
  state.options.value={businesses:[{id:20,name:'Test club'}],programs:[],transfers:[]}
  state.business.value='20'
  return {state,requests}
}
const review = () => ({preview_token:'review-1',transfer:{status:'review',updated_at:new Date().toISOString()},impact:{blockers:[]}})

test('a venue change requires a review and submits only the reviewed token and retry key',async t=>{
  const {state:s,requests}=transfer(t,path=>path.endsWith('transfer-preview')?review():{transfer:{status:'active'}})
  s.programIds.value=['7']
  await s.confirm()
  assert.equal(requests.length,0)
  await s.preview()
  assert.equal(requests[0].body.arrival_collection,'original_business')
  assert.deepEqual(requests[0].body.program_ids,[7])
  assert.equal(requests[0].body.business_id,20)
  await Promise.all([s.confirm(),s.confirm()])
  assert.equal(requests.length,2)
  assert.equal(requests[1].path,'/admin/venues/1/transfers')
  assert.deepEqual(Object.keys(requests[1].body).sort(),['idempotency_key','preview_token'])
  assert.equal(requests[1].body.preview_token,'review-1')
  assert.ok(requests[1].body.idempotency_key)
  assert.equal(s.review.value.transfer.status,'active')
  assert.equal(s.canConfirm.value,false)
})

test('blocked, expired and incomplete venue reviews never submit',async t=>{
  const {state:s,requests}=transfer(t,()=>assert.fail('no write expected'))
  s.review.value=review()
  s.review.value.impact.blockers.push('Pending checkouts')
  await s.confirm()
  s.review.value=review()
  s.review.value.transfer.updated_at='2000-01-01T00:00:00Z'
  await s.confirm()
  assert.match(s.error.value,/expired/)
  s.review.value=review()
  s.review.value.preview_token=''
  await s.confirm()
  assert.equal(requests.length,0)
})

test('edits discard venue reviews, including a response still in flight',async t=>{
  let resolve
  const {state:s,requests}=transfer(t,()=>new Promise(done=>{resolve=done}))
  const pending=s.preview()
  s.business.value='21'
  resolve(review())
  await pending
  assert.equal(s.review.value,null)
  s.review.value=review()
  s.programIds.value.push('8')
  assert.equal(s.review.value,null)
  s.review.value=review()
  s.when.value='scheduled'
  assert.equal(s.review.value,null)
  await s.confirm()
  assert.equal(requests.length,1)
})

test('business assignment restricts roles to provider roles and invalidates account/role changes',async t=>{
  const {state:s,requests}=setup(t,'BusinessAssignment',{business:{business_id:20}},async(path,{body}={})=>path.endsWith('/assignment-options')?{ok:true,data:{can_assign:true,roles:['super_admin','provider_admin','staff'],candidates:[]}}:{ok:true,data:{preview_token:'test',expires_at:'2099-01-01',business_id:20,user_id:body.user_id,role:body.role,blockers:[],warnings:[]}})
  await s.load();assert.deepEqual(s.roles.value,['provider_admin','staff'])
  s.form.value.user_id=8;s.form.value.role='super_admin';await s.review()
  assert.equal(requests.filter(r=>r.method==='POST').length,0)
  s.form.value.role='staff';await vue.nextTick();await s.review();assert.ok(s.preview.value)
  s.form.value.user_id=9;assert.equal(s.preview.value,null)
})
test('renewal saves a successor and preserves the old contract unless explicitly reused',async t=>{
  const original={id:1,version:1,deal_type:'fixed_rent',monthly_rent:'3100',currency:'QAR',landlord_name:'Example',effective_from:'2026-01-01',effective_to:'2026-12-31',contract_document_id:9,contract_name:'Old contract.pdf'}
  let latest=null
  const {state:s,requests}=setup(t,'VenueCommercial',{venueId:1,currency:'QAR'},async(path,{body}={})=>{
    if(body){latest={...body,id:2,version:2};return {ok:true,data:{agreement:latest}}}
    return {ok:true,data:{can_manage:true,agreement_history_version:2,version:latest?2:1,currencies:['QAR'],current:original,history:latest?[latest]:[]}}
  })
  await s.load();assert.equal(s.editing.value,false);s.startAgreement()
  assert.equal(s.form.value.effective_from,'2027-01-01')
  s.form.value.change_reason='Annual renewal';s.form.value.monthly_rent='3500';await s.save()
  const write=requests.find(row=>row.method==='POST')
  assert.equal(write.body.supersedes_agreement_id,1);assert.equal(write.body.contract_document_id,null)
  assert.equal(write.body.monthly_rent,'3500');assert.equal(original.monthly_rent,'3100')
  assert.equal(s.timeline.value.length,2);assert.match(s.saved.value,/recorded/)
  assert.equal(s.appliedThrough(original),'2026-12-31')
  latest.effective_from='2026-07-01';s.versions.value=[{...latest}]
  assert.equal(s.appliedThrough(original),'2026-06-30')
  assert.equal(original.effective_to,'2026-12-31','contract dates remain immutable when applied terms end earlier')
})
test('old agreement backend cannot silently overwrite terms and failed writes keep the renewal',async t=>{
  const {state:s,requests}=setup(t,'VenueCommercial',{venueId:1,currency:'QAR'})
  await s.load();s.options.value={can_manage:true,version:1};s.startAgreement()
  Object.assign(s.form.value,{landlord_name:'Example',monthly_rent:'3100',effective_from:'2026-10-01'})
  await s.save();assert.equal(requests.some(row=>row.method==='POST'),false)
  s.options.value.agreement_history_version=2;await s.save()
  assert.equal(s.editing.value,true);assert.equal(s.form.value.monthly_rent,'3100');assert.equal(s.dirty.value,true)
})

