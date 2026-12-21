<script setup>
import {ref,computed,watch,nextTick} from 'vue'
import {useRoute,useRouter} from 'vue-router'
import {Inbox,ArrowDownWideNarrow,ArrowUpNarrowWide,ListFilter,ChevronDown,Wallet,Check,X,Search,RefreshCw,ArrowUpRight,ArrowLeft,Building2,MapPin,GraduationCap,CalendarDays,Landmark,TriangleAlert,ShieldCheck,Plus,FilePenLine,History,UserRound,Clock3,MessageSquareText,ChevronRight,Image,Globe,Mail,Phone,RotateCcw} from 'lucide-vue-next'
import {useCurrentUser} from '../lib/currentUser.js'
import {CAP} from '../lib/permissions.js'
import {firstError,fetchApprovalsDashboard,approveContent,requestContentChanges,bulkApproveContent} from '../lib/approvals.js'
import {reviewComparison,submissionKind,submissionLabel,groupLabels} from '../lib/approvalPresentation.js'
import ReviewBanner from '../components/ReviewBanner.vue'
import {walletMoney} from '../lib/walletDirectory.js'
import ApprovalValue from '../components/ApprovalValue.vue'
import {dialogFocus as vDialogFocus} from '../lib/dialogFocus.js'
import {pushToast} from '../lib/toast.js'
const {currentUser,isSuperAdmin,can}=useCurrentUser(),route=useRoute(),router=useRouter()
const items=ref([]),history=ref([]),loading=ref(false),error=ref(''),busy=ref(false),selected=ref([]),review=ref(null),reason=ref(''),reviewTrail=ref([])
const tab=ref('review'),type=ref(''),search=ref(''),detailTab=ref('overview'),requesting=ref(false),noteField=ref(null),reviewBody=ref(null)
const types={business:'Business',venue:'Venue',listing:'Booking listing',program:'Membership listing',payout:'Payout',refund:'Refund review'}
const icons={business:Building2,venue:MapPin,listing:CalendarDays,program:GraduationCap,payout:Landmark,refund:RotateCcw}
const needsRefresh=ref(false)
let request=0
async function load(openFromRoute=true){
  const seq=++request
  loading.value=true
  try{
    const r=await fetchApprovalsDashboard()
    if(seq!==request)return
    if(!r.success)throw Error(firstError(r))
    items.value=(r.data.items||[]).filter(i=>i._type!=='business')
    history.value=r.data.history||[]
    selected.value=[]
    error.value=''
    if(!openFromRoute)return
    const current=review.value
    if(!current||current.readonly)return openRouteReview()
    // A refreshed proposal must be reviewed again. It may already be gone.
    const latest=items.value.find(i=>i._type===current._type&&String(i.id)===String(current.id))
    if(latest)setReview(latest)
    else{
      close()
      pushToast('This submission is no longer awaiting review.','info')
    }
  }catch(e){if(seq===request)error.value=e.message}
  finally{if(seq===request)loading.value=false}
}
watch(()=>currentUser.value?.id,id=>{if(id)load()},{immediate:true})
// Legacy business decisions are available only in History. A venue can still
// have an explicit moderation case, independently of new listing submissions.
const filterTypes=computed(()=>Object.fromEntries(Object.entries(types).filter(([key])=>
  tab.value==='history'||(key!=='business'&&(key!=='venue'||items.value.some(i=>i._type==='venue')))
)))
watch(filterTypes,options=>{if(type.value&&!options[type.value])type.value=''})
const attention=computed(()=>[
  ...items.value.filter(i=>i.readiness?.length),
  ...historyRows.value.filter(h=>h.status==='changes_requested'&&h._type!=='business'),
])
const historyRows=computed(()=>history.value.map(h=>({...h.reviewed,id:`decision-${h.id}`,source_id:h.entity_id,_type:h.entity_type,status:h.decision,reason:h.reason,reviewer_name:h.reviewer_name,decided_at:h.created_at,readonly:true})))
const oldestFirst=ref(false), searchInput=ref(null)
const timestamp = item => item.decided_at || item.submitted_at || item.created_at
const dayFormat = new Intl.DateTimeFormat(undefined,{day:'numeric',month:'short',year:'numeric'})
const timeFormat = new Intl.DateTimeFormat(undefined,{hour:'numeric',minute:'2-digit',timeZoneName:'short'})
function datePart(value) {
  return value&&Number.isFinite(Date.parse(value)) ? dayFormat.format(new Date(value)) : 'Not recorded'
}
function timePart(value) {
  return value&&Number.isFinite(Date.parse(value)) ? timeFormat.format(new Date(value)) : ''
}
function clearFilters() {
  type.value=''
  search.value=''
  searchInput.value?.focus()
}
const rows=computed(()=>{
  const source=tab.value==='history'?historyRows.value:tab.value==='attention'?attention.value:items.value
  const query=search.value.trim().toLowerCase()
  const order=oldestFirst.value?1:-1
  return source.filter(item=>{
    if(type.value&&item._type!==type.value)return false
    return !query || [item.name,item.business_name,item.submitted_by_name,item.reviewer_name,item.pending_content?.name]
      .filter(Boolean).join(' ').toLowerCase().includes(query)
  }).sort((a,b)=>order*((Date.parse(timestamp(a))||0)-(Date.parse(timestamp(b))||0)))
})
function statusIcon(item) {
  if(item.readonly)return item.status==='approved'?Check:MessageSquareText
  if(item._type==='payout')return Clock3
  if(item._type==='refund')return RotateCcw
  return submissionKind(item)==='new'?Plus:FilePenLine
}
const canBulk=i=>['listing','program'].includes(i._type)&&i.approval_status==='approved'&&i.pending_content&&!i.readiness?.length&&!i.readonly
const chosen=computed(()=>rows.value.filter(i=>selected.value.includes(`${i._type}:${i.id}`)&&canBulk(i)))
const comparison=computed(()=>reviewComparison(review.value)),changes=computed(()=>comparison.value.filter(f=>f.changed))
const kind=computed(()=>submissionKind(review.value))
const groups=computed(()=>Object.entries(groupLabels).filter(([key])=>!['photos','website'].includes(key)).map(([key,label])=>({key,label,fields:comparison.value.filter(f=>f.group===key&&((f.after!=null&&f.after!=='')||['name','description'].includes(f.key)))})).filter(g=>g.fields.length))
const photoFields=computed(()=>comparison.value.filter(f=>f.group==='photos'))
const websiteFields=computed(()=>comparison.value.filter(f=>f.group==='website'&&f.after!=null&&f.after!==''))
const detailTabs=computed(()=>[
 ...(kind.value!=='new'?[{id:'changes',label:'Changes',icon:FilePenLine,count:changes.value.length}]:[]),
 {id:'overview',label:'Overview',icon:Building2},
 ...(review.value?._type==='business'?[{id:'business',label:'People & venues',icon:UserRound},{id:'website',label:'Website',icon:Globe}]:[]),
 ...(photoFields.value.length?[{id:'photos',label:'Photos',icon:Image}]:[]),
 {id:'activity',label:'Activity',icon:History},
])
const prerequisites=computed(()=>review.value?.readonly?[]:(review.value?.prerequisites||[]).map(p=>items.value.find(i=>i._type===p.type&&String(i.id)===String(p.id))).filter(Boolean))
const submittedAccount=computed(()=>review.value?.submitted_by_name||review.value?.created_by_account?.name||'Not recorded')
const stampLabel=computed(()=>review.value?.submitted_at?'Submitted':'Created')
function date(value){if(!value)return 'Not recorded';const d=new Date(value);return Number.isNaN(d.getTime())?'Not recorded':d.toLocaleString(undefined,{day:'numeric',month:'short',year:'numeric',hour:'numeric',minute:'2-digit',timeZoneName:'short'})}
function statusLabel(item){return item.readonly?(item.status==='approved'?'Approved':'Changes requested'):item._type==='payout'?(item.status==='processing'?'Processing':'Payout request'):item._type==='refund'?'Refund review':submissionLabel(item)}
function tone(item){return item.readonly?(item.status==='approved'?'success':'warning'):['payout','refund'].includes(item._type)?'warning':submissionKind(item)==='new'?'info':'purple'}
function changedSummary(item){const list=reviewComparison(item).filter(f=>f.changed);return list.length?`${list.length} ${list.length===1?'change':'changes'}: ${list.slice(0,3).map(f=>f.label.toLowerCase()).join(', ')}${list.length>3?'…':''}`:submissionKind(item)==='resubmission'?'Updated submission for another review':''}
function setReview(item){review.value=item;needsRefresh.value=false;detailTab.value=item.readonly?'activity':submissionKind(item)==='new'?'overview':'changes';reason.value='';requesting.value=false;error.value=''}
function open(item){reviewTrail.value=[];setReview(item);if(!item.readonly)router.replace({query:{...route.query,type:item._type,review:item.id}})}
function escapeReview(){if(busy.value)return;if(requesting.value)requesting.value=false;else close()}
watch([detailTab,review],async()=>{await nextTick();reviewBody.value?.scrollTo(0,0)})
function returnToQueue() {
  const query={...route.query}
  delete query.review
  if(type.value)query.type=type.value
  else delete query.type
  router.replace({query})
}
function close(){
  if(busy.value)return
  const fromQueue=review.value?.readonly
  review.value=null
  needsRefresh.value=false
  error.value=''
  requesting.value=false
  if(!fromQueue)returnToQueue()
}
function openRouteReview(){
  const k=String(route.query.type||'')
  if(k==='business'){
    // Old signup alerts can still point here from previously delivered messages.
    const id=route.query.review
    review.value=null
    type.value=''
    if(can(CAP.MANAGE_TEAM))router.replace({path:'/team/businesses',query:typeof id==='string'&&/^[1-9]\d*$/.test(id)?{business:id}:{}})
    else router.replace({path:'/approvals'})
    return
  }
  if(!Object.hasOwn(filterTypes.value,k))return
  // Opening a drawer adds its type to the URL. Keep the user's queue filter intact.
  if(!review.value)type.value=k
  const item=items.value.find(i=>i._type===k&&String(i.id)===String(route.query.review||''))
  if(item?.review_url){router.replace(item.review_url);return}
  if(item&&!(review.value?._type===k&&String(review.value.id)===String(item.id)&&review.value.review_version===item.review_version))setReview(item)
}
watch(()=>[route.query.type,route.query.review],openRouteReview)
function reviewPrerequisite(item){reviewTrail.value.push({_type:review.value._type,id:review.value.id});setReview(item)}
function returnToReview(){const p=reviewTrail.value.pop();const item=p&&items.value.find(i=>i._type===p._type&&String(i.id)===String(p.id));if(item)setReview(item);else close()}
async function requestChanges(){requesting.value=true;error.value='';await nextTick();noteField.value?.focus()}
async function decide(action){
  if(busy.value||loading.value||needsRefresh.value||!review.value||review.value.readonly)return
  if(action==='changes'&&!reason.value.trim()){error.value='Add a note so the business knows what to change.';return}
  busy.value=true
  try{
    const i=review.value
    const r=action==='approve'?await approveContent(i._type,i.id,i.review_version)
      :await requestContentChanges(i._type,i.id,{review_version:i.review_version,admin_note:reason.value.trim()})
    if(!r.success){
      needsRefresh.value=r.status===409||r.status===404
      if(needsRefresh.value)reviewBody.value?.scrollTo(0,0)
      throw Error(r.status===404?'This submission is no longer available.':firstError(r))
    }
    review.value=null
    requesting.value=false
    await load(false)
    if(reviewTrail.value.length)returnToReview()
    else returnToQueue()
    pushToast(action==='approve'?'Submission approved':'Changes requested','success')
  }catch(e){error.value=e.message}
  finally{busy.value=false}
}
async function bulk(){
  if(busy.value||loading.value||!chosen.value.length)return
  busy.value=true
  try{
    const batch=chosen.value.map(i=>({type:i._type,id:String(i.id),review_version:i.review_version}))
    const r=await bulkApproveContent(batch)
    if(!r.success)throw Error(firstError(r))
    selected.value=[]
    await load(false)
    const {count,errors=[]}=r.data
    if(errors.length)error.value=[error.value,...errors].filter(Boolean).join(' ')
    if(!count)pushToast('No updates were approved. Review the latest submissions.','warning')
    else if(count<batch.length)pushToast(`${count} of ${batch.length} updates approved. Review the remaining submissions.`,'warning')
    else pushToast(count===1?'1 update approved':`${count} updates approved`,'success')
  }catch(e){error.value=e.message}
  finally{busy.value=false}
}
</script>
<template>
 <div class="page approval-workspace">
  <ReviewBanner title="Approvals" variant="approvals">
   <nav class="review-tabs" aria-label="Approval queues">
    <button :aria-current="tab==='review'?'page':undefined" @click="tab='review'"><Inbox :size="17"/><b>To review</b><span>{{items.length}}</span></button>
    <button :aria-current="tab==='attention'?'page':undefined" @click="tab='attention'"><TriangleAlert :size="17"/><b>Needs attention</b><span>{{attention.length}}</span></button>
    <button :aria-current="tab==='history'?'page':undefined" @click="tab='history'"><History :size="17"/><b>History</b><span>{{historyRows.length}}</span></button>
   </nav>
  </ReviewBanner>

  <section class="review-list" :aria-busy="loading" aria-label="Submissions">
   <div class="review-tools">
    <div class="review-search">
     <Search :size="17"/>
     <input ref="searchInput" v-model="search" aria-label="Search approvals" placeholder="Search submissions" @keydown.esc="search=''"/>
     <button v-if="search" aria-label="Clear search" @click="search='';searchInput.focus()"><X :size="16"/></button>
    </div>
    <label class="review-filter">
     <ListFilter :size="17"/>
     <select v-model="type" aria-label="Submission type">
      <option value="">All types</option>
      <option v-for="(name,key) in filterTypes" :key="key" :value="key">{{name}}</option>
     </select>
     <ChevronDown :size="15"/>
    </label>
    <button class="review-button secondary review-sort" :title="oldestFirst?'Sort by latest first':'Sort by oldest first'" @click="oldestFirst=!oldestFirst">
     <component :is="oldestFirst?ArrowUpNarrowWide:ArrowDownWideNarrow" :size="17"/>{{oldestFirst?'Oldest first':'Latest first'}}
    </button>
    <button class="review-button secondary review-refresh" aria-label="Refresh" title="Refresh" :disabled="loading||busy" @click="load(false)">
     <RefreshCw :size="17" :class="{spinning:loading}"/><span>Refresh</span>
    </button>
   </div>
   <p v-if="error&&!review" class="review-notice danger" role="alert"><TriangleAlert :size="18"/>{{error}}</p>
   <div v-if="chosen.length" class="review-selection">
    <button aria-label="Clear selection" @click="selected=[]"><X :size="16"/>Clear</button>
    <button class="review-button approve" :disabled="busy||loading" @click="bulk"><Check :size="16"/>Approve {{chosen.length}} selected {{chosen.length===1?'update':'updates'}}</button>
   </div>
   <div class="review-list-caption">
    <div>
     <span aria-live="polite">{{loading?'Refreshing…':rows.length+' '+(tab==='history'?(rows.length===1?'decision':'decisions'):(rows.length===1?'submission':'submissions'))}}</span>
     <button v-if="search||type" class="review-reset" @click="clearFilters">Clear filters</button>
    </div>
    <span>Type &amp; status</span>
    <span>{{tab==='history'?'Reviewed':tab==='attention'?'Date':'Submitted'}}</span>
   </div>
   <div v-if="loading&&!rows.length" class="review-empty" role="status"><RefreshCw :size="27" class="spinning"/>Loading submissions…</div>
   <div v-else-if="error&&!rows.length" class="review-empty">
    <button class="review-button secondary" :disabled="busy" @click="load(false)">Try again</button>
   </div>
   <div v-else-if="!rows.length" class="review-empty">
    <span class="review-empty-icon"><component :is="search||type?Search:tab==='history'?History:ShieldCheck" :size="31"/></span>
    <strong>{{search||type?'No matching submissions':tab==='history'?'No decisions yet':tab==='attention'?'Nothing needs attention':'You’re all caught up'}}</strong>
    <span>{{search||type?'Try a different name or submission type.':tab==='history'?'Completed reviews will appear here.':tab==='attention'?'Issues and change requests will appear here.':'New submissions will appear here.'}}</span>
   </div>
   <article v-for="item in rows" :key="`${item._type}:${item.id}`" class="review-row">
    <div class="review-subject">
     <span class="review-type-icon" :data-type="item._type"><component :is="icons[item._type]||Building2" :size="21"/></span>
     <div class="review-identity">
      <strong>{{item.name}}</strong>
      <p><span v-if="item._type==='payout' && item.currency==='AUD' && item.amount_minor!=null" class="review-amount">{{walletMoney(item.amount_minor,item.currency)}}</span>{{item.business_name||'Bookboll'}}</p>
      <small v-if="item.readiness?.length&&!item.readonly" class="review-warning"><TriangleAlert :size="14"/>{{item.readiness[0]}}</small>
      <p v-else-if="item.readonly&&item.reviewer_name" class="review-by"><UserRound :size="13"/>Reviewed by {{item.reviewer_name}}</p>
      <p v-else-if="changedSummary(item)" class="review-change-summary">{{changedSummary(item)}}</p>
     </div>
    </div>
    <div class="review-row-labels">
     <span>{{types[item._type]}}</span>
     <span class="review-badge" :data-tone="tone(item)">
      <component :is="statusIcon(item)" :size="13"/>{{statusLabel(item)}}
     </span>
    </div>
    <div class="review-row-time" :title="date(timestamp(item))">
     <span>{{datePart(timestamp(item))}}</span>
     <small v-if="timePart(timestamp(item))"><Clock3 :size="12"/>{{timePart(timestamp(item))}}</small>
    </div>
    <div class="review-row-actions">
     <label v-if="canBulk(item)" class="review-select" title="Select for bulk approval">
      <input v-model="selected" type="checkbox" :disabled="busy||loading" :value="`${item._type}:${item.id}`" :aria-label="`Select ${item.name}`"/>
     </label>
     <router-link v-if="item.review_url" :to="item.review_url" class="review-button primary">Review <ArrowUpRight :size="16"/></router-link>
     <button v-else class="review-button primary" :disabled="busy||loading" @click="open(item)">{{item.readonly?'View decision':'Review'}}<ChevronRight :size="16"/></button>
    </div>
   </article>
  </section>
  <footer v-if="isSuperAdmin" class="review-links">
   <router-link to="/payment-setup?payouts=1"><Landmark :size="16"/>Provider payout requests <ArrowUpRight :size="14"/></router-link>
   <router-link to="/bookboll-balance"><Wallet :size="16"/>Bookboll withdrawals <ArrowUpRight :size="14"/></router-link>
  </footer>
  <Teleport to="body"><div v-if="review" class="review-backdrop" @click.self="close"><section v-dialog-focus="escapeReview" role="dialog" aria-modal="true" aria-labelledby="approval-title" class="review-drawer">
   <header><div class="review-title"><span class="review-type-icon" :data-type="review._type"><component :is="icons[review._type]||Building2" :size="23"/></span><div><small>{{types[review._type]}}</small><h2 id="approval-title">{{review.name}}</h2><span class="review-badge" :data-tone="tone(review)"><component :is="statusIcon(review)" :size="13"/>{{statusLabel(review)}}</span></div></div><button class="review-close" aria-label="Close review" :disabled="busy" @click="close"><X :size="21"/></button></header>
   <nav v-if="!requesting" class="review-detail-tabs" aria-label="Review sections"><button v-for="entry in detailTabs" :key="entry.id" :aria-current="detailTab===entry.id?'page':undefined" @click="detailTab=entry.id"><component :is="entry.icon" :size="16"/>{{entry.label}}<span v-if="entry.count!=null">{{entry.count}}</span></button></nav>
   <div ref="reviewBody" class="review-body">
    <button v-if="reviewTrail.length&&!requesting" class="review-back-link" :disabled="busy" @click="returnToReview"><ArrowLeft :size="15"/>Back to {{types[reviewTrail.at(-1)._type].toLowerCase()}} review</button>
    <div v-if="error" class="review-notice danger" role="alert"><span>{{error}}</span><button v-if="needsRefresh" class="review-button secondary" :disabled="loading" @click="load()"><RefreshCw :size="15"/>Refresh submission</button></div>
    <template v-if="requesting"><section class="review-request"><span class="review-request-icon"><MessageSquareText :size="26"/></span><h3>What needs to change?</h3><p>The business will see this note with your decision.</p><label for="review-note">Note for the business <span>Required</span></label><textarea id="review-note" ref="noteField" v-model="reason" maxlength="2000" rows="7" placeholder="Describe the changes needed before this can be approved." :aria-invalid="!!error"/><small>{{reason.length}} / 2,000</small><div class="review-notice info"><ShieldCheck :size="18"/><span>{{kind==='edit'?'The current approved content stays live.':'This submission stays off the marketplace until it is approved.'}}</span></div></section></template>
    <template v-else>
     <section v-if="review.readiness?.length&&!review.readonly" class="review-notice warning"><TriangleAlert :size="19"/><div><strong>Before you approve</strong><p v-for="issue in review.readiness" :key="issue">{{issue}}</p><div v-if="prerequisites.length" class="review-prerequisites"><button v-for="parent in prerequisites" :key="`${parent._type}:${parent.id}`" class="review-button primary" :disabled="busy" @click="reviewPrerequisite(parent)">Review {{types[parent._type].toLowerCase()}}<ChevronRight :size="15"/></button></div></div></section>
     <section class="review-submission"><div><UserRound :size="17"/><div><small>{{review.submitted_by_name?'Submitted by':review.created_by_account?'Created by':'Submitted by'}}</small><strong>{{submittedAccount}}</strong><span v-if="review.created_by_account?.email&&!review.submitted_by_name">{{review.created_by_account.email}}</span></div></div><div><Clock3 :size="17"/><div><small>{{stampLabel}}</small><strong>{{date(review.submitted_at||review.created_at)}}</strong></div></div></section>
     <template v-if="detailTab==='changes'">
      <div class="review-section-heading"><FilePenLine :size="20"/><div><h3>{{changes.length}} {{changes.length===1?'field changed':'fields changed'}}</h3><p>{{kind==='edit'?'Compare the current content with the proposed update.':'Compare the previous submission with this version.'}}</p></div></div>
      <div v-if="kind==='edit'" class="review-notice info"><ShieldCheck :size="18"/><span>The approved content stays live until you approve these changes.</span></div>
      <div v-if="!changes.length" class="review-empty compact">No field differences were recorded for this submission. Review the overview before deciding.</div>
      <article v-for="field in changes" :key="field.key" class="review-diff"><h4>{{field.label}}</h4><div class="review-diff-columns"><section class="review-before"><small>{{kind==='edit'?'Current':'Previous submission'}}</small><ApprovalValue :value="field.before" :field="field.key" :currency="review.currency"/></section><section class="review-after"><small>Proposed</small><ApprovalValue :value="field.after" :field="field.key" :currency="review.currency"/></section></div></article>
     </template>
     <template v-else-if="detailTab==='overview'">
      <section v-for="group in groups" :key="group.key" class="review-detail-section"><h3>{{group.label}}</h3><dl class="review-facts"><template v-for="field in group.fields" :key="field.key"><dt>{{field.label}}<span v-if="field.changed" class="review-changed-dot" title="Proposed change"/></dt><dd><ApprovalValue :value="field.after" :field="field.key" :currency="review.currency"/></dd></template></dl></section>
     </template>
     <template v-else-if="detailTab==='business'">
      <section class="review-detail-section"><h3><UserRound :size="19"/>Business owner</h3><div v-if="review.owner" class="review-person"><strong>{{review.owner.name}}</strong><span v-if="review.owner.email"><Mail :size="15"/>{{review.owner.email}}</span><span v-if="review.owner.phone"><Phone :size="15"/>{{review.owner.phone}}</span><small>Account #{{review.owner.id}}</small></div><p v-else class="review-muted">{{Object.hasOwn(review,'owner')?'No owner account is linked.':'Owner details were not recorded for this decision.'}}</p><p v-if="review.team_count!=null" class="review-muted">{{review.team_count}} active team {{review.team_count===1?'member':'members'}}</p></section>
      <section class="review-detail-section"><h3><MapPin :size="19"/>Venues <span class="review-count">{{review.venues?.length||0}}</span></h3><p v-if="!review.venues?.length" class="review-muted">{{Object.hasOwn(review,'venues')?'No venues added yet.':'Venue details were not recorded for this decision.'}}</p><article v-for="venue in review.venues||[]" :key="venue.id" class="review-venue"><div><strong>{{venue.name}}</strong><p>{{venue.address||venue.location||'Location not provided'}}</p><small>{{venue.listing_count}} booking listings · {{venue.membership_count}} memberships</small></div><span class="review-badge" :data-tone="venue.approval_status==='approved'?'success':'warning'">{{venue.approval_status?.replaceAll('_',' ')||'Not reviewed'}}</span></article></section>
     </template>
     <section v-else-if="detailTab==='website'" class="review-detail-section"><h3><Globe :size="19"/>Website & branding</h3><dl class="review-facts"><template v-for="field in websiteFields" :key="field.key"><dt>{{field.label}}</dt><dd><ApprovalValue :value="field.after" :field="field.key"/></dd></template></dl></section>
     <section v-else-if="detailTab==='photos'" class="review-detail-section"><h3><Image :size="19"/>Submitted images</h3><div v-for="field in photoFields" :key="field.key" class="review-photo-group"><h4>{{field.label}}</h4><ApprovalValue :value="field.after" :field="field.key"/></div></section>
     <section v-else-if="detailTab==='activity'" class="review-detail-section"><h3><History :size="19"/>Review activity</h3><article v-if="review.readonly" class="review-activity"><span class="review-badge" :data-tone="tone(review)">{{statusLabel(review)}}</span><strong>{{review.reviewer_name||'Reviewer not recorded'}}</strong><small>{{date(review.decided_at)}}</small><p>{{review.reason||'Approved as reviewed.'}}</p></article><article class="review-activity"><strong>{{submissionLabel(review)}}</strong><span>{{submittedAccount}}</span><small>{{date(review.submitted_at||review.created_at)}}</small></article><article v-if="review.admin_note" class="review-activity"><strong>Previous review note</strong><p>{{review.admin_note}}</p></article><p class="review-muted">Reference: {{types[review._type]}} #{{review.source_id||review.id}}</p></section>
    </template>
   </div>
   <footer v-if="!review.readonly && !needsRefresh"><template v-if="requesting"><button class="review-button secondary" :disabled="loading||busy" @click="requesting=false;error=''">Back to review</button><button class="review-button request" :disabled="loading||busy||!reason.trim()" @click="decide('changes')"><MessageSquareText :size="17"/>{{busy?'Sending…':'Send request'}}</button></template><template v-else><button class="review-button request" :disabled="loading||busy" @click="requestChanges"><MessageSquareText :size="17"/>Request changes</button><button class="review-button approve" :disabled="loading||busy||!!review.readiness?.length" @click="decide('approve')"><Check :size="18"/>{{busy?'Approving…':kind==='edit'?'Approve update':'Approve'}}</button></template></footer><footer v-else><button class="review-button secondary" @click="close">Done</button></footer>
  </section></div></Teleport>
 </div>
</template>
<style scoped src="./approvals.css"></style>
