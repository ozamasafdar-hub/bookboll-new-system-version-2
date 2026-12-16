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
