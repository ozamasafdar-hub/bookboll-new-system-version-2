import test from 'node:test'
import assert from 'node:assert/strict'
import { appliedCriteria, filterChoices, reconcileFilterChoices, selectQuickView, quickView, restoreRegisterFilters } from '../src/lib/paymentFilterControls.js'

const base = () => ({ source:[], status:[], scope:'all', allocation_type:[], business_id:[], location_id:[], listing_id:[], program_id:[] })
const data = {
  businesses:[{value:'A',label:'Sports Co'},{value:'B',label:'Club'}],
  venues:[{value:'1',label:'North',business_ids:['A','B']},{value:'2',label:'South',business_ids:['B']}],
  listings:[{value:'10',label:'Pitch',venue_id:'1',business_ids:['A']},{value:'20',label:'Court',venue_id:'2',business_ids:['B']}],
  programs:[{value:'30',label:'Academy',venue_id:'1',business_ids:['A']}],
}

test('changing business retains shared historical venues and removes foreign listings or programs', () => {
  const f = { ...base(),business_id:['B'],location_id:['1','2'],listing_id:['10','20'],program_id:['30'] }
  reconcileFilterChoices(f, data, true, 'business_id')
  assert.deepEqual(f.location_id,['1','2'])
  assert.deepEqual(f.listing_id,['20'])
  assert.deepEqual(f.program_id,[])
  assert.deepEqual(filterChoices(f,data,true).listing_id.map(x=>x.value),['20'])
})
test('new purposes clear incompatible listings while old allocation filters are dropped when a receipt view reopens', () => {
  const f={...base(),source:['subscription'],allocation_type:['membership_online_share','provider_membership_fee'],listing_id:['10'],program_id:['30']}
  reconcileFilterChoices(f,data,true,'source')
  assert.deepEqual(f.listing_id,[])
  assert.deepEqual(f.program_id,['30'])
  f.scope='provider'
  restoreRegisterFilters(f,false)
  assert.deepEqual(f.allocation_type,[])
  assert.equal(f.scope,'all')
})
test('applied criteria retain zero amounts and distinguish each individually removable filter', () => {
  const f={...base(),currency:['QAR'],amount_min:0,collection_kind:['online_full'],refund_for:['provider'],business_id:['A']}
  const chips=appliedCriteria(f,filterChoices(f,data,true))
  assert.deepEqual(chips.map(c=>c.key),['collection_kind','refund_for','business_id','amount_min','currency'])
  assert.ok(chips.some(c=>c.label==='Minimum · 0'))
  assert.ok(chips.some(c=>c.label==='Business · Sports Co'))
})
test('quick filters replace incompatible status and scope while keeping the selected purpose and dates', () => {
  const f={...base(),source:['venue'],scope:'bookboll',status:['paid','cancelled'],from_date:'2026-12-01'}
  selectQuickView(f,'refunded')
  assert.deepEqual(f.status,['refunded','partially_refunded'])
  assert.equal(quickView(f),'refunded')
  selectQuickView(f,'refunded',true)
  assert.deepEqual(f.status,['refunded'])
  assert.equal(f.from_date,'2026-12-01')
  selectQuickView(f,'review')
  assert.deepEqual(f.status,[])
  assert.equal(quickView(f),'review')
  selectQuickView(f,'all')
  assert.deepEqual(f.source,['venue'])
  assert.equal(quickView(f),'all')
})
test('provider options include grouped payment outcomes and offer only their supported scopes', () => {
  const c=filterChoices(base(),data,false)
  assert.deepEqual(c.scope.map(o=>o.value),['all','review'])
  assert.deepEqual(c.status.slice(-3).map(o=>o.label),['Partly collected','Partly refunded','Mixed statuses'])
  assert.ok(!c.collection_kind.some(o=>o.value==='online_deposit'))
  const known = filterChoices(base(), {...data,collection_kinds:['direct','arrival_balance']},false)
  assert.deepEqual(known.collection_kind.map(o=>o.value),['arrival_balance','direct'])
  assert.ok(filterChoices(base(),data,true).collection_kind.some(o=>o.value==='online_deposit'))
})

test('fee choices use the posted method, status, rate and fee types in the fee register', () => {
  const c=filterChoices(base(),{...data,statuses:['posted'],methods:['wallet_system_fee'],fee_rates:['10','4','unrecorded'],fee_types:['offline_membership_fee']},true,true)
  assert.deepEqual(c.status.map(o=>o.label),['Posted to wallet'])
  assert.deepEqual(c.method.map(o=>o.label),['Wallet system fee'])
  assert.deepEqual(c.fee_rate.map(o=>o.label),['4%','10%','Rate unrecorded'])
  assert.deepEqual(c.allocation_type.map(o=>o.label),['Offline membership system fee'])
  const receipts=filterChoices(base(),{...data,statuses:['mixed','paid'],methods:['cash']},true)
  assert.deepEqual(receipts.status.map(o=>o.label),['Mixed statuses','Paid'])
  assert.deepEqual(receipts.allocation_type,[])
})


test('both payment perspectives and analytics expose online collection fees and historical offline fees', () => {
  const expected=['online_collection_fee','booking_platform_fee','membership_platform_fee','retained_refund_fee','event_fee','offline_system_fee'];
  for(const platform of [true,false]) for(const fees of [true,false]) {
    assert.deepEqual(filterChoices(base(),data,platform,fees).fee_kind.map(x=>x.value),expected);
  }
  const f={...base(),fee_kind:['retained_refund_fee']};
  restoreRegisterFilters(f,false);
  assert.deepEqual(f.fee_kind,['retained_refund_fee']);
  assert.ok(appliedCriteria(f,filterChoices(f,data,true)).some(c=>c.label==='Fee type · Retained refund fee'));
});
