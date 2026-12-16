import {test} from 'node:test'
import * as vue from 'vue'
import {setupComponent} from './helpers/componentSetup.mjs'
import assert from 'node:assert/strict'
import {monthRange,periodRows,sentTotal,bankReady} from '../src/lib/walletPeriods.js'

test('company history filters on request month without shifting the dates by timezone',()=>{
  assert.deepEqual(monthRange('2028-02'),{from:'2028-02-01',to:'2028-02-29'})
  assert.deepEqual(monthRange('2026-12'),{from:'2026-12-01',to:'2026-12-31'})
  assert.deepEqual(monthRange(''),{from:'',to:''})
})
test('provider payout history keeps half-month periods distinct and excludes pending and returned transfers',()=>{
  const rows=[{cycle:'2026-12',period_label:'1–15 Dec',status:'paid',amount_minor:200},
    {cycle:'2026-12',period_label:'16–31 Dec',status:'pending',amount_minor:40},
    {cycle:'2026-12',period_label:'16–31 Dec',status:'paid',amount_minor:120,wise:{status:'return_pending'}},
    {cycle:'2026-11',status:'pending',amount_minor:90,wise:{sent_at:'2026-11-30'}},
    {cycle:'2026-11',status:'paid',amount_minor:60}]
  assert.equal(sentTotal(periodRows(rows,'16–31 Dec')),0)
  assert.equal(sentTotal(periodRows(rows,'1–15 Dec')),200)
  assert.equal(sentTotal(periodRows(rows,'2026-11')),60)
  assert.equal(sentTotal(periodRows(rows,'')),260)
})
test('bank snapshots require a successful check with positive capacity',()=>{
  for(const review of [null,{}, {bank_minor:null,max_debit_minor:400},{bank_minor:30,max_debit_minor:0},{bank_minor:400,max_debit_minor:20,blocked_reason:'Review'}]){
    assert.equal(bankReady(review),false)
  }
  assert.equal(bankReady({bank_minor:400,max_debit_minor:20}),true)
})

test('bank check failure clears prior approval and survives a background ledger refresh',async t=>{
  let fail=false
  const apiFetch=async (path,opts)=>{
    if(path.endsWith('/statement'))return {success:true,data:{entries:{data:[]}}}
    const check=opts.query.check_bank
    if(check && fail==='missing')return {success:true,data:{balances:{available_minor:120},payout_review:{bank_minor:null}}}
    if(check && fail)throw new Error('Unavailable')
    return {success:true,data:{balances:{available_minor:120},payout_review:check?{bank_minor:400,max_debit_minor:120}:{bank_minor:null}}}
  }
  const {state,stop}=setupComponent('../pages/BookbollBalance',{},{
    vue:{...vue,onMounted(){},onUnmounted(){}},
    'vue-router':{useRoute:()=>({query:{}}),useRouter:()=>({})},
    '../lib/currentUser.js':{useCurrentUser:()=>({can:()=>true})},
    '../lib/walletPeriods.js':{bankReady,monthRange},
    '../lib/api.js':{apiFetch},
  })
  t.after(stop)
  await state.checkBank()
  assert.equal(state.readyToPay.value,true)
  fail=true
  await state.checkBank()
  assert.equal(state.readyToPay.value,false)
  assert.equal(state.data.value.payout_review,null)
  await state.load()
  assert.match(state.bankFailure.value,/failed/)
  assert.equal(state.readyToPay.value,false)
  fail='missing'
  await state.reviewCompany()
  await state.load()
  assert.match(state.bankFailure.value,/unavailable/)
  assert.equal(state.readyToPay.value,false)
  fail=false
  await state.reviewCompany()
  assert.equal(state.bankFailure.value,'')
  assert.equal(state.readyToPay.value,true)
  assert.equal(state.banksOpen.value,false)
})
