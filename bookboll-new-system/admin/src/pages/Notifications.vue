<script setup>
import { appLang } from '../lib/autoTranslate.js'
import { local, tr } from '../lib/noticeLanguage.js'
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { Landmark, FileText, Bell, Users, History, Mail, SlidersHorizontal, LockKeyhole, ChevronDown, CalendarCheck,
  CalendarClock, CalendarX, Clock, Receipt, Search, Check, MessageCircle, RotateCcw, Send, Inbox,
  CheckCheck, AlertTriangle, GraduationCap, Building2, ClipboardCheck } from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'
import { pushToast } from '../lib/toast.js'
import { markDirty, clearDirty } from '../lib/unsavedGuard.js'
import { builtinSettings, deepMerge, NOTIFICATION_EVENTS as events, renderPreview, TEMPLATE_VARS } from '../lib/notificationTemplates.js'
import { teamPreview, overrides } from '../lib/notificationCenter.js'
import PlatformActions from '../components/PlatformActions.vue'
import DeliveryHistory from '../components/DeliveryHistory.vue'
import ChatNotificationSettings from '../components/ChatNotificationSettings.vue'

const route=useRoute()
const endpoint='/admin/notifications/center'
const attention=ref(false), staffRoutes=ref({})
const staffLabels={signup:'New business signups',listing:'Listings awaiting approval',program:'Programs awaiting approval',venue:'Venues awaiting approval'}
const staffIcons={signup:Building2,listing:ClipboardCheck,program:GraduationCap,venue:Building2}
const tab=ref('mine'), data=ref(null), loading=ref(true), busy=ref(false), error=ref('')
const prefs=ref({}), routes=ref({}), settings=ref({}), defaults=ref({}), saved=ref('')
const expanded=ref(''), query=ref(''), audience=ref('client'), channel=ref('email')
const copy=x=>JSON.parse(JSON.stringify(x))
const icons={daily_digest:CalendarClock,payout_ready:Landmark,payout_updates:Landmark,payout_pdf:FileText,CalendarCheck,CalendarClock,CalendarX,Clock,Receipt,booking_new:CalendarCheck,booking_cancelled:CalendarX,
  payment_received:Receipt,member_new:GraduationCap,...Object.fromEntries(Object.entries(staffIcons).map(([k,v])=>['platform_'+k,v]))}
const roles={owner:'Owner',facility_admin:'Manager',provider_supervisor:'Supervisor',staff:'Staff',provider_viewer:'Viewer',provider_admin:'Admin'}
watch(()=>route.query.tab,id=>{if(data.value && tabs.value.some(t=>t[0]===id))switchTab(id)})
const tabs=computed(()=>[
  ['mine','My alerts',Bell],
  ...(data.value.manage ? [['messages',data.value.platform?'Defaults':'Customer messages',Mail]] : []),
  ...(data.value.team ? [['team','Team alerts',Users]] : []),
  ...(data.value.operations || data.value.actionTypes?.length ? [['operations','Operations',SlidersHorizontal]] : []),
  ...(!data.value.readOnly ? [['history','Delivery history',History]] : []),
])
const path=computed(()=>data.value.platform?'/admin/notification-templates':'/business/notification-templates')
const state=computed(()=>JSON.stringify([prefs.value,routes.value,settings.value,staffRoutes.value]))
const dirty=computed(()=>!!saved.value && saved.value!==state.value)
watch(dirty,v=>v?markDirty():clearDirty())
const audienceName=computed(()=>audience.value==='client'?'Customers':'Team')
const active=computed(()=>settings.value.events?.[expanded.value]?.[audience.value]?.[channel.value])
const baseline=computed(()=>defaults.value.events?.[expanded.value]?.[audience.value]?.[channel.value])
const locked=(key)=>audience.value==='client' && channel.value==='email' && key!=='booking_reminder'
const matches=(...parts)=>parts.some(text=>[text,local(text)].some(value=>value.toLowerCase().includes(query.value.trim().toLowerCase())))
const guides=[
  {key:'membership',label:'Memberships',icon:GraduationCap,desc:'Enrolment, trial and renewal reminders, payments and cancellations',
    lines:[['Joining','Confirmation and a receipt when paid.'],['Renewals','The next automatic charge date or instructions for manual payment.'],['Payment issues','Failed payment and restored access.'],['Access','Pauses, scheduled cancellations and end dates.']]},
  {key:'requests',label:'Requests and payment links',icon:CalendarClock,desc:'Pending bookings, payment deadlines and balance due',
    lines:[['Booking requests','Customers see when a booking is still awaiting confirmation.'],['Payment links','Customers with an email on file get the link and any deadline.'],['Receipts','Payment at confirmation includes the receipt. Later payments get a separate receipt.']]}
]
const visibleGuides=computed(()=>tab.value==='messages'&&audience.value==='client' ? guides.filter(g=>matches(g.label,g.desc,...g.lines.flat())):[])
const shown=computed(()=>events.filter(e=>matches(e.label,e.desc)))
const roleList=computed(()=>[...new Set(data.value.people.map(p=>p.role))])
const availableKeys=['customer_name','customer_first_name','business_name','venue','venue_address','listing','date','start_time','end_time','booking_code','players','amount','currency','deposit_amount','balance_due','payment_method','booking_link','cancel_link']
const tokens=TEMPLATE_VARS.flatMap(g=>g.vars).filter(v=>availableKeys.includes(v.code.slice(1,-1)))
const groups=computed(()=>[
  ['Inbox',{...data.value.personal,daily_digest:'Group routine inbox updates by day'},Bell],['Payouts',data.value.finance||{},Landmark],['Email',data.value.emails,Mail]
].map(([name,list,icon])=>[name,Object.entries(list).filter(([,v])=>matches(v)),icon]).filter(([,list])=>list.length))
function preview(key){
  const emailOnly=['booking_changed','booking_reminder'].includes(key)
  if (emailOnly&&!data.value.channels[key]) return {recipients:[],excluded:0}
  return teamPreview(data.value.people,routes.value,key,emailOnly)
}
function ruleFor(key){
  const raw=data.value.routes[key] || {roles:['owner'],people:[]}
  return {roles:raw.roles.filter(r=>roleList.value.includes(r)),people:raw.people.filter(id=>data.value.people.some(p=>p.id===id))}
}
function reset(){const k=expanded.value;settings.value.events[k][audience.value][channel.value]=copy(baseline.value)}
function switchTab(id){
  if (id===tab.value) return
  if (dirty.value) { pushToast('Save or discard changes before switching tabs.','error');return }
  attention.value=false
  tab.value=id; expanded.value='';query.value='';error.value='';channel.value='email';audience.value='client'
}
async function load(initial=false){
  loading.value=true; error.value=''
  try {
    const res=await apiFetch(endpoint)
    if (!res.success) throw Error(res.message||'Could not load notification settings.')
    data.value=res.data
    prefs.value={...res.data.preferences}
    staffRoutes.value={...res.data.staffRoutes}
    routes.value=Object.fromEntries(events.map(e=>[e.key,ruleFor(e.key)]))
    if (res.data.manage) {
      const t=await apiFetch(path.value)
      if(!t.success) throw Error(t.message||'Could not load messages.')
      defaults.value=deepMerge(builtinSettings(),t.data.platform||{})
      settings.value=deepMerge(copy(defaults.value),t.data.templates||{})
    }
    if(initial)tab.value=tabs.value.find(([id])=>id===route.query.tab)?.[0]||'mine'
    saved.value=state.value
    clearDirty()
  } catch(e){error.value=e.message;data.value=null}
  finally{loading.value=false}
}
onMounted(()=>load(true))
async function save(){
  if(busy.value||data.value.readOnly||!dirty.value)return
  busy.value=true;error.value=''
  try{
    const staff=tab.value==='messages'&&audience.value==='platform'
    const templates=tab.value==='messages'&&!staff
    const changed=events.filter(e=>JSON.stringify(routes.value[e.key])!==JSON.stringify(ruleFor(e.key)))
    const body=staff ? {version:data.value.version,staffRoutes:staffRoutes.value} : templates ? {templates:{events:{},...overrides(settings.value,defaults.value)}} :
      {version:data.value.version,...(tab.value==='mine'?{preferences:prefs.value}:{routes:Object.fromEntries(changed.map(e=>[e.key,routes.value[e.key]]))})}
    const res=await apiFetch(templates?path.value:endpoint,{method:'PUT',body})
    if(!res.success)throw Error(res.message||'Could not save. Try again.')
    pushToast(local('Notification settings saved'),'success')
    await load()
  } catch(e){error.value=e.message}
  finally{busy.value=false}
}
async function sample(){
  busy.value=true
  try {
    const res=await apiFetch('/admin/notifications/sample',{method:'POST',body:{event:expanded.value}})
    pushToast(local(res.message||(res.success?'Test accepted':'Could not send test.')),res.success?'success':'error')
  } finally {busy.value=false}
}
const waiting=e=>data.value.channels[e] || !['booking_reminder','booking_changed'].includes(e)
const muted=k=>k.startsWith('email_platform_') ? !prefs.value[k.slice(6)] : k==='payout_pdf' ? prefs.value.payout_updates===false : prefs.value[{email_booking_confirmation:'booking_new',email_booking_cancelled:'booking_cancelled',email_payment_receipt:'payment_received'}[k]]===false
</script>

<template>
<div class="page nc" :data-no-translate="appLang==='ar'?'':null">
  <header><h1>{{local("Notifications")}}</h1><span v-if="data?.readOnly" class="tag"><LockKeyhole/> {{local("View only in support mode")}}</span></header>
  <p v-if="loading" role="status">{{local("Loading notifications…")}}</p>
  <div v-else-if="!data" role="alert">{{local(error)}} <button class="link" @click="load(true)">{{local("Try again")}}</button></div>
  <template v-else>
    <nav :aria-label="local('Notification settings')">
      <button v-for="[id,label,icon] of tabs" :key="id" :aria-pressed="id===tab" @click="switchTab(id)"><component :is="icon"/>{{local(label)}}</button>
    </nav>
    <p v-if="error" class="bad" role="alert">{{local(error)}}</p>
    <DeliveryHistory v-if="tab==='history'" :attention="attention" :preview="data.preview" :key="'history'" />
    <section v-else-if="tab==='operations'">
      <PlatformActions v-if="data.actionTypes?.length"/>
      <DeliveryHistory v-if="data.operations" operations :preview="data.preview" :key="'operations'" @history="key=>{switchTab('history');attention=key==='messages'}"/>
      <ChatNotificationSettings v-if="data.operations"/>
    </section>
    <template v-else>
      <div class="tools">
        <label class="find"><Search/><input v-model="query" type="search" :aria-label="local('Search notifications')" :placeholder="local('Search notifications')" /></label>
        <div class="segment" v-if="tab==='messages'"><button v-for="(label,k) in {client:'Customers',provider:'Team',...(data.staffRoutes?{platform:'Platform team'}:{})}" :key="k" :aria-pressed="audience===k" @click="dirty ? pushToast(local('Unsaved changes'),'error') : (audience=k,channel='email',expanded='',query='')">{{local(label)}}</button></div>
      </div>
      <fieldset :disabled="busy||data.readOnly" v-if="tab==='mine'">
        <section class="panel" v-for="[title,rows,icon] in groups" :key="title">
          <h2><component :is="icon"/>{{local(title)}}</h2>
          <p v-if="title==='Payouts'" class="finance-copy">{{data.finance.payout_updates?local('Get updates in your inbox and by email.'):local('Owners always receive transfer updates.')}} {{local('Reports open securely in your wallet.')}}</p>
          <label class="line pref" v-for="[key,label] in rows" :key="key">
            <span class="glyph"><component :is="icons[key]||Mail"/></span>
            <span class="grow">{{local(label)}}<small v-if="muted(key)">{{key==='payout_pdf'?local('Turn on payout updates first.'):local('Turn on this inbox alert to receive email.')}}</small></span>
            <input type="checkbox" role="switch" :aria-label="local(title)+' · '+local(label)" v-model="prefs[key]" :disabled="muted(key)">
          </label>
        </section>
        <section v-if="data.actionTypes?.length && !query" class="panel">
          <h2><LockKeyhole/>{{local('Always sent')}}</h2>
          <div v-if="data.actionTypes.includes('payout')" class="line"><span class="glyph"><Landmark/></span><span class="grow">{{local('Payout requests and transfer issues')}}<small>{{local('Only authorised super admins can review payouts.')}}</small></span></div>
          <div class="line"><span class="glyph"><CalendarClock/></span><span class="grow">{{local('Overdue reviews')}}<small>{{local('One inbox reminder per day after 48 hours.')}}</small></span></div>
        </section>
        <p v-if="!groups.length&&query" class="empty">{{local("No matching alerts")}}</p>
        <div v-if="!query&&!data.actionTypes?.length" class="note"><LockKeyhole/><div><b>{{local("Always sent")}}</b><small>{{local("Account security and required updates for your role.")}}</small></div></div>
      </fieldset>
      <fieldset v-else-if="audience==='platform'" :disabled="busy||data.readOnly">
        <p>{{local('Applications go to global reviewers. Other reviews follow staff assignments.')}}</p>
        <section class="panel">
          <h2><Mail/>{{local('Optional email alerts')}}</h2>
          <p class="finance-copy">{{local('Staff can opt in with a verified email.')}}</p>
          <template v-for="(label,key) in staffLabels" :key="key">
            <label v-if="matches(label)" class="line pref">
              <span class="glyph"><component :is="staffIcons[key]"/></span><span class="grow">{{local(label)}}</span>
              <input type="checkbox" role="switch" :aria-label="local(label)" v-model="staffRoutes[key]">
            </label>
          </template>
          <div v-if="!Object.values(staffLabels).some(label=>matches(label))" class="empty">{{local('No matching alerts')}}</div>
        </section>
        <div class="note"><LockKeyhole/><div><b>{{local('Payout requests and transfer issues')}}</b><small>{{local('Only authorised super admins can review payouts.')}}</small></div></div>
      </fieldset>
      <template v-else>
        <p v-if="tab==='team'">{{local("Choose roles or people. Each person receives alerts only for their assigned records.")}}</p>
        <p v-else-if="audience==='provider'">{{local("Set email delivery for the team. WhatsApp goes to the owner only.")}}</p>
        <p v-else>{{local("Bookboll sends required emails. Open a message to preview it or adjust optional alerts.")}}</p>
        <div class="panel list">
          <div v-if="!shown.length&&!visibleGuides.length" class="empty">{{local("No matching notifications")}}</div>
          <article v-for="g in visibleGuides" :key="g.key" class="service-guide">
            <button class="line trigger" :aria-expanded="expanded===g.key" @click="expanded=expanded===g.key?'':g.key">
              <span class="glyph" :class="g.key"><component :is="g.icon"/></span>
              <span class="grow"><b>{{local(g.label)}}</b><small>{{local(g.desc)}}</small></span>
              <span class="tag"><Mail/>{{local("Email")}}</span><ChevronDown class="chev"/>
            </button>
            <div class="expanded" v-if="expanded===g.key">
              <label v-if="g.key==='membership'" class="line timing">{{local("Trial and renewal reminders")}}
                <select v-model.number="settings.membership_notice_days" :disabled="busy||data.readOnly">
                  <option v-for="n in [1,3,7]" :key="n" :value="n">{{tr(n+' day'+(n===1?'':'s')+' before',n===1?'قبل يوم واحد':'قبل '+n+' أيام')}}</option>
                </select>
              </label>
              <small v-if="g.key==='membership'">{{local("9 am local time. Customers can turn off reminders in My account.")}}</small>
              <div v-for="[title,description] in g.lines" :key="title" class="guide-item"><b>{{local(title)}}</b><small>{{local(description)}}</small></div>
            </div>
          </article>
          <article v-for="ev in shown" :key="ev.key">
            <button class="line trigger" :aria-expanded="expanded===ev.key" @click="expanded=expanded===ev.key?'':ev.key;channel='email'">
              <span class="glyph" :class="ev.key"><component :is="icons[ev.icon]"/></span>
              <span class="grow"><b>{{local(ev.label)}}</b><small>{{local(ev.desc)}}</small></span>
              <span class="tag" v-if="tab==='team'">{{preview(ev.key).recipients.length}} {{tr('eligible','مؤهلون')}}</span>
              <span class="tag" v-else-if="audience==='client'&&ev.key!=='booking_reminder'"><LockKeyhole/>{{local("Always sent")}}</span>
              <span v-else class="tag" :class="{yes:settings.events[ev.key][audience].email.on}">{{settings.events[ev.key][audience].email.on?tr('Email on','البريد مفعّل'):tr('Email off','البريد متوقف')}}</span>
              <ChevronDown class="chev"/>
            </button>
            <div class="expanded" v-if="expanded===ev.key">
              <template v-if="tab==='team'">
                <fieldset :disabled="data.readOnly||busy">
                  <legend>{{local("Include roles")}}</legend>
                  <div class="picks"><label v-for="r in roleList" :key="r"><input type="checkbox" v-model="routes[ev.key].roles" :value="r">{{local(roles[r]||r.replaceAll('_',' '))}}</label></div>
                  <details><summary>{{local("Add specific people")}}</summary>
                    <label class="person" v-for="p of data.people" :key="p.id"><input type="checkbox" :value="p.id" v-model="routes[ev.key].people">{{p.name}} · {{local(roles[p.role]||p.role)}}</label>
                  </details>
                </fieldset>
                <section class="sample" aria-live="polite">
                  <b><Users/> {{local("Who can receive this")}}</b>
                  <p v-if="!waiting(ev.key)">{{local("Email is off. Enable it under Customer messages → Team.")}}</p>
                  <p v-else-if="!preview(ev.key).recipients.length">{{local("No eligible recipients selected.")}}</p>
                  <div class="who" v-for="p of preview(ev.key).recipients" :key="p.id">
                    <div>{{p.name}}<small v-if="p.venues.length||p.listings.length||p.programs.length">{{local("Assigned records only")}}</small></div>
                    <small>{{!['booking_reminder','booking_changed'].includes(ev.key)?local('Inbox'):''}} {{data.channels[ev.key]&&p.email.includes(ev.key)?local('Email'):''}}</small>
                  </div>
                  <small v-if="preview(ev.key).excluded">{{preview(ev.key).excluded}} {{local('excluded by permissions or personal preferences.')}}</small>
                </section>
              </template>
              <template v-else>
                <div class="segment"><button v-for="(label,k) in {email:'Email',whatsapp:'WhatsApp'}" :key="k" :aria-pressed="channel===k" @click="channel=k">{{local(label)}}</button></div>
                <div v-if="locked(ev.key)" class="note"><LockKeyhole/>{{local("Bookboll manages the payment details and secure links.")}}</div>
                <fieldset v-else :disabled="data.readOnly||busy">
                  <label class="line">{{local(audienceName)}} · {{channel==='email'?local('Email'):local('WhatsApp')}}<input type="checkbox" role="switch" v-model="active.on"></label>
                  <label v-if="ev.remind" class="line">{{local("Send before the booking")}}<select v-model.number="settings.remind_before_days"><option v-for="h of [3,12,24,48,72]" :key="h" :value="h/24">{{h}} {{tr('hours',h===3?'ساعات':'ساعة')}}</option></select></label>
                  <label>{{local("Message")}}<textarea dir="auto" rows="5" maxlength="4000" v-model="active.body"></textarea></label>
                  <details><summary>{{local("Insert a detail")}}</summary><div class="picks"><button v-for="v of tokens" :key="v.code" @click="active.body+=' '+v.code">{{local(v.label)}}</button></div></details>
                  <div class="line"><small>{{ overrides(active,baseline)?local('Custom message'):data.platform?local('Default message'):local('Inherited default') }}</small><button class="link" @click="reset"><RotateCcw/>{{local("Reset to default")}}</button></div>
                </fieldset>
                <section class="sample"><b><Mail/> {{local("Sample preview")}}</b><div class="body" data-no-translate dir="auto">{{renderPreview(active.body)}}</div>
                  <button v-if="channel==='email'&&data.canTest" class="link" :disabled="busy" @click="sample"><Send/>{{data.preview?local('Simulate test email'):local('Send test to my email')}}</button>
                  <small v-else-if="channel==='email'&&!data.readOnly">{{local("Verify your account email to send a test.")}}</small>
                </section>
              </template>
            </div>
          </article>
        </div>
      </template>
      <div class="savebar" v-if="dirty"><span>{{local("Unsaved changes")}}</span><button class="link" :disabled="busy" @click="load()">{{local("Discard")}}</button><button class="btn btn-primary" :disabled="busy" @click="save"><Check/>{{busy?local('Saving…'):local('Save changes')}}</button></div>
    </template>
  </template>
</div>
</template>
<style scoped>
.nc{max-width:1050px;margin:0 auto;color:var(--text);padding-bottom:90px}
.nc header,.nc nav,.tools,.line,.note,.savebar,.who,.picks,.person,.nc h2,.segment,.find,.nc button,.tag,.sample>b{display:flex;align-items:center;gap:10px}
.nc header,.tools,.line,.who{justify-content:space-between}
.service-guide .guide-item{margin-top:14px}
.service-guide .timing{flex-wrap:wrap;padding:0;font-weight:600}
.service-guide .glyph.membership{background:#e7f6ef;color:#086451}
.adm-dark .nc .service-guide .glyph.membership{background:#153a37;color:#75dec2}
.nc h1{font-size:26px;letter-spacing:-.7px;margin:0}
.nc p.finance-copy{padding:0 16px;margin:0 0 12px;font-size:13px;color:var(--text-muted)}
.nc h2{margin:0;padding:16px 20px;font-size:16px}
.nc svg{width:17px;height:17px;flex:none}
.nc button,summary{cursor:pointer;font:inherit;color:inherit;background:none;border:0}
.nc :focus-visible{outline:3px solid var(--primary);outline-offset:3px}
.nc nav{margin:14px 0 22px;border-bottom:1px solid var(--border);gap:22px;flex-wrap:wrap}
.nc nav button{font-size:14px;font-weight:600;color:var(--text-muted);padding:12px 1px;border-bottom:3px solid transparent}
.nc nav button[aria-pressed=true]{border-color:var(--primary);color:var(--primary-ink)}
.nc small,.nc p{display:block;color:var(--text-muted);font-weight:400;line-height:1.55;font-size:13px;margin:3px 0}
.nc p{margin:0 0 15px}
.tools{margin-bottom:16px;flex-wrap:wrap}
.find,.nc textarea,.nc select,.panel,.sample,.savebar{border:1px solid var(--border);background:var(--surface);border-radius:13px}
.find{max-width:420px;width:100%;padding:0 14px;color:var(--text-muted);height:44px}
.find input{background:transparent;color:var(--text);border:0;outline:none;min-width:0;width:100%;font-size:14px}
.find:focus-within{border-color:var(--primary)}
.panel{overflow:hidden;margin-bottom:16px}
.line{padding:15px 20px;text-align:start;width:100%;gap:14px;font-size:14px}
.pref,.trigger{cursor:pointer}
.pref,article+article,.panel>.line{border-top:1px solid var(--border)}
.nc .trigger:hover,.nc .pref:hover,.trigger[aria-expanded=true],.expanded{background:color-mix(in srgb,var(--primary) 4%,var(--surface))}
.trigger[aria-expanded=true] .chev{transform:rotate(180deg)}
.grow{flex:1;min-width:0;overflow-wrap:anywhere}
.glyph,.tag,.segment button[aria-pressed=true],.note,.picks label:has(:checked){color:var(--primary-ink);background:color-mix(in srgb,var(--primary) 10%,var(--surface))}
.glyph{height:38px;width:38px;display:grid;place-items:center;border-radius:11px;flex:none}
.tag{display:inline-flex;padding:6px 9px;border-radius:8px;font-weight:600;font-size:12px;gap:5px}
.tag svg{width:13px;height:13px}
.yes,.payment_receipt{color:#06745b;background:#dcf6ed}
.booking_cancelled,.bad{color:#ad2942;background:#ffebef}
.booking_reminder{color:#8c5107;background:#fff0cc}
.adm-dark .nc :is(.payment_receipt,.yes){color:#71e3c0;background:#133b39}
.adm-dark .nc :is(.booking_cancelled,.bad){color:#ff9caf;background:#402534}
.adm-dark .nc .booking_reminder{color:#ffd079;background:#393122}
.nc fieldset{min-width:0;margin:0;border:none;padding:0}
.nc legend,.nc label{font-weight:550;font-size:14px}
.nc input{accent-color:var(--primary)}
.nc input[role=switch]{appearance:none;background:#8796a9;width:42px;height:24px;border:0;border-radius:22px;padding:3px;margin:0;flex:none;cursor:pointer}
.nc input[role=switch]:checked{background:var(--primary)}
.nc input[role=switch]:before{display:block;content:'';width:18px;height:18px;border-radius:50%;background:white}
.nc input[role=switch]:checked:before{margin-inline-start:18px}
.nc :disabled:not(fieldset){opacity:.62;cursor:default}
.note{padding:14px;border-radius:10px;font-size:14px;margin-top:14px}
.segment{gap:3px;padding:3px;background:var(--surface);border:1px solid var(--border);border-radius:11px;width:fit-content}
.segment button,.nc .link,.savebar button,summary{font-size:13px;font-weight:600;min-height:36px;padding:8px 12px;border-radius:8px;gap:6px}
.nc .link,summary{color:var(--primary-ink)}
.expanded{padding:4px 24px 20px 72px}
.expanded .line{padding:12px 0;flex-wrap:wrap}
.nc select,.nc textarea{color:var(--text);padding:10px;font:inherit;border-radius:8px}
.nc textarea{display:block;width:100%;margin:8px 0;line-height:1.55;font-weight:400}
.sample{padding:18px;font-size:14px;margin-top:14px;overflow-wrap:anywhere}
.body{white-space:pre-wrap;font-size:14px;line-height:1.55;margin:12px 0}
.picks{flex-wrap:wrap;margin:10px 0}
.picks label,.picks button,.person{display:flex;gap:8px;align-items:center;padding:10px;font-size:13px}
.picks>*{border:1px solid var(--border)!important;border-radius:9px}
.who{padding:10px 0;border-bottom:1px solid var(--border)}
.savebar{position:sticky;bottom:12px;padding:10px 16px;font-size:14px;box-shadow:0 6px 20px #0002;z-index:3}
.savebar span{margin-inline-end:auto}
.savebar .btn{background:var(--primary);color:white;padding:12px 16px;justify-content:center}
.empty{text-align:center;color:var(--text-muted);padding:34px}
@media(max-width:760px){
.nc nav{display:grid;grid-template-columns:1fr 1fr;gap:4px;border:0}
.nc nav button{padding:10px 7px;border:none;border-radius:9px;gap:5px;font-size:13px}
.nc nav button[aria-pressed=true]{background:color-mix(in srgb,var(--primary) 12%,var(--surface))}
.nc .trigger{display:grid;grid-template-columns:auto 1fr auto;gap:6px 10px}
.trigger .tag{grid-column:2;justify-self:start}
.trigger .chev{grid-column:3;grid-row:1}
.line,.expanded{padding:14px}
.nc .expanded{padding-top:4px}
.nc .segment,.find{max-width:none;width:100%}
.segment button{flex:1;justify-content:center;padding-inline:4px;font-size:12px;line-height:1.3}
.nc textarea,.nc select,.find input{font-size:16px}
.nc header,.savebar,.panel>.line{flex-wrap:wrap}
.savebar{bottom:6px;gap:4px}
.savebar .btn{width:100%}
.sample{padding:12px}
}
</style>
