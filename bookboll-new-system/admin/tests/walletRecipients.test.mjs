import {test} from 'node:test'
import assert from 'node:assert/strict'
import * as vue from 'vue'
import {setupComponent} from './helpers/componentSetup.mjs'

function picker(t,request,props={}) {
  const component=setupComponent('CompanyPayoutBanks',{request,sandbox:true,wallet:true,canTransfer:true,...props},{vue:{...vue,onMounted(){}}})
  t.after(component.stop)
  return component
}

test('an empty directory offers both routes and checks Wise only on demand', async t=>{
  const calls=[]
  const {state,events}=picker(t,async(path,options)=>{
    calls.push([path,options])
    if(path==='/sandbox-recipients'){
      if(options.query.recipient_id)return {id:8,review:'proof'}
      return options.query.seek?{recipients:[{id:8}]}:{recipients:[],next:3}
    }
    return {banks:options?.method==='POST'?[{id:'bank'}]:[]}
  })
  await state.refresh()
  assert.equal(state.adding.value,false)
  assert.equal(state.directory.value,null)
  await state.browse()
  await state.browse(true)
  assert.deepEqual(calls[2][1].query,{seek:3})
  await state.inspect(state.directory.value[0])
  await state.linkRecipient()
  assert.equal(calls.length,4)
  state.ownership.value=true
  await state.linkRecipient()
  assert.deepEqual(calls.at(-1),['/payout-banks',{method:'POST',body:{recipient_id:8,review:'proof',confirmed:true}}])
  assert.deepEqual(events,[['changed',undefined]])
  assert.equal(state.ownership.value,false)
  assert.equal(state.candidate.value,null)
})

test('a rejected link clears confirmation and requires another review',async t=>{
  const {state,events}=picker(t,async()=>{throw Error('Recipient changed')})
  state.candidate.value={id:2,review:'old'}
  state.ownership.value=true
  await state.linkRecipient()
  assert.equal(state.error.value,'Recipient changed')
  assert.equal(state.candidate.value,null)
  assert.equal(state.ownership.value,false)
  assert.deepEqual(events,[])
})

test('bank management alone cannot initiate a payout',async t=>{
  const calls=[]
  const {state}=picker(t,async path=>calls.push(path),{canTransfer:false})
  await state.prepare({id:1})
  assert.deepEqual(calls,[])
})

test('held requests are distinguished from transfers in progress', t=>{
  const prior=globalThis.localStorage
  globalThis.localStorage={getItem:()=>null}
  t.after(()=>{globalThis.localStorage=prior})
  const {state,stop}=setupComponent('ProviderWalletOverview',{bank:{},wallet:{id:1},balances:{available_minor:-10,awaiting_payout_minor:10,payout_processing_minor:10}})
  t.after(stop)
  assert.equal(state.cards.value[2].label,'Payout on hold')
})

test('the next payout request follows the wallet schedule independently of bank setup and pauses', t=>{
  const prior=globalThis.localStorage
  globalThis.localStorage={getItem:()=>null}
  t.after(()=>{globalThis.localStorage=prior})
  const {state,props,stop}=setupComponent('ProviderWalletOverview',{
    bank:{},wallet:{id:1},balances:{month_end_minor:0,payout_schedule:{
      frequency:'monthly',next_frequency:'twice_monthly',request_date:'2027-01-01'
    }}
  })
  t.after(stop)
  const card=()=>state.cards.value[0]
  assert.equal(card().hint,'Bank details required')
  assert.equal(state.localDate(card().requestDate,true),'1 Jan 2027')
  props.bank.bank_last4='1234'
  props.balances.payout_schedule={frequency:'twice_monthly',request_date:'2027-01-16',paused:true}
  assert.equal(card().hint,'Automatic requests paused')
  assert.equal(state.localDate(card().requestDate,true),'16 Jan 2027')
  props.balances.payout_schedule.paused=false
  assert.equal(card().hint,'')
  assert.equal(card().requestDate,'2027-01-16')
  props.balances.payout_schedule=null
  assert.equal(card().requestDate,undefined)
  assert.equal(card().hint,'Cleared funds')
})

test('payout summary distinguishes debt from pending reservations and excludes uncleared funds',t=>{
  const prior=globalThis.localStorage
  globalThis.localStorage={getItem:()=>null}
  t.after(()=>{globalThis.localStorage=prior})
  const {state,props,stop}=setupComponent('ProviderWalletOverview',{
    bank:{},wallet:{id:2},balances:{available_minor:-4407,owed_minor:4407,month_end_minor:0,under_process_minor:164704}
  },{'../lib/walletDirectory.js':{walletMoney:n=>'AUD '+(n/100).toFixed(2)}})
  t.after(stop)
  assert.equal(state.cleared.value,-4407)
  assert.match(state.payoutNote.value,/AUD 44.07.*repay/)
  props.balances={available_minor:-20,awaiting_payout_minor:250,owed_minor:0,month_end_minor:0}
  assert.equal(state.cleared.value,230)
  assert.match(state.payoutNote.value,/review/)
  props.balances={available_minor:200,awaiting_payout_minor:250,month_end_minor:200,payout_schedule:{minimum_minor:500}}
  assert.equal(state.cleared.value,450)
  assert.match(state.payoutNote.value,/bank account/)
  props.bank.bank_last4='5678'
  assert.match(state.payoutNote.value,/AUD 5.00/)
  props.balances.processing_costs_pending=true
  assert.match(state.payoutNote.value,/processing fees/)
})

function monthlyReport(t,data){
  const {state,stop}=setupComponent('ProviderWalletReport',{wallet:{id:2,timezone:'Asia/Qatar'}},{
    '../lib/currentUser.js':{useCurrentUser:()=>({can:()=>true})},
    '../lib/api.js':{apiFetch:async()=>({success:true,data})}
  })
  t.after(stop)
  return state
}

test('monthly statement uses the same provider summary as the PDF without duplicating fee lines',async t=>{
  const summary={'Total paid by customers':10000,'Bookboll fees':-500,'Fees kept on refunds':-100,'Payment gateway exchange adjustment':-1}
  const state=monthlyReport(t,{lines:{'Bookboll fees':-700,'Fees returned':200},summary,rows:[]})
  await vue.nextTick()
  assert.deepEqual(state.summary.value,Object.entries(summary))
  state.report.value={summary:[],lines:{'Fees returned':100}}
  assert.deepEqual(state.summary.value,[])
})

test('statement search covers all entries and resets when navigating months',async t=>{
  const rows=Array.from({length:55},(_,i)=>({entry:i+1,label:i===54?'Refund':'Customer payments',date:'2026-12-12 12:20'}))
  const state=monthlyReport(t,{rows,lines:{}})
  await vue.nextTick()
  state.limit.value=50
  state.search.value=' #55 '
  await vue.nextTick()
  assert.equal(state.limit.value,25)
  assert.equal(state.entries.value[0].entry,55)
  state.search.value='REFUND'
  assert.equal(state.entries.value.length,1)
  state.search.value='2026-12-12'
  assert.equal(state.entries.value.length,55)
  state.search.value='missing'
  assert.equal(state.entries.value.length,0)
  state.moveMonth(-1)
  await vue.nextTick()
  assert.equal(state.search.value,'')
  assert.equal(state.entries.value.length,55)
})
