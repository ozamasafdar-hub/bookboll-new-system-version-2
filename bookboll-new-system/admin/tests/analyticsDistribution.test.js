import test from 'node:test'
import assert from 'node:assert/strict'
import { setupComponent } from './helpers/componentSetup.mjs'
import * as analytics from '../src/lib/serviceAnalytics.js'
import * as report from '../src/lib/paymentReport.js'

function chart(t, slices, currency) {
  const vm = setupComponent('viz/DonutChart', { title:'Test', slices, currency }, {
    '../../lib/serviceAnalytics.js':analytics, '../../lib/paymentReport.js':report,
  })
  t.after(vm.stop)
  return vm
}

test('booking charts use all matching activity, preserve duplicate names and ignore empty catalog rows', t => {
  const vm = setupComponent('BookingComparison', {
    data:{
      venues:[{id:'7',bookings:5},{id:'8',bookings:1}],
      listings:[{id:'2',venue_id:'7',bookings:5},{id:'3',venue_id:'8',bookings:1}],
    },
    listings:[{id:2,name:'Court'},{id:3,name:'Court'},{id:4,name:'Empty'}],
    venues:[{id:7,name:'North'},{id:8,name:'South'}],
  })
  t.after(vm.stop)
  const { listingShares, venueShares, includeEmpty } = vm.state
  assert.deepEqual(listingShares.value.map(r=>[r.label,r.detail,r.value]), [['Court','North',5],['Court','South',1]])
  assert.deepEqual(venueShares.value.map(r=>[r.label,r.value]), [['North',5],['South',1]])
  includeEmpty.value = false
  assert.equal(chart(t, listingShares.value).state.total.value,6)
})

test('venue shares rank positive amounts, separate losses and unavailable amounts, and react to filters', t => {
  const {state,props}=chart(t,[
    {label:'Unassigned',assigned:false,value:900},
    {label:'South',value:-10},{label:'North',value:5},
    {label:'East',value:null},{label:'West',value:25},
  ],'QAR')
  assert.equal(state.total.value,30)
  assert.equal(state.segments.value[0].label,'West')
  assert.equal(state.segments.value[0].percent,'83.3%')
  assert.equal(state.excluded.value.length,3)
  props.slices = [{label:'Test',value:0}]
  assert.equal(state.segments.value.length,0)
  props.slices = [{label:'Only one',value:2}]
  assert.equal(state.segments.value[0].percent,'100%')
})

test('long legends keep the exact total with a full ranking and small segments', t => {
  const { state } = chart(t, [100000,100,90,80,70,60,50,40].map(value=>({label:String(value),value})))
  assert.equal(state.ranked.value.length,8)
  assert.equal(state.segments.value.length,6)
  assert.equal(state.segments.value.at(-1).value,150)
  assert.ok(state.segments.value.every(s=>parseFloat(s.dash)>0))
  assert.equal(state.total.value,100490)
})
