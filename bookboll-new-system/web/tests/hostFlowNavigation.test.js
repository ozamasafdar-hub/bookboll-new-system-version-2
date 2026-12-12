import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import vm from 'node:vm'

function flow({ loading = false, quote = async () => ({ total:100 }) } = {}) {
  let calls = 0
  const state = {
    pricingVenue:{value:false}, gCourtLoading:{value:loading}, imgUploading:{value:false},
    step:{value:2}, lastStep:{value:5}, f:{value:{max_players:10}},
    err:{value:''}, mediaAttempted:{value:true}, isCustomer:{value:true},
    gCourt:{value:'427'}, gDate:{value:'2026-12-15'},
    gameRange:{value:loading ? null : {start:'09:00',end:'10:00'}},
    quotedVenue:{value:null}, validateStep:()=>true, normTime:s=>s,
    quoteGameVenue:async data=>{ calls++; return quote(data) },
  }
  const source=readFileSync(new URL('../src/customer/pages/HostGame.vue',import.meta.url),'utf8')
  const context=vm.createContext(state)
  vm.runInContext(source.slice(source.indexOf('async function next()'),source.indexOf('// Backing all the way out'))+'\nthis.advance=next',context)
  return {state,advance:context.advance,calls:()=>calls}
}
test('a pending venue load cannot advance or price an incomplete selection',async()=>{
  const f=flow({loading:true});await f.advance();assert.equal(f.calls(),0);assert.equal(f.state.step.value,2);assert.equal(f.state.err.value,'')
})
test('a loaded venue is quoted before advancing to payment setup',async()=>{
  const f=flow({quote:async data=>{assert.equal(data.listing_id,'427');assert.equal(data.max_players,10);return {total:100}}});await f.advance();assert.equal(f.calls(),1);assert.equal(f.state.step.value,3);assert.equal(f.state.quotedVenue.value.total,100);assert.equal(f.state.pricingVenue.value,false)
})
test('a quote failure stays on the step and permits retry',async()=>{
  let fail=true;const f=flow({quote:async()=>{if(fail)throw Error('offline');return {total:100}}});await f.advance();assert.equal(f.state.step.value,2);assert.equal(f.state.pricingVenue.value,false);assert.match(f.state.err.value,/try again/);fail=false;await f.advance();assert.equal(f.state.step.value,3)
})

test('returning from a published checkout clears the unfinished draft prompt',()=>{
  const source=readFileSync(new URL('../src/customer/pages/HostGame.vue',import.meta.url),'utf8').replace(/\r\n/g,'\n')
  const start=source.indexOf('onMounted(() => {\n  if (route.query.published)')
  assert(start>=0)
  const state={route:{query:{published:'test-event',type:'game'},path:'/host-game'},
    published:{value:null},draftAvailable:{value:true},resumedDraft:{value:true},
    clearHostDraft:()=>{},router:{replace:()=>{}},onMounted:fn=>fn()}
  const context=vm.createContext(state)
  vm.runInContext('function discardDraft() { clearHostDraft(); draftAvailable.value = false }\n'+source.slice(start,source.indexOf('onBeforeUnmount',start)),context)
  assert.equal(state.draftAvailable.value,false);assert.equal(state.resumedDraft.value,false);assert.equal(state.published.value.id,'test-event')
})
