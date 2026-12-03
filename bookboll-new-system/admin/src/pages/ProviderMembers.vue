<script setup>
import { ref, computed, onMounted, watch, nextTick } from 'vue'
import { useRoute } from 'vue-router'
import { Plus, X, Search, RefreshCw, ArrowUpRight, CalendarDays, Wallet, ClipboardCheck, History, UserRound, Check, ChevronRight, CreditCard, ReceiptText, SlidersHorizontal } from 'lucide-vue-next'
import QRCode from 'qrcode'
import { apiFetch } from '../lib/api.js'
import { firstError } from '../lib/subscriptions.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP } from '../lib/permissions.js'
import PickerSelect from '../components/PickerSelect.vue'
import BusinessPhoneInput from '../components/BusinessPhoneInput.vue'
import { localDate as today, periodLabel, memberCountry, packageEndsOn, passEndsOn, passCancellation, passLabels, passActions } from '../lib/memberSuite.js'
import { businessPhoneError } from '../lib/businessPhone.js'

const { can } = useCurrentUser()
const manage = computed(() => can(CAP.MANAGE_SUBSCRIPTIONS))
const collect = computed(() => manage.value && can(CAP.ACCEPT_PAYMENTS))
const catalog = computed(() => can(CAP.MANAGE_LISTINGS) || can(CAP.MANAGE_PLATFORM_CATALOG))
const route = useRoute()
const rows = ref([]), programmes = ref([]), total = ref(0), page = ref(1), last = ref(1)
const loading = ref(false), busy = ref(false), error = ref(''), message = ref('')
const search = ref(''), programme = ref(route.query.program || ''), status = ref(''), paymentStatus = ref('')
const detail = ref(null), tab = ref('profile'), editing = ref(false), form = ref({}), initial = ref(''), discard = ref(false)
const state = ref(null), reason = ref(''), attendance = ref({}), receipt = ref({}), voiding = ref(null)
const onlineLink = ref(''), qr = ref(''), linkCharge = ref(null), recording = ref(false), offlineForm = ref(null), linkPanel = ref(null)
const filtersOpen = ref(false)
const filterCount = computed(() => [programme.value, status.value, paymentStatus.value].filter(Boolean).length)
const paymentStep = ref('later')
const member = computed(() => detail.value?.member)
const selectedProgram = computed(() => programmes.value.find(p => String(p.id) === String(form.value.program_id)))
const listingChoices = computed(() => programmes.value.map(p => ({value:p.id,label:p.name,sub:p.venue_name,right:p.enrolment_options?.length ? '' : 'Unavailable'})))
const options = computed(() => selectedProgram.value?.enrolment_options || [])
const terms = computed(() => options.value.find(p => (p.payment_option || '') === (form.value.payment_option || '')))
const canCollectAtEnrolment = computed(() => terms.value && (terms.value.interval==='once' || fixed.value && terms.value.payment_option==='monthly' || start.value <= zoneDay(terms.value.timezone)))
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
  const open = ['active','paused','upcoming'].includes(m.effective_status)
  const flexible = !showingOptInTrial.value && !m.package_terms
  const canPause = !m.offline_listing_terms || m.offline_listing_terms.pause_mode === 'allowed'
  return {
    pause: flexible && canPause && m.effective_status === 'active',
    resume: flexible && (m.offline_listing_terms ? canPause && m.status === 'paused' : m.status !== 'active'),
    cancel: open,
  }
})
const offlinePeriods = computed(() => member.value?.charges.filter(c => c.balance > 0 && !c.online_link_open) || [])
const selectedCharge = computed(() => offlinePeriods.value.find(c => c.id === receipt.value.charge_id))
const showCollections = computed(() => collect.value && !member.value?.automatic_contract_id && !showingOptInTrial.value)
const tabs = [{id:'profile', label:'Membership', icon:UserRound}, {id:'payments',label:'Payments',icon:Wallet},
  {id:'attendance',label:'Attendance',icon:ClipboardCheck}, {id:'activity',label:'Activity',icon:History}]
const paymentMethods = {cash:'Cash', bank_transfer:'Bank transfer', card_terminal:'Card terminal', other:'Other offline method', stripe:'Online card'}

const date = value => value ? new Date(value.slice(0,10)+'T12:00:00').toLocaleDateString(undefined,{day:'numeric',month:'short',year:'numeric'}) : 'Open-ended'
const money = (n,c) => `${c} ${Number(n || 0).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2})}`
const label = s => ({active:'Active',paused:'Paused',cancelled:'Cancelled',upcoming:'Upcoming',expired:'Ended',exhausted:'All visits used',paid:'Paid',overdue:'Overdue',due:'Due',present:'Present',absent:'Absent',excused:'Excused'}[s] || s)
const billing = m => m.automatic_contract_id ? 'Automatic card payments' : m.trial_policy === 'expires' ? 'Free trial' : m.billing_interval === 'once' ? 'One-time payment' : 'Pay each period'
const contractLabel = t => passLabels[t?.access_type] || (t?.package_months ? 'Fixed-term package' : 'Membership')
const lockedDates = m => !!(m.package_terms || m.access_terms || m.offline_listing_terms || m.automatic_contract_id || m.trial_policy)
const classSessions = ref([]), sessionChoice = ref('visit'), classLoading = ref(false), classError = ref('')
let calendarSequence = 0
async function loadClasses() {
  const sequence = ++calendarSequence
  const day = attendance.value.attended_on, m = member.value
  classSessions.value=[]; sessionChoice.value='visit'; classError.value=''; classLoading.value=false
  if (tab.value !== 'attendance' || !m || !manage.value || !day || day < m.starts_on || day > memberDay.value) return
  classLoading.value = true
  try {
    const r=await apiFetch('/admin/membership-calendar',{query:{from:day,to:day,program_id:m.program_id}})
    if (!r.success) throw Error(firstError(r))
    if (sequence !== calendarSequence) return
    classSessions.value = r.data.sessions.filter(c => !c.cancelled && (!c.plan_id || c.plan_id===m.plan_id))
    sessionChoice.value = classSessions.value.length ? String(classSessions.value[0].id) : 'visit'
  } catch(e) {if(sequence===calendarSequence) classError.value=e.message}
  finally {if(sequence===calendarSequence) classLoading.value=false}
}
watch([tab, () => member.value?.id, () => attendance.value.attended_on],loadClasses)
const sessionMax = computed(() => [memberDay.value, member.value?.ends_on].filter(Boolean).sort()[0])
const hasAttendanceWindow = computed(() => member.value?.starts_on <= sessionMax.value)
const timeline = computed(() => {
  if (!detail.value) return []
  const history = detail.value.activity.map(a => ({id:'a'+a.id,title:a.action,actor:a.actor_name || 'Membership system',time:a.created_at,note:activityNote(a)}))
  for (const p of detail.value.payments.filter(p => p.method === 'stripe')) {
    history.push({id:'p'+p.id,title:'Online payment received',actor:'Stripe',time:p.created_at || p.paid_on,note:money(p.amount,member.value.currency)})
  }
  return history.sort((a,b) => String(b.time).replace('T',' ').localeCompare(String(a.time).replace('T',' ')))
})
let loadSequence=0, detailSequence=0
async function load(reset=false) {
  if(reset) page.value=1; const sequence=++loadSequence; loading.value=true; error.value=''
  try {const r=await apiFetch('/admin/provider-members',{query:{search:search.value,program_id:programme.value||undefined,status:status.value||undefined,payment_status:paymentStatus.value||undefined,page:page.value}});if(!r.success)throw Error(firstError(r)); if(sequence!==loadSequence)return; rows.value=r.data.members; programmes.value=r.data.programs; total.value=r.data.total;last.value=r.data.last_page}
  catch(e){if(sequence===loadSequence)error.value=e.message}finally{if(sequence===loadSequence)loading.value=false}
}
onMounted(async()=>{await load();if(route.query.member){tab.value='payments';await open(route.query.member)}})
watch(()=>route.query.program,v=>{programme.value=v||'';load(true)})

function clearLink() { onlineLink.value=''; qr.value=''; linkCharge.value=null }
function resetReceipt() {
  receipt.value={request_id:crypto.randomUUID(),charge_id:'',amount:'',method:'cash',paid_on:today(),reference:'',note:''}
}
function closeMember() { if (!busy.value) { ++detailSequence; detail.value=null; message.value=''; clearLink() } }
async function open(id) {
  const sequence=++detailSequence
  clearLink(); recording.value=false; error.value=''
  try {
    const r=await apiFetch(`/admin/provider-members/${id}`)
    if (sequence !== detailSequence) return false
    if (!r.success) throw Error(firstError(r))
    detail.value=r.data
    attendance.value={attended_on:sessionMax.value,session:'Daily attendance',status:'present',note:''}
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
  paymentStep.value='later'; initial.value=JSON.stringify(form.value); discard.value=false; editing.value=true; error.value='';message.value=''
}
function closeEditor(){if(busy.value)return;if(initial.value!==JSON.stringify(form.value))discard.value=true;else editing.value=false}
async function beginOffline(c) {
  clearLink(); resetReceipt(); receipt.value.charge_id=c.id;receipt.value.amount=c.balance
  recording.value=true
  await nextTick();offlineForm.value?.scrollIntoView({block:'nearest'});offlineForm.value?.querySelector('input')?.focus({preventScroll:true})
}
async function mutate(url,body,success,method='POST') {
  if(busy.value)return false;busy.value=true;error.value=''
  try{const r=await apiFetch(url,{method,body});if(!r.success)throw Error(firstError(r));message.value=success;return r}catch(e){error.value=e.message;return false}finally{busy.value=false}
}

async function save() {
  if (busy.value || (!form.value.id && !terms.value)) return
  const invalid=businessPhoneError(form.value.phone,false)||businessPhoneError(form.value.emergency_phone,false)
  if (invalid) {error.value=invalid;return}
  const f=form.value, id=f.id
  const body={program_id:f.program_id,name:f.name,phone:f.phone,email:f.email,guardian_name:f.guardian_name,emergency_phone:f.emergency_phone,notes:f.notes}
  if(id) Object.assign(body,{starts_on:f.starts_on,ends_on:f.ends_on||null,agreed_fee:f.agreed_fee,currency:f.currency})
  else Object.assign(body,{starts_on:start.value,enrolment_reference:f.enrolment_reference,terms_source:'listing',terms_fingerprint:terms.value.fingerprint,payment_option:f.payment_option||null})
  const result=await mutate(`/admin/provider-members${id?'/'+id:''}`,body,id?'Member details saved.':'Member enrolled.',id?'PUT':'POST')
  if (!result) {if(!id && error.value.includes('listing has changed')) {const note=error.value;await load();chooseProgramme();error.value=note}return}
  editing.value=false
  tab.value=id || paymentStep.value==='later'?'profile':'payments'
  const [opened]=await Promise.all([open(result.data.member.id),load()])
  if(!opened || id || tab.value!=='payments') return
  const due=member.value.charges.find(c=>c.balance>0)
  if (!due) return
  if (paymentStep.value==='offline' && !due.online_link_open) await beginOffline(due)
  else if(paymentStep.value==='online') await paymentLink(due)
}
async function saveState(){const id=detail.value.member.id;if(await mutate(`/admin/provider-members/${id}/state`,{status:state.value,reason:reason.value},'Membership status updated.')){await open(id);await load()}}
async function recordAttendance() {
  const m=member.value, a=attendance.value
  if (classLoading.value || classError.value) return
  const scheduled = sessionChoice.value !== 'visit'
  const endpoint = scheduled ? `/admin/membership-classes/${sessionChoice.value}/${a.attended_on}/attendance` : `/admin/provider-members/${m.id}/attendance`
  const body = scheduled ? {member_id:m.id,status:a.status,note:a.note} : a
  if(await mutate(endpoint,body,'Attendance saved.')) {await open(m.id); await load()}
}
async function paymentLink(charge) {
  clearLink()
  const member=detail.value.member.id
  const r=await mutate(`/admin/provider-members/${member}/online-link`,{charge_id:charge.id},'Payment link ready.')
  if(!r || detail.value?.member.id!==member)return
  charge.online_link_open=true
  charge.online_link_fee_rate=r.data.fee_rate ?? charge.online_link_fee_rate
  recording.value=false
  onlineLink.value=r.data.url; linkCharge.value=charge.id
  try {
    const image=await QRCode.toDataURL(r.data.qr_url || r.data.url,{scale:6,margin:4})
    if(detail.value?.member.id!==member)return
    if(linkCharge.value !== charge.id) return
    qr.value=image
    await nextTick();linkPanel.value?.scrollIntoView({block:'nearest'})
  } catch {error.value='Could not create the QR code. Try again.'}
}
async function closeLink(charge) {
  const member=detail.value.member.id
  if(await mutate(`/admin/provider-members/${member}/close-link`,{charge_id:charge.id},'Payment link closed.'))await open(member)
}
async function copyLink(){try{await navigator.clipboard.writeText(onlineLink.value);message.value='Link copied.'}catch{message.value='Select the payment link to copy it.'}}
async function recordPayment(){const id=detail.value.member.id;if(await mutate(`/admin/provider-members/${id}/payments`,{...receipt.value, expected_offline_fee_rate:detail.value.member.fee_rates?.offline},'Offline payment recorded.')){await open(id);await load()}}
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
  <div class="page pm-page">
    <header class="pm-header">
      <div>
        <h1>Membership management</h1>
        <p>Manage member access, attendance and payments across your listings.</p>
      </div>
      <button v-if="manage" class="btn btn-primary" @click="edit()">
        <Plus :size="16"/> Add offline member</button>
    </header>
    <nav class="pm-nav" aria-label="Membership workspace">
      <router-link aria-current="page" to="/subscriptions">Member register</router-link>
      <router-link to="/membership-calendar">Class calendar</router-link>
        <router-link v-if="catalog" to="/memberships">Membership listings <ArrowUpRight :size="14"/>
      </router-link>
    </nav>
    <p v-if="message && !detail && !editing" role="status" class="pm-success">{{ message }}</p>
    <p v-if="error && !detail && !editing" role="alert" class="pm-error">{{ error }}</p>
    <section class="pm-register">
      <div class="pm-table-head">
          <h2>Member register <span>{{ total }}</span>
        </h2>
        <button class="btn btn-secondary btn-sm" :disabled="loading" @click="load()">
          <RefreshCw :size="14"/>Refresh</button>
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
            <option v-for="s in ['active','upcoming','expired','exhausted','paused','cancelled']" :key="s" :value="s">{{ label(s) }}</option>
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
                <td data-label="Billing">
                  <strong>{{ money(m.next_amount ?? m.charges?.at(-1)?.amount ?? m.agreed_fee,m.currency) }}</strong>
                  <small>{{ periodLabel(m.billing_interval) }} · {{ billing(m) }}</small>
                    <small v-if="m.access_terms">{{m.package_terms ? 'Fixed term' : passLabels[m.access_terms.access_type]}}<template v-if="m.sessions_remaining!=null"> · {{m.sessions_remaining}} of {{m.access_terms.session_count}} visits left</template>
                  </small>
                  <small>{{ m.next_due_on ? 'Next fee: '+date(m.next_due_on) : m.ends_on ? 'Ends '+date(m.ends_on) : m.automatic_contract_id ? 'Billed by Stripe' : '' }}</small>
                </td>
                <td data-label="Access">
                  <span class="pm-status" :class="m.effective_status">{{ label(m.effective_status) }}</span>
                </td>
                <td data-label="Outstanding">
                  <strong :class="{'pm-overdue':m.overdue>0}">{{ money(Math.max(0,m.balance),m.currency) }}</strong>
                  <small v-if="m.overdue>0">{{ money(m.overdue,m.currency) }} overdue</small>
                  <small v-if="m.balance<0">Credit: {{ money(-m.balance,m.currency) }}</small>
                </td>
                <td>
                  <div class="pm-row-actions">
                    <button v-if="collect&&!m.automatic_contract_id&&!m.trial_policy&&m.balance>0" class="btn btn-primary btn-sm" @click="tab='payments';open(m.id)">Collect payment</button>
                    <button class="btn btn-secondary btn-sm" @click="tab='profile';open(m.id)">Open</button>
                    <button v-if="manage && m.effective_status==='active'" class="btn btn-secondary btn-sm" :disabled="busy" @click="tab='attendance';open(m.id)">
                      <Check :size="14"/> Attendance</button>
                  </div>
                </td>
              </tr>
              <tr v-if="!rows.length">
                <td colspan="6" class="pm-empty">
                  <h2>{{ search||programme||status||paymentStatus?'No matching members':'Start your member register' }}</h2>
                  <p>{{ search||programme||status||paymentStatus ? 'Try another search or adjust the filters.' : 'Online signups appear here. Add an offline member for a customer who enrols directly with your team.' }}</p>
                  <button v-if="manage" class="btn btn-primary" @click="edit()">Add offline member</button>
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

      <div v-if="detail && !editing" class="pm-overlay" @click.self="closeMember">
        <section class="pm-drawer" role="dialog" aria-modal="true" aria-labelledby="member-title" v-dialog="closeMember">
          <header>
            <div>
              <h2 id="member-title">{{member.name}}</h2>
              <p>{{member.program_name}} · {{member.venue_name}}</p>
            </div>
            <button class="btn btn-secondary btn-icon" aria-label="Close member" :disabled="busy" @click="closeMember">
              <X :size="18"/>
            </button>
          </header>
          <nav class="pm-tabs" aria-label="Member details">
            <button v-for="t in tabs" :key="t.id" :aria-current="tab===t.id?'page':undefined" @click="tab=t.id">
              <component :is="t.icon" :size="16"/>{{t.label}}</button>
          </nav>
          <div class="pm-body">
            <p v-if="error" role="alert" class="pm-error">{{error}}</p>
            <p v-if="message" role="status" class="pm-success">{{message}}</p>
            <template v-if="tab==='profile'">
              <div class="pm-section-title">
                <h3>Membership details</h3>
                <button v-if="manage" class="btn btn-secondary btn-sm" @click="edit(member)">Edit member</button>
              </div>
              <div class="pm-summary">
                <span class="pm-status" :class="member.effective_status">{{label(member.effective_status)}}</span>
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
                  <div>
                    <dt>Billing</dt>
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
                <h3>Contact details</h3>
                <dl v-if="member.phone || member.email || member.guardian_name || member.emergency_phone" class="pm-facts">
                  <div v-if="member.phone">
                    <dt>Phone</dt>
                    <dd>{{member.phone}}</dd>
                  </div>
                  <div v-if="member.email">
                    <dt>Email</dt>
                    <dd>{{member.email}}</dd>
                  </div>
                  <div v-if="member.guardian_name">
                    <dt>Emergency contact</dt>
                    <dd>{{member.guardian_name}}</dd>
                  </div>
                  <div v-if="member.emergency_phone">
                    <dt>Emergency phone</dt>
                    <dd>{{member.emergency_phone}}</dd>
                  </div>
                </dl>
                <p v-else>No contact details recorded.</p>
                <div v-if="member.notes">
                  <h4>Private staff notes</h4>
                  <p class="pm-pre">{{member.notes}}</p>
                </div>
              </section>
              <div v-if="manage && !member.automatic_contract_id && !state" class="pm-controls">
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
                <h3>Payment periods</h3>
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
                  <div v-if="showCollections && c.balance>0" class="pm-pay-actions">
                    <div>
                      <button class="btn btn-secondary btn-sm" :disabled="busy" @click="paymentLink(c)">
                        <CreditCard :size="15"/>{{c.online_link_open?'View payment link':'Get QR & payment link'}}</button>
                      <small>{{c.online_link_fee_rate ?? member.fee_rates?.website}}% platform fee + gateway fee</small>
                    </div>
                    <div v-if="!c.online_link_open">
                      <button class="btn btn-secondary btn-sm" :disabled="busy" @click="beginOffline(c)">
                        <ReceiptText :size="15"/>Record offline payment</button>
                      <small>{{member.fee_rates?.offline}}% system fee</small>
                    </div>
                    <button v-else class="pm-link" :disabled="busy" @click="closeLink(c)">Close link</button>
                  </div>
                </article>
              </section>
              <section v-if="onlineLink" ref="linkPanel" class="pm-form-block" aria-live="polite">
                <h3>Scan to pay</h3>
                <img v-if="qr" :src="qr" width="240" height="240" alt="QR code for this membership payment"/>
                  <label>Stripe payment link<input :value="onlineLink" readonly @focus="$event.target.select()"/>
                </label>
                <button class="btn btn-secondary" @click="copyLink">Copy link</button>
                <button class="btn btn-secondary" :disabled="busy" @click="closeLink({id:linkCharge})">Close online link</button>
              </section>
              <form v-if="showCollections && recording && selectedCharge" ref="offlineForm" class="pm-form-block" @submit.prevent="recordPayment">
                <div class="pm-section-title">
                  <h3>Record a payment received</h3>
                  <button type="button" class="btn btn-secondary btn-sm" @click="recording=false">Cancel</button>
                </div>
                <p>
                  <template v-if="detail.member.fee_rates?.offline != null">{{ detail.member.fee_rates.offline }}% system fee on the amount collected, deducted from your online wallet.</template>
                  <template v-else>Your listing’s offline system fee applies to the amount collected.</template>
                </p>
                <div class="pm-fields">
                    <p class="pm-wide">For the period starting <strong>{{ date(selectedCharge.period_start) }}</strong> · {{money(selectedCharge.balance,member.currency)}} outstanding</p>
                    <label>Amount ({{ detail.member.currency }}) *<input v-model="receipt.amount" type="number" min="0.01" :max="selectedCharge.balance" step="0.01" required/>
                  </label>
                    <label>Received on *<input v-model="receipt.paid_on" type="date" :max="today()" required/>
                  </label>
                    <label>Method<select v-model="receipt.method">
                      <option value="cash">Cash</option>
                      <option value="bank_transfer">Bank transfer to business</option>
                      <option value="card_terminal">Business card terminal</option>
                      <option value="other">Other offline method</option>
                    </select>
                  </label>
                    <label>Reference<input v-model="receipt.reference" maxlength="150"/>
                  </label>
                    <label class="pm-wide">Note<input v-model="receipt.note" maxlength="500"/>
                  </label>
                </div>
                <button class="btn btn-primary" :disabled="busy">Record {{ money(receipt.amount,member.currency) }}</button>
              </form>
              <section class="pm-section">
                <h3>Receipts</h3>
                <p v-if="!detail.payments.length">Receipts appear here when a payment is recorded.</p>
                <article class="pm-entry" v-for="p in detail.payments" :key="p.id">
                  <ReceiptText :size="18"/>
                  <div>
                    <strong>{{money(p.amount,member.currency)}} · {{paymentMethods[p.method] || p.method}}</strong>
                      <small>{{date(p.paid_on)}}<template v-if="p.reference"> · {{p.reference}}</template>
                    </small>
                    <small v-if="p.platform_fee_minor!=null">{{p.method==='stripe'?'Bookboll fee':'System fee'}}{{p.platform_fee_rate!=null?' ('+Number(p.platform_fee_rate)+'%)':''}} · {{money(p.platform_fee,member.currency)}}</small>
                    <small v-if="p.voided_at">Voided · {{p.void_reason}}</small>
                  </div>
                  <button v-if="collect&&!p.voided_at&&p.method!=='stripe'" class="pm-link" @click="voiding=p.id;reason=''">Void record</button>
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
              <form v-if="manage && hasAttendanceWindow" class="pm-form-block" @submit.prevent="recordAttendance()">
                <h3>Record attendance</h3>
                <div class="pm-fields">
                    <label>Class date<input v-model="attendance.attended_on" required type="date" :min="member.starts_on" :max="sessionMax"/>
                  </label>
                    <label>Session<select v-model="sessionChoice" :disabled="classLoading || !!classError">
                      <option v-for="c in classSessions" :key="c.id" :value="String(c.id)">{{c.name}} · {{c.starts_at.slice(0,5)}}–{{c.ends_at.slice(0,5)}}</option>
                      <option value="visit">{{classLoading?'Loading sessions…':'Unscheduled visit'}}</option></select></label></div>
                  <p v-if="classError" role="alert">{{classError}} <button type="button" class="pm-link" @click="loadClasses">Retry sessions</button></p>
                  <label v-if="sessionChoice==='visit' && !classLoading && !classError">Visit name<input v-model.trim="attendance.session" required maxlength="100"/></label>
                <fieldset class="pm-choice">
                  <legend>Attendance</legend>
                  <div>
                    <label v-for="value in ['present','absent','excused']" :key="value">
                      <input type="radio" v-model="attendance.status" :value="value" :disabled="value==='present' && member.status!=='active'"/>{{label(value)}}</label>
                  </div>
                </fieldset>
                  <label>Note (optional)<input v-model="attendance.note" maxlength="500"/>
                </label>
                <button class="btn btn-primary" :disabled="classLoading || !!classError || busy || (attendance.status==='present' && member.status!=='active')">Save attendance</button>
              </form>
              <p v-else-if="manage">Attendance opens {{date(member.starts_on)}}.</p>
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
                  <small>{{a.actor}} · {{new Date(a.time).toLocaleString(undefined,{dateStyle:'medium',timeStyle:'short'})}}</small>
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
              <h2 id="member-editor">{{form.id?'Edit member':'Add offline member'}}</h2>
              <p>{{form.id?form.program_name:'Enrol a member who joined directly with your team.'}}</p>
            </div>
            <button class="btn btn-secondary btn-icon" aria-label="Close member editor" @click="closeEditor">
              <X :size="18"/>
            </button>
          </header>
          <form @submit.prevent="save">
            <div class="pm-body">
              <p v-if="error" role="alert" class="pm-error">{{error}}</p>
              <section v-if="!form.id" class="pm-section">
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
              </section>
              <section class="pm-section">
                <h3>Member details</h3>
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
              <fieldset v-if="!form.id && canCollectAtEnrolment && collect" class="pm-pay-choice pm-section">
                <legend>First payment</legend>
                <label v-for="c in [{id:'later',title:'Collect later',info:'Add the member and leave the balance open.'},{id:'offline',title:'Record money already received',info:(selectedProgram.fee_rates?.offline ?? '—')+'% system fee. Confirm the amount and method in the next step.'},{id:'online',title:'Get a QR code or payment link',info:(selectedProgram.fee_rates?.website ?? '—')+'% platform fee plus gateway costs. The member pays this period online.'}]" :key="c.id" :class="{chosen:paymentStep===c.id}">
                  <input type="radio" v-model="paymentStep" :value="c.id"/>
                  <span>
                    <strong>{{c.title}}</strong>
                    <small>{{c.info}}</small>
                  </span>
                </label>
                <p v-if="terms.interval!=='once'">Your team collects each instalment. For automatic card billing, the member must authorise their card at online signup.</p>
              </fieldset>
              <div v-if="discard" class="pm-notice">
                <strong>Discard unsaved changes?</strong>
                <div class="pm-controls">
                  <button type="button" class="btn btn-secondary" @click="discard=false">Keep editing</button>
                  <button type="button" class="btn btn-secondary" @click="editing=false">Discard</button>
                </div>
              </div>
            </div>
            <footer class="pm-footer">
              <button type="button" class="btn btn-secondary" :disabled="busy" @click="closeEditor">Cancel</button>
                <button class="btn btn-primary" :disabled="busy || (!form.id && !terms)">{{busy?'Saving…':form.id?'Save changes':paymentStep==='later'?'Enrol member':'Enrol and continue'}}<ChevronRight v-if="paymentStep!=='later' && !form.id" :size="15"/>
              </button>
            </footer>
          </form>
        </section>
      </div>
    </Teleport>
  </div>
</template>
<style scoped src="../styles/memberRegister.css"></style>
