import {test} from 'node:test'
import assert from 'node:assert/strict'
import * as vue from 'vue'
import {setupComponent} from './helpers/componentSetup.mjs'
import * as pool from '../src/lib/creditPool.js'

test('old credit filters keep the original date range and search while advances stay in treasury',()=>{
  const query={movement:'spent',search:'QA-123',from:'2026-01-02',to:'2026-02-10'}
  assert.deepEqual(pool.legacyPoolLink({path:'/bookboll-balance',query}),{path:'/customer-wallets',query:{...query,tab:'pool'},replace:true})
  for(const movement of [undefined,'advance','unknown']){
    assert.equal(pool.legacyPoolLink({path:'/bookboll-balance',query:{movement}}),undefined)
  }
})

test('eligible credit is per source and never includes host earnings, spent or reserved amounts',()=>{
  const entry={source_type:'refund_credit',bank_refund_eligible:true,card_eligible_minor:500,remaining_minor:500,
    uses:[{state:'reserved',amount_minor:100},{state:'spent',amount_minor:600},{state:'returned',amount_minor:200},{state:'refund_pending',amount_minor:20}],
    bank_refunds:[{status:'succeeded',amount_minor:700},{status:'failed',amount_minor:400},{status:'unknown',amount_minor:90}]}
  assert.deepEqual(pool.sourceAmounts(entry),{used:600,checkout:100,cardPending:90,restoredSoon:20,returned:700,eligible:500})
  assert.equal(pool.sourceAmounts({...entry,source_type:'event_earnings'}).eligible,0)
  assert.equal(pool.sourceStatus({...entry,remaining_minor:0}),'Returning to card')
  assert.equal(pool.sourceStatus({remaining_minor:0,bank_refunds:[entry.bank_refunds[0]]}),'Returned to card')
  assert.equal(pool.sourceStatus({remaining_minor:0,uses:[entry.uses[1]]}),'Fully used')
})

test('pool uses a read-only route and preserves filters through pagination and refresh',async t=>{
  const requests=[],links=[]
  const route=vue.reactive({query:{tab:'pool',movement:'spent',from:'2026-12-01',search:'qa'}})
  const {state,stop}=setupComponent('CustomerCreditPool',{},{
    vue:{...vue,onBeforeUnmount(){}},
    'vue-router':{useRoute:()=>route,useRouter:()=>({push:value=>links.push(value)})},
    '../lib/creditPool.js':pool,
    '../lib/api.js':{apiFetch:async(path,options)=>{
      requests.push({path,options})
      return {success:true,data:{difference_minor:0,activity_difference_minor:0}}
    }},
  })
  t.after(stop)
  await vue.nextTick()
  assert.equal(state.matched.value,true)
  state.apply(2)
  assert.equal(links[0].query.page,2)
  assert.equal(links[0].query.search,'qa')
  route.query=links[0].query
  await vue.nextTick()
  await state.reload()
  assert.equal(requests.at(-1).options.query.page,2)
  assert.ok(requests.every(r=>r.path==='/admin/customer-wallets/pool'&&!r.options.method))
  state.data.value.activity_difference_minor=1
  assert.equal(state.matched.value,false)
})
