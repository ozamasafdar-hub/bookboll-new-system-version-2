import test from 'node:test'
import assert from 'node:assert/strict'
import {nextTick,ref} from 'vue'
import {setupComponent} from './helpers/componentSetup.mjs'
import {CAP} from '../src/lib/permissions.js'
import {reviewComparison,submissionKind,safeReviewUrl,sameReviewValue,reviewText} from '../src/lib/approvalPresentation.js'

function approvals(t, query={}, team=false) {
  const redirects=[], decisions=[]
  const {state,stop}=setupComponent('../pages/Approvals',{},{
    'vue-router': {useRoute:()=>({query}),useRouter:()=>({replace:route=>redirects.push(route)})},
    '../lib/currentUser.js':{useCurrentUser:()=>({currentUser:ref(null),can:cap=>team&&cap===CAP.MANAGE_TEAM})},
    '../lib/permissions.js':{CAP},
    '../lib/approvals.js':{
      fetchApprovalsDashboard:async()=>({success:true,data:{
        items:[{_type:'business',id:'7'},{_type:'listing',id:'7'},{_type:'program',id:'9'}],
        history:[{id:1,entity_type:'business',entity_id:'7',decision:'changes_requested',reviewed:{name:'Club'}}],
      }}),
      approveContent:async(...args)=>decisions.push(args),
    },
  })
  t.after(stop)
  return {state,redirects,decisions}
}

test('business decisions stay read-only in History and out of both active queues',async t=>{
  const {state,decisions}=approvals(t)
  await state.load()
  assert.deepEqual(state.rows.value.map(item=>item._type),['listing','program'])
  assert.equal(state.filterTypes.value.business,undefined)
  assert.equal(state.filterTypes.value.venue,undefined)
  assert.equal(state.attention.value.length,0)
  state.tab.value='history'
  assert.equal(state.filterTypes.value.business,'Business')
  state.type.value='business'
  const row=state.rows.value[0]
  assert.equal(row.readonly,true)
  state.open(row)
  await state.decide('approve')
  assert.deepEqual(decisions,[])
  await nextTick()
  state.tab.value='review'
  await nextTick()
  assert.equal(state.type.value,'')
})

test('old signup links open a permitted directory entry without exposing approval actions',async t=>{
  for(const team of [true,false]){
    const {state,redirects}=approvals(t,{type:'business',review:'7'},team)
    await state.load()
    assert.deepEqual(redirects,[team?{path:'/team/businesses',query:{business:'7'}}:{path:'/approvals'}])
    assert.equal(state.review.value,null)
  }
})

test('new submissions and empty staged objects are not mislabelled as edits',()=>{
  assert.equal(submissionKind({pending_content:{}}),'new')
  assert.equal(submissionKind({previous_snapshot:{name:'Earlier'}}),'resubmission')
  assert.equal(submissionKind({pending_content:{name:'Proposed'}}),'edit')
})
test('staged snapshots show only actual differences, including removed content',()=>{
  const fields=reviewComparison({name:'Court',description:'Old',photos:['/old.png'],pending_content:{name:'Court',description:'',photos:[]}})
  assert.deepEqual(fields.filter(f=>f.changed).map(f=>f.key),['description','photos'])
  assert.equal(fields.find(f=>f.key==='description').before,'Old')
  assert.equal(fields.find(f=>f.key==='description').after,'')
})
test('full resubmissions compare against the earlier snapshot without inventing missing history',()=>{
  const changes=reviewComparison({name:'New',base_price:120,capacity:4,previous_snapshot:{name:'Old',base_price:'100'}}).filter(f=>f.changed)
  assert.deepEqual(changes.map(f=>f.key),['name','base_price'])
  assert.equal(changes[1].before,'100')
})
test('equivalent numeric data and object property order do not produce false changes',()=>{
  assert.equal(sameReviewValue({price:100,name:'Court'},{name:'Court',price:'100'}),true)
  assert.equal(sameReviewValue(false,0),false)
  assert.equal(sameReviewValue(null,''),true)
  assert.equal(sameReviewValue(['Mon','Tue'],['Tue','Mon']),false)
})
test('image and map previews only accept web or local absolute URLs',()=>{
  assert.equal(safeReviewUrl('javascript:alert(1)'),'')
  assert.equal(safeReviewUrl('data:text/html,test'),'')
  assert.equal(safeReviewUrl('//untrusted.example/image.png'),'')
  assert.equal(safeReviewUrl('/storage/example.png'),'/storage/example.png')
  assert.equal(safeReviewUrl('https://example.com/image.png'),'https://example.com/image.png')
})
test('review values preserve zero, disabled values and currency context',()=>{
  assert.equal(reviewText(0,'base_price','QAR'),'QAR 0.00')
  assert.equal(reviewText(false),'Disabled')
  assert.equal(reviewText(60,'slot_duration'),'60 minutes')
  assert.equal(reviewText(null),'Not provided')
})
