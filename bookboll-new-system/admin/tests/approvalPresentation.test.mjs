import test from 'node:test'
import assert from 'node:assert/strict'
import {nextTick,ref} from 'vue'
import {setupComponent} from './helpers/componentSetup.mjs'
import {CAP} from '../src/lib/permissions.js'
import {reviewComparison,submissionKind,safeReviewUrl,sameReviewValue,reviewText} from '../src/lib/approvalPresentation.js'

function approvals(t, query={}, team=false,api={}) {
  const redirects=[], decisions=[], notices=[]
  const {state,stop}=setupComponent('../pages/Approvals',{},{
    'vue-router': {useRoute:()=>({query}),useRouter:()=>({replace:route=>redirects.push(route)})},
    '../lib/currentUser.js':{useCurrentUser:()=>({currentUser:ref(null),can:cap=>team&&cap===CAP.MANAGE_TEAM})},
    '../lib/permissions.js':{CAP},
    '../lib/approvalPresentation.js':{submissionKind,reviewComparison},
    '../lib/toast.js':{pushToast:(text,tone)=>notices.push({text,tone})},
    '../lib/approvals.js':{
      fetchApprovalsDashboard:async()=>({success:true,data:{
        items:[{_type:'business',id:'7'},{_type:'listing',id:'7'},{_type:'program',id:'9'}],
        history:[{id:1,entity_type:'business',entity_id:'7',decision:'changes_requested',reviewed:{name:'Club'}}],
      }}),
      firstError:r=>r.message,
      approveContent:async(...args)=>{decisions.push(args);return {success:true}},
      ...api,
    },
  })
  t.after(stop)
  return {state,redirects,decisions,notices}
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

test('opening and closing an approval preserves the mixed queue and its search', async t=>{
  const query={}
  const {state,redirects}=approvals(t,query)
  await state.load()
  state.search.value='Court'
  state.open(state.items.value[0])
  Object.assign(query,redirects.at(-1).query)
  state.openRouteReview()
  assert.equal(state.type.value,'')
  state.close()
  assert.deepEqual(redirects.at(-1).query,{})
  assert.equal(state.search.value,'Court')
  state.clearFilters()
  assert.equal(state.rows.value.length,2)
})

test('queue sorting uses the submission date, and history opens a read-only decision', async t=>{
  const {state}=approvals(t)
  await state.load()
  state.items.value[0].submitted_at='2026-01-01T13:00:00Z'
  state.items.value[1].submitted_at='2026-01-02T13:00:00Z'
  assert.equal(state.rows.value[0]._type,'program')
  state.oldestFirst.value=true
  assert.equal(state.rows.value[0]._type,'listing')
  state.tab.value='history'
  state.open(state.rows.value[0])
  assert.equal(state.detailTab.value,'activity')
  assert.equal(state.review.value.readonly,true)
})

test('old signup links open a permitted directory entry without exposing approval actions',async t=>{
  for(const team of [true,false]){
    const {state,redirects}=approvals(t,{type:'business',review:'7'},team)
    await state.load()
    assert.deepEqual(redirects,[team?{path:'/team/businesses',query:{business:'7'}}:{path:'/approvals'}])
    assert.equal(state.review.value,null)
  }
})

function update(type,version) {
  return {_type:type,id:type==='listing'?'7':'9',name:'Live',approval_status:'approved',
    pending_content:{name:'Update '+version},review_version:version}
}

for(const type of ['listing','program']){
  test(`${type} refresh requires a new decision on the current proposal`,async t=>{
    const old=update(type,'first'),latest=update(type,'second')
    const items=[old], attempts=[]
    const {state,notices}=approvals(t,{type,review:old.id},false,{
      fetchApprovalsDashboard:async()=>({success:true,data:{items:[...items]}}),
      approveContent:async(kind,id,version)=>{
        attempts.push([kind,id,version])
        if(version!=='second')return {success:false,status:409,message:'The submission changed.'}
        items.length=0
        return {success:true}
      },
    })
    await state.load()
    items[0]=latest
    await state.decide('approve')
    assert.equal(state.needsRefresh.value,true)
    assert.equal(state.error.value,'The submission changed.')
    await state.decide('approve')
    await state.load()
    assert.deepEqual(attempts,[[type,old.id,'first']])
    assert.equal(state.needsRefresh.value,false)
    assert.equal(state.error.value,'')
    assert.equal(state.review.value.pending_content.name,'Update second')
    assert.equal(state.changes.value[0].before,'Live')
    assert.equal(state.changes.value[0].after,'Update second')
    assert.deepEqual(notices,[])
    await state.decide('approve')
    assert.deepEqual(attempts,[[type,old.id,'first'],[type,old.id,'second']])
    assert.equal(state.review.value,null)
    assert.equal(notices[0].tone,'success')
  })
}

test('a completed review closes on refresh without retrying the earlier decision',async t=>{
  const items=[update('listing','earlier')]
  const {state,redirects,notices,decisions}=approvals(t,{type:'listing',review:'7'},false,{
    fetchApprovalsDashboard:async()=>({success:true,data:{items:[...items]}}),
    requestContentChanges:async()=>({success:false,status:409,message:'Already reviewed.'}),
  })
  await state.load()
  items.length=0
  await state.requestChanges()
  state.reason.value='Clarify this'
  await state.decide('changes')
  assert.equal(state.needsRefresh.value,true)
  await state.load()
  assert.equal(state.review.value,null)
  assert.deepEqual(redirects,[{query:{type:'listing'}}])
  assert.equal(notices[0].tone,'info')
  assert.deepEqual(decisions,[])
})

for(const count of [0,1,2]){
  test(`bulk review reports ${count} of 2 approvals without treating stale decisions as successes`,async t=>{
    const rows=[update('listing','old-booking'),update('program','old-membership')]
    const sent=[]
    const {state,notices}=approvals(t,{},false,{
      fetchApprovalsDashboard:async()=>({success:true,data:{items:[...rows]}}),
      bulkApproveContent:async items=>{
        sent.push(...items)
        rows.splice(0,count)
        const errors=rows.map(r=>r._type+' changed')
        return {success:true,data:{count,errors}}
      },
    })
    await state.load()
    state.selected.value=['listing:7','program:9']
    if(count<2)rows[1]=update('program','new-membership')
    if(count===0)rows[0]=update('listing','new-booking')
    await state.bulk()
    assert.deepEqual(sent.map(item=>item.review_version),['old-booking','old-membership'])
    assert.deepEqual(state.selected.value,[])
    assert.equal(state.rows.value.length,2-count)
    assert.equal(notices.length,1)
    assert.equal(notices[0].tone,count===2?'success':'warning')
    assert.match(notices[0].text,[/No updates were approved/,/1 of 2/,/2 updates approved/][count])
    if(count<2){
      assert.match(state.error.value,/program changed/)
      assert.equal(state.rows.value.at(-1).review_version,'new-membership')
    }
  })
}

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
