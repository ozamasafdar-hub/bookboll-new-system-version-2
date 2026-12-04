import test from 'node:test'
import assert from 'node:assert/strict'
import { paymentRegisterLocation, paymentViewScope, readPaymentView, writePaymentView } from '../src/lib/paymentViewHistory.js'

function tab() {
  const data = new Map()
  const storage = {getItem:k=>data.get(k),setItem:(k,v)=>data.set(k,v),removeItem:k=>data.delete(k)}
  const history = {state:{current:'/payments',position:3},replaceState(next){this.state=next}}
  return {history,storage}
}
const owner = {id:'1',business_id:'10',owner_user_id:'3',role:'provider_admin'}
test('fee analytics opens the matching register without exposing search criteria in its link',()=>{
  const {storage}=tab(), scope=paymentViewScope({id:'8',role:'admin'})
  const view={filters:{fee_rate:['7'],search:'customer name'},period:'month'}
  const {path,state}=paymentRegisterLocation(scope,'/bookboll-fees',view,storage)
  assert.deepEqual(readPaymentView(scope,path,{state},storage),view)
  assert.doesNotMatch(JSON.stringify({path,state}),/customer name|fee_rate/)
  assert.equal(readPaymentView(paymentViewScope(owner),path,{state},storage),null)
})
test('history stores only an opaque pointer; Back and reload recover private tab filters for the original entry',()=>{
  const {storage,history} = tab(), scope=paymentViewScope(owner), view={filters:{search:'private customer',status:['paid']}}
  writePaymentView(scope,'/payments',view,history,storage)
  const oldEntry={...history.state}
  assert.equal(oldEntry.position,3);assert.doesNotMatch(JSON.stringify(oldEntry),/private customer|paid/)
  assert.deepEqual(readPaymentView(scope,'/payments',history,storage),view)
  assert.equal(readPaymentView(scope,'/payments?booking=3',history,storage),null)
  history.state={current:'/payments',position:4}
  assert.equal(readPaymentView(scope,'/payments',history,storage),null)
  writePaymentView(scope,'/payments',{filters:{search:'second'}},history,storage)
  history.state=oldEntry
  assert.deepEqual(readPaymentView(scope,'/payments',history,storage),view)
})
test('filters cannot move between businesses, providers, support sessions or an anonymous account',()=>{
  const contexts = [
    paymentViewScope({...owner,id:'2'}), paymentViewScope({...owner,business_id:'11'}),
    paymentViewScope({...owner,owner_user_id:'4'}), paymentViewScope({...owner,role:'super_admin'}),
    paymentViewScope(owner,{session_id:'support'}), paymentViewScope(null), paymentViewScope(owner,{invalid:true}),
  ]
  for(const other of contexts) {
    const {storage,history}=tab(), scope=paymentViewScope(owner)
    writePaymentView(scope,'/payments',{filters:{search:'private'}},history,storage)
    assert.equal(readPaymentView(other,'/payments',history,storage),null)
    if(other) assert.equal(readPaymentView(scope,'/payments',history,storage),null)
  }
})
test('an old page cannot save its filters into a new route or into another tab',()=>{
  const {storage,history}=tab(), scope=paymentViewScope(owner)
  history.state.current='/payment-setup'
  assert.equal(writePaymentView(scope,'/payments',{filters:{}},history,storage),null)
  history.state.current='/payments'
  writePaymentView(scope,'/payments',{filters:{search:'query'}},history,storage)
  assert.equal(readPaymentView(scope,'/payments',history,tab().storage),null)
})
