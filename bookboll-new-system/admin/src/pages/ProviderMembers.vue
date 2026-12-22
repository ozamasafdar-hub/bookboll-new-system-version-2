<script setup>
import ReportDrawer from '../components/ReportDrawer.vue'
import { usePremium } from '../lib/premium.js'
import { supportSession } from '../lib/businessSupport.js'
import { tr } from '../lib/noticeLanguage.js'
import MembershipWorkspaceNav from '../components/MembershipWorkspaceNav.vue'
import OperationsBanner from '../components/OperationsBanner.vue'
import { ref, computed, onMounted, watch, nextTick } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Download, Plus, X, Search, RefreshCw, ArrowUpRight, CalendarDays, Wallet, ClipboardCheck, History, UserRound, Check, ChevronRight, CreditCard, ReceiptText, SlidersHorizontal, Link, Clock3, ShieldCheck, ArrowLeft, Banknote, Landmark } from 'lucide-vue-next'
import TransactionCustomer from '../components/TransactionCustomer.vue'
import MemberReceiptLinks from '../components/MemberReceiptLinks.vue'
import MemberAcceptPayment from '../components/MemberAcceptPayment.vue'
import MemberCombinedPayment from '../components/MemberCombinedPayment.vue'
import MemberPaymentTimeout from '../components/MemberPaymentTimeout.vue'
import QRCode from 'qrcode'
import {staffActivity,receiptActivity} from '../lib/memberActivity.js'
import { apiFetch } from '../lib/api.js'
import { firstError } from '../lib/subscriptions.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP } from '../lib/permissions.js'
import PickerSelect from '../components/PickerSelect.vue'
import BusinessPhoneInput from '../components/BusinessPhoneInput.vue'
import { localDate as today, periodLabel, memberCountry, packageEndsOn, passEndsOn, passCancellation, passLabels, passActions } from '../lib/memberSuite.js'
import { businessPhoneError } from '../lib/businessPhone.js'

const { can, isProviderScoped } = useCurrentUser()
const { isPremium, requirePremium } = usePremium()
const canExport = computed(()=>can(CAP.EXPORT_SUBSCRIPTIONS) && !supportSession())
const report = ref(null), applied = ref({})
function openExport(){
  if (!canExport.value || !requirePremium('exports')) return
  const layouts = { members:'One row per member' }
  if (can(CAP.VIEW_PAYMENTS) && can(CAP.EXPORT_PAYMENTS) && can(CAP.ACCEPT_PAYMENTS)) layouts.collections='One row per collection'
  report.value = { layouts, filters:applied.value, rows:rows.value.map(m=>({
    id:m.id,label:m.name || '#'+m.id,detail:[m.program_name,'#'+m.id].filter(Boolean).join(' · ')
  })) }
}
const manage = computed(() => can(CAP.MANAGE_SUBSCRIPTIONS))
const collect = computed(() => manage.value && can(CAP.ACCEPT_PAYMENTS))
const catalog = computed(() => can(CAP.MANAGE_LISTINGS) || can(CAP.MANAGE_PLATFORM_CATALOG))
const route = useRoute(), router = useRouter()
const rows = ref([]), programmes = ref([]), total = ref(0), page = ref(1), last = ref(1)
const loading = ref(false), busy = ref(false), error = ref(''), message = ref('')
const search = ref(''), programme = ref(route.query.program || ''), status = ref(''), paymentStatus = ref('')
const detail = ref(null), tab = ref('profile'), editing = ref(false), form = ref({}), initial = ref(''), discard = ref(false)
const state = ref(null), reason = ref(''), attendance = ref({}), receipt = ref({}), voiding = ref(null)
const onlineLink = ref(''), qr = ref(''), linkCharge = ref(null), collectingId = ref(null)
const combining=ref(false),initialTimeout=ref(0)
const filtersOpen = ref(false)
const filterCount = computed(() => [programme.value, status.value, paymentStatus.value].filter(Boolean).length)
const paymentStep = ref('later'), editorStep = ref(1), accessPolicy = ref('collect_later'), initialAmount = ref(''), initialMethod = ref(''), collectionMode = ref('offline')
const editorSteps = [{title:'Plan',icon:ReceiptText},{title:'Member',icon:UserRound},{title:'Access',icon:CalendarDays},{title:'Payment',icon:CreditCard}]
watch(error, async value => {
  if(value && editing.value){await nextTick();const alert=document.getElementById('member-form-error');alert?.scrollIntoView({block:'nearest'});alert?.focus()}
})
watch(paymentStep, value => {accessPolicy.value=value==='later'?'collect_later':'after_payment'})
function nextEditorStep(){
  error.value=''
  if(editorStep.value===1&&!terms.value){error.value='Choose a membership listing to continue.';return}
  if(editorStep.value===2){
    if(!form.value.name?.trim()){error.value='Enter the member’s full name.';return}
    const invalid=businessPhoneError(form.value.phone,false)||businessPhoneError(form.value.emergency_phone,false)
    if(invalid){error.value=invalid;return}
  }
  editorStep.value++
}

const member = computed(() => detail.value?.member)
const selectedProgram = computed(() => programmes.value.find(p => String(p.id) === String(form.value.program_id)))
const listingChoices = computed(() => programmes.value.map(p => ({value:p.id,label:p.name,sub:p.venue_name,right:p.enrolment_options?.length ? '' : 'Unavailable'})))
const options = computed(() => selectedProgram.value?.enrolment_options || [])
const terms = computed(() => options.value.find(p => (p.payment_option || '') === (form.value.payment_option || '')))
watch(()=>terms.value?.first_amount, value=>{initialAmount.value=value??''})
const canCollectAtEnrolment = computed(() => !!terms.value)
const phoneIso = computed(() => memberCountry(selectedProgram.value?.country_iso))
const fixed = computed(() => terms.value?.access_window === 'fixed')
const start = computed(() => fixed.value ? terms.value.term_starts_on : form.value.starts_on)
const end = computed(() => fixed.value ? terms.value.term_ends_on : terms.value?.package_months
  ? packageEndsOn(start.value, terms.value.package_months) : passEndsOn(start.value, terms.value || {}))
const profilePass = computed(() => member.value?.package_terms || member.value?.access_terms?.access_type==='membership' ? null : member.value?.access_terms)
const showingOptInTrial = computed(() => member.value?.trial_policy === 'expires')
const zoneDay = zone => zone ? new Intl.DateTimeFormat('sv-SE',{timeZone:zone,year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date()) : today()
watch(canCollectAtEnrolment, available => { if (!available) paymentStep.value='later' })
const memberDay = computed(() => zoneDay(member.value?.venue_timezone))
const allowedChanges = computed(() => {
  const m = member.value
  if (!m || m.automatic_contract_id || !manage.value) return {}
  if (profilePass.value) return passActions(m, memberDay.value)
  const open = ['active','paused','upcoming','awaiting_payment'].includes(m.effective_status)
  const flexible = !showingOptInTrial.value && !m.package_terms
  const canPause = !m.offline_listing_terms || m.offline_listing_terms.pause_mode === 'allowed'
  return {
    pause: flexible && canPause && m.effective_status === 'active',
    resume: flexible && (m.offline_listing_terms ? canPause && m.status === 'paused' : m.status !== 'active'),
    cancel: open,
  }
})
const selectedCharge = computed(() => member.value?.charges?.find(c => c.id === collectingId.value && c.balance>0))
const receiptsByCharge = computed(()=>{
  const groups=new Map()
  for(const p of detail.value?.payments||[]){
    if(!groups.has(p.charge_id))groups.set(p.charge_id,[])
    groups.get(p.charge_id).push(p)
  }
  return groups
})
const showCollections = computed(() => collect.value && member.value?.can_collect!==false && !member.value?.automatic_contract_id && !showingOptInTrial.value)
const tabs = [{id:'profile', label:'Membership', icon:UserRound}, {id:'payments',label:'Payments',icon:Wallet},
  {id:'attendance',label:'Attendance',icon:ClipboardCheck}, {id:'activity',label:'Activity',icon:History}]
const paymentMethods = {cheque:'Cheque',cash:'Cash', bank_transfer:'Bank transfer', card_terminal:'Card terminal', other:'Other offline method', stripe:'Online card'}

const date = value => value ? new Date(value.slice(0,10)+'T12:00:00').toLocaleDateString(undefined,{day:'numeric',month:'short',year:'numeric'}) : 'Open-ended'
const money = (n,c) => `${c} ${Number(n || 0).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2})}`
const label = s => ({awaiting_payment:'Awaiting payment',active:'Active',paused:'Paused',cancelled:'Cancelled',upcoming:'Upcoming',expired:'Ended',exhausted:'All visits used',paid:'Paid',overdue:'Overdue',due:'Due',present:'Present',absent:'Absent',excused:'Excused'}[s] || s)
const billing = m => m.automatic_contract_id ? 'Automatic card payments' : m.trial_policy === 'expires' ? 'Free trial' : m.billing_interval === 'once' ? 'One-time payment' : 'Pay each period'
const contractLabel = t => passLabels[t?.access_type] || (t?.package_months ? 'Fixed-term package' : 'Membership')
const lockedDates = m => !!(m.package_terms || m.access_terms || m.offline_listing_terms || m.automatic_contract_id || m.trial_policy)
const classSessions = ref([]), dropIn = ref(false), classLoading = ref(false), classError = ref('')
const sessionMax = computed(() => [memberDay.value, member.value?.ends_on].filter(Boolean).sort()[0])
const weekEnd = computed(() => {
  const day = attendance.value.attended_on
  if (!day) return ''
  const end = new Date(day+'T12:00:00Z')
  end.setUTCDate(end.getUTCDate()+6)
  return [end.toISOString().slice(0,10),member.value?.ends_on].filter(Boolean).sort()[0]
})
const calendarLink = c => ({path:'/membership-calendar',query:{
  program:member.value.program_id, date:c?.held_on || attendance.value.attended_on,
  ...(c ? {class:c.id,member:member.value.id} : {}),
}})
let calendarSequence = 0
async function loadClasses() {
  const sequence = ++calendarSequence
  const day = attendance.value.attended_on, m = member.value
  classSessions.value=[]; dropIn.value=false; classError.value=''; classLoading.value=false
  if (tab.value !== 'attendance' || !m || !day || day < m.starts_on || (m.ends_on && day > m.ends_on)) return
  classLoading.value=true
  try {
    const r=await apiFetch('/admin/membership-calendar',{query:{from:day,to:weekEnd.value,program_id:m.program_id}})
    if (!r.success) throw Error(firstError(r))
    if (sequence===calendarSequence) classSessions.value=r.data.sessions.filter(c=>!c.plan_id || String(c.plan_id)===String(m.plan_id))
  } catch(e) { if(sequence===calendarSequence) classError.value=e.message }
  finally { if(sequence===calendarSequence) classLoading.value=false }
}
watch([tab,()=>member.value?.id,()=>attendance.value.attended_on],loadClasses)
const timeline = computed(() => {
  if (!detail.value) return []
  const history = detail.value.activity.map(a => ({id:'a'+a.id,title:a.action,...staffActivity(a),time:a.created_at,note:activityNote(a)}))
  for (const p of detail.value.payments.filter(p => p.method === 'stripe')) {
    history.push({id:'p'+p.id,title:'Online payment received',...receiptActivity(p),receipt:p.id,time:p.created_at || p.paid_on,note:money(p.amount,member.value.currency)})
  }
  return history.sort((a,b) => String(b.time).replace('T',' ').localeCompare(String(a.time).replace('T',' ')))
})
let loadSequence=0, detailSequence=0
async function load(reset=false) {
  if(reset) page.value=1; const sequence=++loadSequence; loading.value=true; error.value=''
  const filters = {search:search.value,program_id:programme.value||undefined,status:status.value||undefined,payment_status:paymentStatus.value||undefined}
  try {const r=await apiFetch('/admin/provider-members',{query:{...filters,page:page.value}});if(!r.success)throw Error(firstError(r)); if(sequence!==loadSequence)return; applied.value=filters; rows.value=r.data.members; programmes.value=r.data.programs; total.value=r.data.total;last.value=r.data.last_page}
  catch(e){if(sequence===loadSequence)error.value=e.message}finally{if(sequence===loadSequence)loading.value=false}
}
onMounted(load)
watch(()=>[route.query.member,route.query.tab,route.query.receipt],async ([id,section,receiptId])=>{
  if(!/^\d+$/.test(String(id||'')))return
  tab.value=tabs.some(t=>t.id===section)?section:'payments'
  if(await open(id) && receiptId){
    await nextTick()
    document.getElementById('member-receipt-'+receiptId)?.focus()
  }
},{immediate:true})
function dismissMember(){if(busy.value)return;closeMember();if(route.query.member){const q={...route.query};delete q.member;delete q.tab;delete q.receipt;router.replace({query:q})}}
watch(()=>route.query.program,v=>{programme.value=v||'';load(true)})

function clearLink() { onlineLink.value=''; qr.value=''; linkCharge.value=null }
function resetReceipt() {
  receipt.value={request_id:crypto.randomUUID(),timeout_minutes:0,charge_id:'',amount:'',method:'',paid_on:memberDay.value||today(),reference:'',note:''}
}
function closeMember() { if (!busy.value) { ++detailSequence; detail.value=null; message.value=''; clearLink() } }
async function open(id) {
  const sequence=++detailSequence
  clearLink(); collectingId.value=null; combining.value=false; error.value=''
  try {
    const r=await apiFetch(`/admin/provider-members/${id}`)
    if (sequence !== detailSequence) return false
    if (!r.success) throw Error(firstError(r))
    detail.value=r.data
    if((member.value.fulfillment_only && ['payments','activity'].includes(tab.value)) || ((member.value.financial_history_only||member.value.activity_restricted) && tab.value==='activity')) tab.value='profile'
    attendance.value={attended_on:[sessionMax.value,member.value.starts_on].sort().at(-1),session:'Drop-in visit',status:'present',note:''}
    resetReceipt(); state.value=null; voiding.value=null
    return true
  } catch(e) { if(sequence===detailSequence) error.value=e.message; return false }
}
function chooseProgramme(id) {
  if (id !== undefined) form.value.program_id=id
  const choice=options.value[0]
  form.value.payment_option=choice?.payment_option || ''
  form.value.starts_on=zoneDay(choice?.timezone)
}
function edit(m) {
  form.value=m ? {...m} : {enrolment_reference:crypto.randomUUID(),program_id:programme.value||'',name:'',phone:'',email:'',guardian_name:'',emergency_phone:'',starts_on:today(),notes:''}
  if (!m) chooseProgramme()
  editorStep.value=1; paymentStep.value='later'; accessPolicy.value='collect_later'; initialMethod.value=''; initialTimeout.value=0; initialAmount.value=terms.value?.first_amount??''; initial.value=JSON.stringify(form.value); discard.value=false; editing.value=true; error.value='';message.value=''
}
function closeEditor(){if(busy.value)return;if(initial.value!==JSON.stringify(form.value))discard.value=true;else editing.value=false}
async function beginCollection(c, mode='offline'){
  if(busy.value)return false
  const id=member.value.id
  clearLink();error.value='';message.value='';busy.value=true
  try{
    const r=await apiFetch('/admin/provider-members/'+id,{query:{refresh_payments:1}})
    if(!r.success)throw Error(firstError(r))
    if(member.value?.id!==id)return false
    detail.value=r.data
    const current=member.value.charges.find(row=>row.id===c.id)
    if(!current||Number(current.balance)<=0){collectingId.value=null;message.value='Payment already received. Membership payments have been updated.';await load();return false}
    resetReceipt();receipt.value.charge_id=current.id;receipt.value.amount=current.balance;collectionMode.value=mode;collectingId.value=current.id
    return true
  }catch(e){error.value=e.message;return false}finally{busy.value=false}
}
function closeCollection(){if(!busy.value){collectingId.value=null;error.value="";clearLink()}}
async function beginCombined(){
  if(busy.value)return
  busy.value=true;error.value=''
  try{const id=member.value.id;const r=await apiFetch('/admin/provider-members/'+id,{query:{refresh_payments:1}});if(!r.success)throw Error(firstError(r));if(member.value?.id!==id)return;detail.value=r.data;combining.value=true}catch(e){error.value=e.message}finally{busy.value=false}
}
async function mutate(url,body,success,method='POST') {
  if(busy.value)return false;busy.value=true;error.value=''
  try{const r=await apiFetch(url,{method,body});if(!r.success)throw Error(firstError(r));message.value=success;return r}catch(e){error.value=e.message;return false}finally{busy.value=false}
}

async function save() {
  if (busy.value || (!form.value.id && !terms.value)) return
  const invalid=businessPhoneError(form.value.phone,false)||businessPhoneError(form.value.emergency_phone,false)
  if (invalid) {error.value=invalid;return}
  if(!form.value.id && paymentStep.value!=='later' && (!(Number(initialAmount.value)>0)||Number(initialAmount.value)>Number(terms.value.first_amount))){error.value='Enter an amount between 0.01 and the first period total.';return}
  if(!form.value.id && paymentStep.value==='offline'&&!initialMethod.value){error.value='Choose how the payment was received.';return}
  const f=form.value, id=f.id
  const body={program_id:f.program_id,name:f.name,phone:f.phone,email:f.email,guardian_name:f.guardian_name,emergency_phone:f.emergency_phone,notes:f.notes}
  if(id) Object.assign(body,{starts_on:f.starts_on,ends_on:f.ends_on||null,agreed_fee:f.agreed_fee,currency:f.currency})
  else Object.assign(body,{starts_on:start.value,enrolment_reference:f.enrolment_reference,terms_source:'listing',terms_fingerprint:terms.value.fingerprint,payment_option:f.payment_option||null,access_policy:accessPolicy.value})
  const result=await mutate(`/admin/provider-members${id?'/'+id:''}`,body,id?'Member details saved.':'Member enrolled.',id?'PUT':'POST')
  if (!result) {if(!id && error.value.includes('listing has changed')) {const note=error.value;await load();chooseProgramme();error.value=note}return}
  editing.value=false
  tab.value=id || paymentStep.value==='later'?'profile':'payments'
  const [opened]=await Promise.all([open(result.data.member.id),load()])
  if(!opened || id || tab.value!=='payments') return
  const due=member.value.charges.find(c=>c.balance>0)
  if (!due) return
  if(!await beginCollection(due,paymentStep.value==='online'?'online':'offline'))return
  receipt.value.amount=initialAmount.value
  receipt.value.timeout_minutes=initialTimeout.value
  if(paymentStep.value==='online')await paymentLink(selectedCharge.value)
  else if(paymentStep.value==='offline'){receipt.value.method=initialMethod.value;await recordPayment()}
}
async function saveState(){const id=detail.value.member.id;if(await mutate(`/admin/provider-members/${id}/state`,{status:state.value,reason:reason.value},'Membership status updated.')){await open(id);await load()}}
async function recordAttendance() {
  const m=member.value, a=attendance.value
  if (!m.allows_drop_in || !dropIn.value || classLoading.value || classError.value) return
  if(await mutate('/admin/provider-members/'+m.id+'/attendance',a,'Visit recorded.')) {
    dropIn.value=false; await open(m.id); await load()
  }
}
async function paymentLink(charge) {
  clearLink()
  const member=detail.value.member.id
  const r=await mutate(`/admin/provider-members/${member}/online-link`,{charge_id:charge.id,...(!charge.online_link_open?{amount:Number(receipt.value.amount),expected_fee_rate:detail.value.member.fee_rates?.collection,request_id:receipt.value.request_id,timeout_minutes:Number(receipt.value.timeout_minutes||0)}: {})},'Payment link ready.')
  if(!r || detail.value?.member.id!==member)return
  charge.online_link_open=true
  charge.online_link_amount=r.data.amount
  charge.online_link_periods=r.data.period_count
  charge.online_link_expires_at=r.data.expires_at
  charge.online_link_fee_rate=r.data.fee_rate ?? charge.online_link_fee_rate
  onlineLink.value=r.data.url; linkCharge.value=charge.id
  try {
    const image=await QRCode.toDataURL(r.data.qr_url || r.data.url,{scale:6,margin:4})
    if(detail.value?.member.id!==member)return
    if(linkCharge.value !== charge.id) return
    qr.value=image

  } catch {error.value='Could not create the QR code. Try again.'}
}
watch([() => member.value?.id, collectingId, () => selectedCharge.value?.online_link_open], ([id, chargeId, activeLink], _, onCleanup) => {
  if (!id || !chargeId || !activeLink) return
  let active = true, fetching = false
  const timer = setInterval(async () => {
    if (fetching || busy.value || document.hidden) return
    fetching = true
    try {
      const result = await apiFetch('/admin/provider-members/'+id,{query:{refresh_payments:1}})
      if (!active || busy.value || !result.success) return
      const period = result.data.member.charges.find(c => c.id === chargeId)
      if (period && !period.online_link_open) {
        detail.value = result.data
        closeCollection()
        message.value = period.balance > 0 ? 'Payment link closed. Review the remaining balance.' : 'Payment received. Your receipt is ready.'
        await load()
      }
    } finally { fetching = false }
  }, 6000)
  onCleanup(() => { active = false; clearInterval(timer) })
})
async function closeLink(charge) {
  const member=detail.value.member.id
  if(await mutate(`/admin/provider-members/${member}/close-link`,{charge_id:charge.id},'Payment link closed.')){
    if(await open(member)){const due=detail.value.member.charges.find(c=>c.id===charge.id && c.balance>0);if(due)beginCollection(due)}
  }
}
async function copyLink(){try{await navigator.clipboard.writeText(onlineLink.value);message.value='Link copied.'}catch{message.value='Select the payment link to copy it.'}}
async function recordPayment() {
  const id = member.value.id, key = receipt.value.request_id
  const result = await mutate('/admin/provider-members/'+id+'/payments',
    {...receipt.value}, 'Payment received.')
  if (!result || !await open(id)) return
  await load()
  const saved = detail.value?.payments.find(p => p.request_id === key)
  if (saved) {
    message.value = 'Payment received. Receipt #'+saved.id+' is ready.'
    await nextTick()
    document.getElementById('member-receipt-'+saved.id)?.focus()
  }
}
async function voidPayment(){const id=detail.value.member.id;if(await mutate(`/admin/provider-members/${id}/payments/${voiding.value}/void`,{reason:reason.value},'Record voided. No refund was sent.')){await open(id);await load()}}

function activityNote(a) {
  try {
    const d=typeof a.details==='string'?JSON.parse(a.details):a.details||{}
    if (d.reason) return d.reason
    if (d.attended_on || d.date) return [date(d.attended_on || d.date),d.session,label(d.status)].filter(Boolean).join(' · ')
    if (d.amount) return [money(d.amount,member.value.currency),paymentMethods[d.method]].filter(Boolean).join(' · ')
    return d.note || ''
  } catch {return ''}
}
</script>

<template>
  <ReportDrawer v-if="report && canExport" path="/admin/provider-members/export" title="Export members" v-bind="report" @close="report=null"/>
  <div class="page pm-page">
    <OperationsBanner kind="members" title="Membership management" summary="Manage access, attendance and payments.">
      <template v-if="manage" #actions>
        <button type="button" class="btn btn-primary" @click="edit()">
          <Plus :size="17" /> Add member
        </button>
      </template>
    </OperationsBanner>
    <MembershipWorkspaceNav/>
    <p v-if="message && !detail && !editing" role="status" class="pm-success">{{ message }}</p>
    <p v-if="error && !detail && !editing" role="alert" class="pm-error">{{ error }}</p>
    <section class="pm-register">
      <div class="pm-table-head">
          <h2>Member register <span>{{ total }}</span>
        </h2>
        <div class="register-actions">
          <button v-if="canExport" class="btn btn-primary btn-sm report-trigger" :disabled="loading || !!error" @click="openExport">
            <Download :size="15"/>{{ tr('Export','تصدير') }}<small v-if="!isPremium">Premium</small>
          </button>
        <button class="btn btn-secondary btn-sm" :disabled="loading" @click="load()">
          <RefreshCw :size="14"/>Refresh</button>
        </div>
      </div>
      <form class="pm-filters" :class="{expanded:filtersOpen}" @submit.prevent="load(true)">
          <label class="pm-search">Search members<input v-model="search" type="search" placeholder="Name, phone or email…"/>
        </label>
          <button class="btn btn-secondary pm-filter-toggle" type="button" :aria-expanded="filtersOpen" @click="filtersOpen=!filtersOpen"><SlidersHorizontal :size="15"/> Filters{{filterCount ? ' ('+filterCount+')' : ''}}</button>
        <label class="pm-extra-filter">Listing<select v-model="programme" @change="load(true)">
            <option value="">All listings</option>
            <option v-for="p in programmes" :key="p.id" :value="p.id">{{ p.name }} · {{ p.venue_name }}</option>
          </select>
        </label>
          <label class="pm-extra-filter">Status<select v-model="status" @change="load(true)">
            <option value="">All statuses</option>
            <option v-for="s in ['awaiting_payment','active','upcoming','expired','exhausted','paused','cancelled']" :key="s" :value="s">{{ label(s) }}</option>
          </select>
        </label>
          <label class="pm-extra-filter">Balance<select v-model="paymentStatus" @change="load(true)">
            <option value="">All balances</option>
            <option value="due">Payment due</option>
            <option value="overdue">Overdue</option>
            <option value="paid">Nothing to collect</option>
          </select>
        </label>
        <button class="btn btn-secondary" :disabled="loading">
          <Search :size="15"/> Search</button>
        <button v-if="filterCount || search" type="button" class="btn btn-secondary" :disabled="loading" @click="search='';programme='';status='';paymentStatus='';load(true)">Reset</button>
      </form>
      <div class="pm-member-list">
        <table>
          <thead>
            <tr>
              <th scope="col">Member</th>
              <th scope="col">Listing and venue</th>
              <th scope="col">Billing</th>
              <th scope="col">Status</th>
              <th scope="col">Outstanding</th>
              <th scope="col">Actions</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="loading">
              <td colspan="6" class="pm-empty">Loading members…</td>
            </tr>
            <template v-else>
              <tr class="pm-member-row" v-for="m in rows" :key="m.id">
                <td>
                  <button class="pm-link" @click="tab='profile';open(m.id)">{{ m.name }}</button>
                  <small>{{ m.phone || m.email || 'No contact added' }}</small>
                </td>
                  <td data-label="Listing">{{ m.program_name }}<small>{{ m.venue_name }}</small>
                </td>
                <td data-label="Billing"><small v-if="m.fulfillment_only">Previous operator’s contract</small>
                  <small v-else-if="m.financial_history_only">Historical receipts only</small>
                  <strong v-if="!m.fulfillment_only && !m.financial_history_only">{{ money(m.next_amount ?? m.charges?.at(-1)?.amount ?? m.agreed_fee,m.currency) }}</strong>
                  <small v-if="!m.fulfillment_only && !m.financial_history_only">{{ periodLabel(m.billing_interval) }} · {{ billing(m) }}</small>
                    <small v-if="m.access_terms">{{m.package_terms ? 'Fixed term' : passLabels[m.access_terms.access_type]}}<template v-if="m.sessions_remaining!=null"> · {{m.sessions_remaining}} of {{m.access_terms.session_count}} visits left</template>
                  </small>
                  <small>{{ m.next_due_on ? 'Next fee: '+date(m.next_due_on) : m.ends_on ? 'Ends '+date(m.ends_on) : m.automatic_contract_id ? 'Billed by Stripe' : '' }}</small>
                </td>
                <td data-label="Access">
                  <span class="pm-status" :class="m.effective_status">{{ label(m.effective_status) }}</span>
                </td>
                <td data-label="Outstanding">
                  <strong :class="{'pm-overdue':m.overdue>0}">{{m.fulfillment_only||m.financial_history_only?'—':money(Math.max(0,m.balance),m.currency)}}</strong>
                  <small v-if="m.overdue>0">{{ money(m.overdue,m.currency) }} overdue</small>
                  <small v-if="m.balance<0">Credit: {{ money(-m.balance,m.currency) }}</small>
                </td>
                <td>
                  <div class="pm-row-actions">
                    <button v-if="collect&&m.can_collect!==false&&!m.automatic_contract_id&&!m.trial_policy&&m.balance>0" class="btn btn-primary btn-sm" @click="tab='payments';open(m.id)">Collect payment</button>
                    <button class="btn btn-secondary btn-sm" @click="tab='profile';open(m.id)">Open</button>
                    <button v-if="manage && !m.history_readonly && m.effective_status==='active'" class="btn btn-secondary btn-sm" :disabled="busy" @click="tab='attendance';open(m.id)">
                      <Check :size="14"/> Attendance</button>
                  </div>
                </td>
              </tr>
              <tr v-if="!rows.length">
                <td colspan="6" class="pm-empty">
                  <h2>{{ search||programme||status||paymentStatus?'No matching members':'Start your member register' }}</h2>
                  <p>{{ search||programme||status||paymentStatus ? 'Try another search or adjust the filters.' : 'Online signups appear here. Add an offline member for a customer who enrols directly with your team.' }}</p>
                  <button v-if="manage" class="btn btn-primary" @click="edit()">Add member</button>
                </td>
              </tr>
            </template>
          </tbody>
        </table>
      </div>
      <footer class="pm-pagination">
        <span>Page {{ page }} of {{ last }}</span>
        <button class="btn btn-secondary btn-sm" :disabled="page<=1||loading" @click="page--;load()">Previous</button>
        <button class="btn btn-secondary btn-sm" :disabled="page>=last||loading" @click="page++;load()">Next</button>
      </footer>
    </section>
    <Teleport to="body">

      <div v-if="detail && !editing" class="pm-overlay" @click.self="dismissMember">
        <section class="pm-drawer" role="dialog" aria-modal="true" aria-labelledby="member-title" v-dialog="dismissMember">
          <header>
            <div>
              <h2 id="member-title">{{member.name}}</h2>
              <p>{{member.program_name}} · {{member.venue_name}}</p>
            </div>
            <button class="btn btn-secondary btn-icon" aria-label="Close member" :disabled="busy" @click="dismissMember">
              <X :size="18"/>
            </button>
          </header>
          <nav class="pm-tabs" aria-label="Member details">
            <button v-for="t in tabs.filter(t=>(!member.fulfillment_only||['profile','attendance'].includes(t.id))&&(!(member.financial_history_only||member.activity_restricted)||t.id!=='activity'))" :key="t.id" :aria-current="tab===t.id?'page':undefined" @click="tab=t.id">
              <component :is="t.icon" :size="16"/>{{t.label}}</button>
          </nav>
          <div class="pm-body">
            <p v-if="error" role="alert" class="pm-error">{{error}}</p>
            <p v-if="message" role="status" class="pm-success">{{message}}</p>
            <template v-if="tab==='profile'"><p v-if="member.fulfillment_only" class="pm-notice">This membership keeps its original financial agreement. You can manage its class attendance.</p><p v-else-if="member.history_readonly" class="pm-notice">Financial history for your existing contract. The new operator manages class attendance.</p>
              <TransactionCustomer :record="detail.contact" member-profile/>
              <div class="pm-section-title">
                <h3>Membership details</h3>
                <button v-if="manage && !member.history_readonly && !member.fulfillment_only" class="btn btn-primary btn-sm" @click="edit(member)">Edit member</button>
              </div>
              <div class="pm-summary pm-profile-summary">
                <div class="pm-section-title"><h4>Access period</h4><span class="pm-status" :class="member.effective_status">{{label(member.effective_status)}}</span></div>
                <dl class="pm-facts">
                  <div>
                    <dt>Starts</dt>
                    <dd>{{date(member.starts_on)}}</dd>
                  </div>
                  <div>
                    <dt>{{showingOptInTrial?'Last free day':'Access through'}}</dt>
                    <dd>{{date(member.ends_on)}}</dd>
                  </div>
                  <div v-if="member.enrolment_channel">
                    <dt>Enrolled through</dt>
                    <dd>{{ {dashboard:'Staff dashboard',marketplace:'Bookboll marketplace',provider_site:'Provider website'}[member.enrolment_channel] }}</dd>
                  </div>
                </dl>
                <h4 class="pm-billing-title">Billing agreement</h4>
                <dl v-if="!member.fulfillment_only && !member.financial_history_only" class="pm-facts">
                  <div>
                    <dt>Collection</dt>
                    <dd>{{billing(member)}}</dd>
                  </div>
                  <div>
                    <dt>{{member.offline_listing_terms?.offer_cycles?'Starting price':'Agreed fee'}}</dt>
                    <dd>{{money(member.agreed_fee,member.currency)}} · {{periodLabel(member.billing_interval)}}</dd>
                  </div>
                  <div v-if="member.package_terms">
                    <dt>Package total</dt>
                    <dd>{{money(member.package_terms.package_total,member.currency)}}</dd>
                  </div>
                  <div v-if="member.sessions_remaining!=null">
                    <dt>Visits left</dt>
                    <dd>{{member.sessions_remaining}} of {{member.access_terms?.session_count ?? member.offline_listing_terms?.session_count}}</dd>
                  </div>
                </dl>
                <p v-if="member.offline_listing_terms?.offer_cycles">After {{member.offline_listing_terms.offer_cycles}} introductory payments, the fee is {{money(member.offline_listing_terms.regular_amount,member.currency)}} per period.</p>
                <p v-if="member.automatic_contract_id">The member manages their saved card and cancellation in My memberships.</p>
                <p v-else-if="showingOptInTrial">The trial ends without a charge. The member can join a paid plan online.</p>
                <p v-else-if="profilePass">{{passCancellation(profilePass)}}</p>
                <p v-if="member.package_terms">{{member.package_terms.payment_option==='upfront'?'Prepaid access lasts through the end of the term.':member.package_terms.package_cancel==='term_end'?'All monthly instalments are due through the end of the term.':'Monthly instalments may stop after the current paid month.'}}</p>
              </div>
              <section class="pm-section">
                <p v-if="!detail.contact?.phone && !detail.contact?.email">No contact details recorded.</p>
                <dl v-if="member.guardian_name || member.emergency_phone" class="pm-facts"><div><dt>Emergency contact</dt><dd>{{member.guardian_name}}</dd><dd v-if="member.emergency_phone"><a :href="'tel:'+member.emergency_phone">{{member.emergency_phone}}</a></dd></div></dl>
                <div v-if="member.notes">
                  <h4>Private staff notes</h4>
                  <p class="pm-pre">{{member.notes}}</p>
                </div>
              </section>
              <div v-if="manage && !member.history_readonly && !member.fulfillment_only && !member.automatic_contract_id && !state" class="pm-controls">
                <button v-if="allowedChanges.pause" class="btn btn-secondary" @click="state='paused';reason=''">Pause membership</button>
                <button v-if="allowedChanges.resume" class="btn btn-secondary" @click="state='active';reason=''">Resume membership</button>
                <button v-if="allowedChanges.cancel" class="btn btn-secondary" @click="state='cancelled';reason=''">Cancel membership</button>
              </div>
              <form v-if="state" class="pm-form-block" @submit.prevent="saveState">
                <h3>{{ state==='cancelled'?'Cancel membership':state==='paused'?'Pause membership':'Reactivate membership' }}</h3>
                <p v-if="showingOptInTrial">Cancelling ends this free trial without charging the member.</p>
                <p v-else-if="profilePass && state==='cancelled'">{{passCancellation(profilePass)}} Refund requests are handled separately.</p>
                <p v-else-if="profilePass">The last access day stays {{date(detail.member.ends_on)}} when this membership is paused or resumed.</p>
                <p v-else-if="detail.member.package_terms">{{detail.member.package_terms.payment_option==='upfront'?'Prepaid access continues through '+date(detail.member.ends_on)+'. Refund requests are handled separately.':detail.member.package_terms.package_cancel==='term_end'?'Monthly instalments and access continue through '+date(detail.member.ends_on)+'.':'Future instalments stop after the current month. Access continues through that period.'}}</p>
                <p v-else>{{ member.offline_listing_terms?.cancel_mode==='period_end' && state==='cancelled' ? 'Access continues through the current period and any agreed commitment. Existing payments and balances are kept.' : 'Existing payments and balances are kept. Pausing stops new fees until the membership resumes.' }}</p>
                <p v-if="isProviderScoped && state==='cancelled'">Cancelling won’t send a refund. Check for any previous refund, then contact the member to arrange repayment offline.</p>
                  <label>Reason *<textarea v-model="reason" required maxlength="500" rows="2"/>
                </label>
                <button class="btn btn-primary" :disabled="busy">Confirm change</button>
                <button type="button" class="btn btn-secondary" @click="state=null">Keep current status</button>
              </form>
            </template>
            <template v-if="tab==='payments'">
              <h3>Payment summary</h3>
              <div class="pm-money">
                <div>
                  <small>{{member.balance<0?'Member credit':'Outstanding'}}</small>
                  <strong>{{money(Math.abs(member.balance),member.currency)}}</strong>
                </div>
                <div>
                  <small>Total received</small>
                  <strong>{{money(member.received,member.currency)}}</strong>
                </div>
              </div>
              <p v-if="member.automatic_contract_id">Stripe collects scheduled payments from the member’s saved card. The member can update their card in My memberships.</p>
                <p v-else-if="member.next_due_on">Next fee of <strong>{{money(member.next_amount ?? member.agreed_fee,member.currency)}}</strong> is due {{date(member.next_due_on)}}.</p>
              <section class="pm-section">
                <div class="pm-section-title"><h3>Payment periods</h3><button v-if="showCollections" class="btn btn-primary btn-sm" :disabled="busy" @click="beginCombined"><Link :size="16"/>Create payment link</button></div>
                <p v-if="showCollections" class="pm-muted">Combine periods or collect upcoming payments in advance.</p>
                <p v-if="!member.charges.length">{{member.automatic_contract_id?'Periods appear when Stripe issues an invoice.':showingOptInTrial?'No payment is due during the trial.':'No fees have been issued yet.'}}</p>
                <article v-for="c in member.charges" :key="c.id" class="pm-period">
                  <div class="pm-section-title">
                    <div>
                        <strong>{{date(c.period_start)}}<template v-if="c.period_end"> – {{date(c.period_end)}}</template>
                      </strong>
                      <small>Due {{date(c.due_on)}} · {{money(c.amount,c.currency)}}</small>
                    </div>
                    <span class="pm-status" :class="c.status">{{label(c.status)}}</span>
                  </div>
                  <p v-if="c.received>0 && c.balance>0">{{money(c.received,c.currency)}} received · {{money(c.balance,c.currency)}} remaining</p>
                  <MemberReceiptLinks v-for="p in receiptsByCharge.get(c.id)" :key="p.id" :receipt="p" :member="member"/>
                  <button v-if="showCollections && c.balance>0" class="btn btn-primary btn-sm" :disabled="busy" @click="beginCollection(c)"><CreditCard :size="15"/>Accept payment</button>
                </article>
              </section>
              <MemberAcceptPayment v-if="showCollections && selectedCharge" :member="member" :charge="selectedCharge" :max-date="memberDay" :initial-mode="collectionMode" :receipt="receipt" :busy="busy" :url="onlineLink" :qr="qr" :error="error" @close="closeCollection" @record="recordPayment" @online="paymentLink(selectedCharge)" @disable-link="closeLink(selectedCharge)" @copy="copyLink"/>
              <MemberCombinedPayment v-if="showCollections && combining" :member="member" @close="combining=false;load()" @updated="detail=$event"/>
              <section class="pm-section">
                <h3>Receipts</h3>
                <p v-if="!detail.payments.length">Receipts appear here when a payment is recorded.</p>
                <article class="pm-entry" v-for="p in detail.payments" :key="p.id" :id="'member-receipt-'+p.id" tabindex="-1">
                  <ReceiptText :size="18"/>
                  <div>
                    <strong>{{money(p.amount,member.currency)}} · {{paymentMethods[p.method] || p.method}}</strong>
                    <small v-if="p.collection_origin?.reward_discount">Order total {{money(p.collection_origin.discounted_total,member.currency)}} after {{money(p.collection_origin.reward_discount,member.currency)}} in rewards</small>
                      <small>{{date(p.paid_on)}}<template v-if="p.reference"> · {{p.reference}}</template>
                    </small>
                    <small v-if="p.platform_fee_minor!=null">{{p.method==='stripe'?'Bookboll fee':'System fee'}}{{p.platform_fee_rate!=null?' ('+Number(p.platform_fee_rate)+'%)':''}} · {{money(p.platform_fee,member.currency)}}</small>
                    <small>Receipt #{{p.id}}</small>
                    <small v-if="p.voided_at">Voided · {{p.void_reason}}</small>
                    <MemberReceiptLinks :receipt="p" :member="member" documents/>
                  </div>
                  <button v-if="collect&&member.can_collect!==false&&!p.voided_at&&p.method!=='stripe'" class="pm-link" @click="voiding=p.id;reason=''">Void record</button>
                </article>
              </section>
              <form v-if="voiding" class="pm-form-block" @submit.prevent="voidPayment">
                <h3>Void payment record</h3>
                <p>Voiding restores the unpaid balance and reverses the Bookboll fee for this collection. Return any money owed directly to the member.</p>
                  <label>Reason *<input v-model="reason" required maxlength="500"/>
                </label>
                <button class="btn btn-primary" :disabled="busy">Void record</button>
                <button type="button" class="btn btn-secondary" @click="voiding=null">Cancel</button>
              </form>
            </template>
            <template v-if="tab==='attendance'">
              <section class="pm-schedule">
                <div class="pm-section-title"><h3>Scheduled classes</h3><router-link class="pm-link" :to="calendarLink()">Class calendar <ArrowUpRight :size="14"/></router-link></div>
                <label>Week starting<input type="date" v-model="attendance.attended_on" :min="member.starts_on" :max="member.ends_on || undefined"/></label>
                <p v-if="classLoading" role="status">Loading classes…</p>
                <p v-else-if="classError" role="alert">{{classError}} <button type="button" class="pm-link" @click="loadClasses">Retry</button></p>
                <p v-else-if="!attendance.attended_on || attendance.attended_on < member.starts_on || (member.ends_on && attendance.attended_on > member.ends_on)">Choose a date within this membership.</p>
                <p v-else-if="!classSessions.length">No classes scheduled for this member from {{date(attendance.attended_on)}} to {{date(weekEnd)}}.</p>
                <router-link v-for="c in classSessions" :key="c.id+'-'+c.held_on" class="pm-session-link" :to="calendarLink(c)">
                  <CalendarDays :size="18"/><span><strong>{{c.name}}</strong><small>{{date(c.held_on)}} · {{c.starts_at.slice(0,5)}}–{{c.ends_at.slice(0,5)}} {{c.timezone}}</small></span>
                  <b>{{c.cancelled?'Cancelled':'Open register'}}</b><ChevronRight :size="16"/>
                </router-link>
              </section>
              <button v-if="manage && !member.history_readonly && member.allows_drop_in && !dropIn && attendance.attended_on >= member.starts_on && attendance.attended_on <= sessionMax" class="btn btn-secondary" @click="dropIn=true">Record a drop-in visit</button>
              <form v-if="manage && !member.history_readonly && dropIn && member.allows_drop_in" class="pm-form-block" @submit.prevent="recordAttendance">
                <div class="pm-section-title"><h3>Drop-in visit · {{date(attendance.attended_on)}}</h3><button type="button" class="pm-link" @click="dropIn=false">Cancel</button></div>
                <label>Visit name<input v-model.trim="attendance.session" required maxlength="100"/></label>
                <fieldset class="pm-choice">
                  <legend>Attendance</legend>
                  <div>
                    <label v-for="value in ['present','absent','excused']" :key="value">
                      <input type="radio" v-model="attendance.status" :value="value" :disabled="value==='present' && member.status!=='active'"/>{{label(value)}}</label>
                  </div>
                </fieldset>
                  <label>Note (optional)<input v-model="attendance.note" maxlength="500"/>
                </label>
                <button class="btn btn-primary" :disabled="classLoading || !!classError || busy || (attendance.status==='present' && member.status!=='active')">Save visit</button>
              </form>
              <section class="pm-section">
                <h3>Attendance history</h3>
                <p v-if="!detail.attendance.length">No visits recorded yet.</p>
                <article v-for="v in detail.attendance" :key="v.id" class="pm-entry">
                  <CalendarDays :size="18"/>
                  <div>
                    <strong>{{v.session}}</strong>
                    <small>{{date(v.attended_on)}}</small>
                    <p v-if="v.note">{{v.note}}</p>
                  </div>
                  <span class="pm-status" :class="v.status">{{label(v.status)}}</span>
                </article>
              </section>
            </template>
            <template v-if="tab==='activity'">
              <h3>Membership activity</h3>
              <p v-if="!timeline.length">No activity recorded for this member yet.</p>
              <ol class="pm-activity">
                <li v-for="a in timeline" :key="a.id">
                  <strong>{{a.title}}</strong>
                  <p v-if="a.note">{{a.note}}</p>
                  <div class="pm-event-source"><strong>{{a.actor}}</strong><span v-if="a.role">{{a.role}}</span><span>{{a.channel}}</span><span v-if="a.processor">Processed by {{a.processor}}</span></div>
                  <small>{{new Date(a.time).toLocaleString(undefined,{dateStyle:'medium',timeStyle:'short'})}}<template v-if="a.receipt"> · Receipt #{{a.receipt}}</template></small>
                </li>
              </ol>
            </template>
          </div>
        </section>
      </div>


      <div v-if="editing" class="pm-overlay" @click.self="closeEditor">
        <section class="pm-drawer" role="dialog" aria-modal="true" aria-labelledby="member-editor" v-dialog="closeEditor">
          <header>
            <div>
              <h2 id="member-editor">{{form.id?'Edit member':'Add member'}}</h2>
              <p>{{form.id?form.program_name:editorSteps[editorStep-1].title+' · Step '+editorStep+' of 4'}}</p>
            </div>
            <button class="btn btn-secondary btn-icon" aria-label="Close member editor" @click="closeEditor">
              <X :size="18"/>
            </button>
          </header>
          <nav v-if="!form.id" class="pm-wizard-nav" aria-label="Enrolment steps"><button v-for="(step,index) in editorSteps" :key="step.title" type="button" :disabled="index+1>editorStep" :aria-current="editorStep===index+1?'step':undefined" @click="editorStep=index+1;error=''" :class="{current:editorStep===index+1,complete:editorStep>index+1}"><span><Check v-if="editorStep>index+1" :size="13"/><template v-else>{{index+1}}</template></span>{{step.title}}</button></nav>
          <form @submit.prevent="!form.id&&editorStep<4?nextEditorStep():save()">
            <div class="pm-body">
              <p v-if="error" id="member-form-error" tabindex="-1" role="alert" class="pm-error">{{error}}</p>
              <section v-if="!form.id && editorStep===1" class="pm-section">
                <h3>Membership and price</h3>
                  <div class="pm-listing-field">
                <span>Membership listing</span>
                <PickerSelect :model-value="form.program_id" :options="listingChoices" searchable aria-label="Choose membership listing" placeholder="Choose a listing" empty-text="No membership listings available" @update:model-value="chooseProgramme"/>
              </div>
                  <p v-if="selectedProgram && !options.length" class="pm-notice" role="status">{{selectedProgram.enrolment_issue || 'Set a valid price in Membership listings before adding a member.'}} <router-link v-if="catalog" to="/memberships">Membership listings</router-link>
                </p>
                <fieldset v-if="options.length>1" class="pm-choice">
                  <legend>Payment schedule</legend>
                  <div>
                    <label v-for="o in options" :key="o.payment_option">
                      <input type="radio" v-model="form.payment_option" :value="o.payment_option"/>{{o.payment_option==='upfront'?'Pay upfront':'Monthly instalments'}}</label>
                  </div>
                </fieldset>
                <div v-if="terms" class="pm-quote">
                  <div class="pm-section-title">
                    <div>
                      <small>{{contractLabel(terms)}}</small>
                        <strong>{{money(terms.first_amount,terms.currency)}} <span>{{periodLabel(terms.interval)}}</span>
                      </strong>
                    </div>
                    <ReceiptText :size="21"/>
                  </div>
                  <p v-if="terms.package_months && terms.payment_option==='monthly'">{{terms.package_months}} instalments · {{money(terms.package_total,terms.currency)}} total. {{terms.package_cancel==='term_end'?'All instalments are due through the term.':'Members may cancel after any paid month.'}}</p>
                  <p v-if="terms.payment_option==='upfront'">One payment covers the full term. Access continues through the end date.</p>
                  <p v-if="terms.offer_cycles">Introductory price for {{terms.offer_cycles}} {{terms.offer_cycles===1?'payment':'payments'}}, then {{money(terms.regular_amount,terms.currency)}} each period.</p>
                  <p v-if="terms.commitment_months">Minimum commitment of {{terms.commitment_months}} months.</p>
                  <p v-if="terms.session_count">{{terms.session_count}} {{terms.session_count===1?'visit':'visits'}} included.</p>
                  <p v-if="terms.online_trial">This enrols the member at the paid price. To start a free trial, the customer joins from the online listing.</p>
                </div>

              </section>
              <section v-if="form.id || editorStep===2" class="pm-section">
                <h3><UserRound :size="19"/> Member details</h3>
                <div class="pm-fields">
                    <label class="pm-wide">Full name<input v-model.trim="form.name" required maxlength="150" autocomplete="name"/>
                  </label>
                    <label>Phone (optional)<BusinessPhoneInput v-model="form.phone" :default-iso="phoneIso" input-id="member-phone"/>
                  </label>
                    <label>Email (optional)<input v-model.trim="form.email" type="email" maxlength="190" autocomplete="email"/>
                  </label>
                    <label v-if="form.id && !lockedDates(form)">Access through (optional)<input v-model="form.ends_on" type="date" :min="form.starts_on"/>
                  </label>
                </div>
                <details class="pm-optional" :open="!!(form.id && (form.guardian_name || form.emergency_phone || form.notes))">
                  <summary>Emergency contact and staff notes</summary>
                  <div class="pm-fields">
                      <label>Emergency contact name<input v-model.trim="form.guardian_name" maxlength="150"/>
                    </label>
                      <label>Emergency phone<BusinessPhoneInput v-model="form.emergency_phone" :default-iso="phoneIso" input-id="member-emergency-phone"/>
                    </label>
                      <label class="pm-wide">Private staff notes<textarea v-model="form.notes" rows="2" maxlength="3000"/>
                    </label>
                  </div>
                </details>
              </section>
              <section v-if="!form.id && editorStep===3" class="pm-section">
                <h3><CalendarDays :size="19"/> Access dates</h3><p class="pm-step-help">Set when this member can use their membership.</p>
                <div v-if="terms" class="pm-fields pm-dates">
                    <label v-if="!fixed">Access starts<input type="date" v-model="form.starts_on" required/>
                  </label>
                  <div v-else>
                    <small>Term starts</small>
                    <strong>{{date(start)}}</strong>
                  </div>
                  <div>
                    <small>Access through</small>
                    <strong>{{date(end)}}</strong>
                  </div>
                </div>
                <div class="pm-access-summary"><CalendarDays :size="20"/><div><strong>{{date(start)}} — {{date(end)}}</strong><small>{{terms?.session_count?terms.session_count+' visits included':'Access follows the selected membership plan'}}</small></div></div>
                <p class="pm-step-help" v-if="fixed">This membership uses the listing’s fixed dates.</p>
              </section>
              <section v-if="!form.id && editorStep===4" class="pm-section pm-payment-step">
                <h3><CreditCard :size="19"/> Payment & access</h3>
                <div class="pm-enrol-summary"><ReceiptText :size="21"/><div><strong>{{selectedProgram.name}}</strong><small>{{form.name}} · {{date(start)}}</small></div><b>{{money(terms.first_amount,terms.currency)}}</b></div>
                <fieldset v-if="canCollectAtEnrolment && collect" class="pm-pay-choice"><legend>First payment</legend>
                  <label v-for="c in [{id:'later',title:'Collect later',icon:Clock3,info:'Keep the payment outstanding.'},{id:'offline',title:'Already paid',icon:Banknote,info:'Cash, card at venue, cheque or bank transfer.'},{id:'online',title:'Create payment link',icon:Link,info:'Share a link or QR code with the customer.'}]" :key="c.id" :class="{chosen:paymentStep===c.id}"><input type="radio" v-model="paymentStep" :value="c.id"/><component :is="c.icon" :size="21"/><span><strong>{{c.title}}</strong><small>{{c.info}}</small><span v-if="c.id==='online'" class="pm-collection-tag">{{selectedProgram.fee_rates?.collection ?? 5}}% Bookboll fee + payment gateway fees</span></span><Check v-if="paymentStep===c.id" :size="17"/></label>
                </fieldset>
                <p v-else class="pm-notice">Payment can be collected when the first period becomes due.</p>
                <div v-if="paymentStep!=='later'" class="pm-initial-payment">
                  <label>Amount {{paymentStep==='online'?'to collect':'received'}} ({{terms.currency}})<input v-model="initialAmount" aria-label="First payment amount" type="number" inputmode="decimal" min="0.01" :max="terms.first_amount" step="0.01" required/></label>
                  <div class="pm-remaining" v-if="Number(initialAmount)>0 && Number(initialAmount)<Number(terms.first_amount)"><Clock3 :size="16"/><span>Remaining outstanding</span><b>{{money(Number(terms.first_amount)-Number(initialAmount),terms.currency)}}</b></div>
                  <MemberPaymentTimeout v-if="paymentStep==='online'" v-model="initialTimeout" :disabled="busy"/>
                  <fieldset v-if="paymentStep==='offline'" class="pm-offline-methods"><legend>How was it paid?</legend><label v-for="[value,title,icon] in [['cash','Cash',Banknote],['card_terminal','Card at venue',CreditCard],['cheque','Cheque',ReceiptText],['bank_transfer','Bank transfer',Landmark]]" :key="value" :class="{chosen:initialMethod===value}"><input type="radio" v-model="initialMethod" name="initial-method" :value="value" required/><component :is="icon" :size="17"/>{{title}}</label></fieldset>
                  <p class="pm-step-help" v-else>Fees apply only to the amount successfully paid online.</p>
                </div>
                <fieldset class="pm-access-choice"><legend><ShieldCheck :size="17"/> When can the member use it?</legend><label :class="{chosen:accessPolicy==='after_payment'}"><input type="radio" v-model="accessPolicy" value="after_payment"/><span><strong>After the first period is paid</strong><small>Partial payments keep access pending. The selected dates stay the same.</small></span></label><label :class="{chosen:accessPolicy==='collect_later'}"><input type="radio" v-model="accessPolicy" value="collect_later"/><span><strong>Allow access and collect later</strong><small>Access follows the selected dates, even with a balance due.</small></span></label></fieldset>
                <p v-if="terms.interval!=='once'" class="pm-step-help">Your team collects each period. Automatic card billing requires the customer’s online authorisation.</p>
              </section>
              <div v-if="discard" class="pm-notice">
                <strong>Discard unsaved changes?</strong>
                <div class="pm-controls">
                  <button type="button" class="btn btn-secondary" @click="discard=false">Keep editing</button>
                  <button type="button" class="btn btn-secondary" @click="editing=false">Discard</button>
                </div>
              </div>
            </div>
            <footer class="pm-footer">
              <button type="button" class="btn btn-secondary" :disabled="busy" @click="!form.id&&editorStep>1?(editorStep--,error=''):closeEditor()"><ArrowLeft v-if="!form.id&&editorStep>1" :size="16"/>{{!form.id&&editorStep>1?'Back':'Cancel'}}</button>
                <button class="btn btn-primary" :disabled="busy || (!form.id && !terms)">{{busy?'Saving…':form.id?'Save changes':editorStep<4?'Continue':paymentStep==='online'?'Create membership & link':paymentStep==='offline'?'Create membership & record payment':'Create membership'}}<ChevronRight v-if="paymentStep!=='later' && !form.id" :size="15"/>
              </button>
            </footer>
          </form>
        </section>
      </div>
    </Teleport>
  </div>
</template>
<style scoped src="../styles/memberRegister.css"></style>

<style scoped>
.pm-table-head{flex-wrap:wrap}
.register-actions{display:flex;align-items:center;gap:8px;margin-inline-start:auto}
.register-actions .btn{margin:0;min-height:38px}
@media(max-width:520px){.register-actions{width:100%}.register-actions .btn{flex:1;min-height:42px}}
</style>
