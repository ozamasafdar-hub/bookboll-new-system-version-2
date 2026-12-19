<script setup>
import { ref, computed, onMounted, nextTick } from 'vue'
import { AlertTriangle, CheckCircle2, ChevronDown, Clock, Download, History, Inbox, Mail, MessageCircle, Pause, Play, RefreshCw, Search, ShieldCheck, X } from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'
import { deliveryCsv } from '../lib/notificationCenter.js'
import { appLang } from '../lib/autoTranslate.js'
import { tr, local, reference, searchTerm } from '../lib/noticeLanguage.js'

const props=defineProps({ operations:Boolean, preview:Boolean, attention:Boolean })
const emit=defineEmits(['history'])
const root='/admin/notifications/'
const data=ref(null), busy=ref(false), error=ref(''), success=ref(''), history=ref([])
const current=ref(null), modal=ref(null), proof=ref(''), confirmed=ref(false)
const q=ref(''), category=ref(''), filter=ref(props.attention?'attention':'')
const labels=computed(()=>({
  failed:tr('Failed','فشل'), accepted:tr('Accepted by sender','قبله مزود الخدمة'),
  delivered:tr('Delivered','تم التسليم'), bounced:tr('Bounced','مرتجع'), uncertain:tr('Check sender','تحقق من الإرسال'),
  preview:tr('Preview only','معاينة فقط'),suppressed:tr('Skipped','تم التخطي'),retry:tr('Retry queued','بانتظار إعادة المحاولة'),
  pending:tr('Scheduled','مجدول'),checking:tr('Checking','قيد التحقق'),sending:tr('Sending','جارٍ الإرسال'),
  attention:tr('Needs attention','يتطلب إجراء'),waiting:tr('In queue','قيد الانتظار'),paused:tr('Paused','متوقف مؤقتاً')
}))
const choices=computed(()=>({
  retry:tr('Queue retry','إعادة المحاولة'), delivered:tr('Confirm delivery','تأكيد التسليم'), bounced:tr('Record bounce','تسجيل الارتجاع'),
  pause:tr('Pause','إيقاف مؤقت'),resume:tr('Resume','استئناف')
}))
const issues=computed(()=>[
  ['messages',tr('Delivery issues','مشاكل الإرسال'),'history'],
  ['preparation',tr('Receipt or refund preparation failed','تعذّر تجهيز الإيصال أو الاسترداد'),'/payments'],
  ['overdue',tr('Over 15 minutes behind schedule','تأخير أكثر من 15 دقيقة'),'history'],
  ['payouts',tr('Transfers to review','حوالات للمراجعة'),'/payment-setup?payouts=1'],
  ['refunds',tr('Card returns to check','استردادات تحتاج للتحقق'),'/customer-wallets'],
  ['pool',tr('Credit reconciliation','مطابقة أرصدة العملاء'),'/customer-wallets'],
  ['approvals',tr('Reviews waiting over 48 hours','مراجعات تجاوزت 48 ساعة'),'/approvals']
].filter(([key])=>data.value.issues[key]!==0))
const state=row=>row.paused?'paused':row.state==='pending' && row.due*1000<=Date.now()?'waiting':row.state
const tone=row=>['failed','bounced','uncertain'].includes(row.state)?'issue':row.state==='delivered'?'good':''
const date=v=>new Date(v).toLocaleString(appLang.value,{day:'numeric',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit'})
const hint=row=>({
  failed:'Check the sender settings and recipient before retrying.',
  accepted:'The sender accepted the message. Delivery is unconfirmed.',
  uncertain:'Check the sender’s log. Sending again could create a duplicate.',
  bounced:'Check the recipient’s contact details.',
  preview:'Preview blocked external delivery.',
  suppressed:'No message was sent.',
  paused:'Waiting for this category to resume.',
  delivered:'A superadmin verified delivery with the sender.'
}[state(row)]||'')
let sequence=0
async function load(cursors=[]){
  const id=++sequence
  busy.value=true;error.value=''
  try {
    const params=new URLSearchParams()
    if(filter.value)params.set('filter',filter.value)
    if(category.value)params.set('category',category.value)
    if(q.value.trim())params.set('q',searchTerm(q.value))
    if(cursors.length)params.set('before',cursors.at(-1))
    const result=await apiFetch(root+(props.operations?'operations':'deliveries?'+params))
    if(id!==sequence)return
    if(!result.success)throw Error(result.message||'Please try again.')
    data.value=result.data
    history.value=cursors
  } catch(e){ if(id===sequence){data.value=null;error.value=e.message} }
  finally { if(id===sequence)busy.value=false }
}
onMounted(()=>load())
function reset(){
  filter.value='';category.value='';q.value='';load()
}
function download(){
  const url=URL.createObjectURL(new Blob(['\ufeff',deliveryCsv(data.value.rows, appLang.value==='ar' ? {headers:['معرّف الإرسال','المرجع','الرسالة','المستلم','القناة','الحالة','الوقت','المحاولات','المحاولات اليدوية'], format:row=>({...row,label:local(row.label),reference:reference(row.reference),recipient:reference(row.recipient),channel:local(row.channel==='email'?'Email':'WhatsApp'),state:labels.value[state(row)]||row.state})} : null)],{type:'text/csv;charset=utf-8'}))
  const a=document.createElement('a');a.href=url;a.download='bookboll-deliveries.csv';a.click()
  setTimeout(()=>URL.revokeObjectURL(url),1000)
}
async function ask(row,action){
  current.value={row,action};proof.value='';confirmed.value=false;success.value='';error.value=''
  await nextTick();modal.value.showModal()
}
async function submit(){
  if(busy.value||!confirmed.value)return
  const {row,action}=current.value
  const body={confirmed:true,version:row.version}
  if(props.operations)Object.assign(body,{category:row.category,paused:!row.paused})
  else Object.assign(body,{action,...(action==='retry'?{}:{reference:proof.value.trim()})})
  busy.value=true
  try{
    const result=await apiFetch(root+(props.operations?'operations':'deliveries/'+row.id),{method:props.operations?'PUT':'POST',body})
    if(!result.success)throw Error(result.message||'Refresh and try again.')
    success.value=result.message
    modal.value.close()
    await load(history.value)
  }catch(e){error.value=e.message;modal.value.close()}
  finally{busy.value=false}
}
</script>

<template>
<section class="delivery" :data-no-translate="appLang==='ar'?'':null" :aria-busy="busy">
  <div class="bar">
    <h2><ShieldCheck v-if="operations"/><History v-else/>{{ operations?tr('Service operations','متابعة الخدمات'):tr('Delivery history','سجل الإرسال') }}</h2>
    <button :disabled="busy" @click="load(history)" :aria-label="local('Refresh')"><RefreshCw/></button>
    <button v-if="data?.export" :disabled="busy||!data.rows.length" @click="download"><Download/>{{tr('Export page','تصدير الصفحة')}}</button>
  </div>
  <p v-if="preview" class="note">{{tr('Preview records attempts without sending messages.','تُسجّل المحاولات دون إرسال رسائل في المعاينة.')}}</p>
  <p role="alert" v-if="error">{{local(error)}}</p>
  <p role="status" v-if="success">{{local(success)}}</p>
  <p v-if="!data&&busy" role="status">{{tr('Loading…','جارٍ التحميل…')}}</p>
  <template v-if="operations && data">
    <div class="signals">
      <h3>{{tr('Needs attention','يتطلب إجراء')}}</h3>
      <p v-if="!issues.length"><CheckCircle2/> {{tr('No open issues','لا توجد مشاكل حالياً')}}</p>
      <component v-for="[key,title,path] in issues" :key="key" :is="path==='history'?'button':'router-link'"
        :to="path==='history'?undefined:path" class="issueLink" @click="path==='history'&&emit('history',key)">
        <AlertTriangle/>{{title}}<strong>{{data.issues[key]===null?tr('Unavailable','غير متاح'):key==='pool'?tr('Check balance','تحقق من الرصيد'):data.issues[key]}}</strong>
      </component>
      <small>{{tr('Financial and approval checks refresh every five minutes.','تُحدّث البيانات المالية والمراجعات كل خمس دقائق.')}}</small>
    </div>
    <details class="controls">
      <summary>{{tr('Delivery controls','ضوابط الإرسال')}} <span>{{data.controls.filter(c=>c.paused).length}} {{tr('paused','متوقفة')}}</span></summary>
      <p>{{tr('Control queued email and WhatsApp by category. Inbox updates stay on.','تحكم برسائل البريد وواتساب حسب الفئة. يظل صندوق الوارد نشطاً.')}}</p>
      <div v-for="c in data.controls" :key="c.category" class="control">
        <strong>{{local(c.label)}}</strong><small>{{c.paused?labels.paused:tr('Active','نشط')}}</small>
        <button :disabled="busy" @click="ask(c,c.paused?'resume':'pause')"><Play v-if="c.paused"/><Pause v-else/>{{c.paused?choices.resume:choices.pause}}</button>
      </div>
    </details>
  </template>
  <template v-else-if="!operations && data">
    <form class="filters" @submit.prevent="load()">
      <label><Search/><input v-model="q" type="search" maxlength="80" :placeholder="tr('Message or reference','الرسالة أو المرجع')" :aria-label="local('Message or reference')"/></label>
      <select v-model="category" :aria-label="local('Category')" @change="load()"><option value="">{{tr('All categories','كل الفئات')}}</option><option v-for="(v,k) in data.categories" :key="k" :value="k">{{local(v)}}</option></select>
      <select v-model="filter" :aria-label="local('Status')" @change="load()"><option value="">{{tr('All statuses','كل الحالات')}}</option><option v-for="k in ['attention','waiting','failed','uncertain','accepted','delivered','bounced','suppressed','preview']" :key="k" :value="k">{{labels[k]}}{{ k==='attention'?' ('+data.attention+')':'' }}</option></select>
      <button type="submit" class="primary" :disabled="busy">{{tr('Search','بحث')}}</button>
    </form>
    <div class="count"><span>{{tr('Page','صفحة')}} {{history.length+1}} · {{data.rows.length}} {{tr('records','سجل')}}</span>
      <button @click="reset" v-if="q||filter||category">{{tr('Clear filters','إلغاء التصفية')}}</button>
      <button v-else-if="data.attention" @click="filter='attention';load()">{{labels.attention}} ({{data.attention}})</button>
    </div>
    <p v-if="!data.rows.length" class="empty"><Inbox/>{{tr('No matching deliveries','لا توجد نتائج')}}</p>
    <details class="record" v-for="row in data.rows" :key="row.id+'-'+row.version">
      <summary>
        <span class="glyph"><MessageCircle v-if="row.channel==='whatsapp'"/><Mail v-else/></span>
        <span class="subject"><b>{{local(row.label)}}</b><small><bdi>{{reference(row.reference)}}</bdi> · {{reference(row.recipient)}}</small></span>
        <time :datetime="row.at">{{date(row.at)}}</time>
        <span class="state" :class="tone(row)">{{labels[state(row)]||row.state}}</span>
        <ChevronDown class="chev"/>
      </summary>
      <div class="info">
        <small>{{local('Delivery')}} <bdi>#{{row.id}}</bdi> · {{local(row.channel==='email'?'Email':'WhatsApp')}} · {{tr(row.attempts+' attempts','المحاولات '+row.attempts)}} · {{tr(row.recoveries+' manual retries','إعادة المحاولة يدويًا '+row.recoveries)}}</small>
        <small v-if="['retry','pending'].includes(row.state)&&!row.paused">{{tr('Scheduled for','موعد الإرسال')}} {{ date(row.due*1000) }}</small>
        <p v-if="row.reason||hint(row)">{{local(row.reason)}} {{local(hint(row))}}</p>
        <div class="actions" v-if="row.actions.length"><button v-for="a in row.actions" :key="a" @click="ask(row,a)" :disabled="busy">{{choices[a]}}</button></div>
      </div>
    </details>
    <div class="pages" v-if="history.length||data.more">
      <button :disabled="busy||!history.length" @click="load(history.slice(0,-1))">{{tr('Previous','السابق')}}</button>
      <button :disabled="busy||!data.more" @click="load([...history,data.rows.at(-1).id])">{{tr('Next','التالي')}}</button>
    </div>
  </template>
  <dialog ref="modal" aria-labelledby="confirm-notice" @cancel="busy&&$event.preventDefault()">
    <form v-if="current" @submit.prevent="submit">
      <div class="bar"><h2 id="confirm-notice">{{choices[current.action]}} · {{local(current.row.label)}}</h2><button type="button" :aria-label="local('Close')" @click="modal.close()" :disabled="busy"><X/></button></div>
      <p v-if="operations">{{local(current.row.paused?'Queued messages will be checked again before sending.':'New and queued messages will wait. Messages already being sent may finish. Payments and bookings continue.')}}</p>
      <p v-else-if="current.action==='retry'">{{reference(current.row.reference)}} · {{reference(current.row.recipient)}}<br/>{{local('Retry this message only. The original transaction will stay unchanged.')}}</p>
      <label v-else>{{local('Sender record ID')}}<input dir="ltr" required pattern="[A-Za-z0-9_.:\-]{6,96}" maxlength="96" v-model="proof" :placeholder="local('Reference only, no personal data')"/></label>
      <label class="consent"><input type="checkbox" required v-model="confirmed"/>{{local(operations?'Apply to all businesses in this environment.':current.action==='retry'?'I checked the cause of failure.':'I verified this outcome with the sender.')}}</label>
      <button class="primary" :disabled="busy||!confirmed">{{choices[current.action]}}</button>
    </form>
  </dialog>
</section>
</template>
<style scoped>
.delivery{--paper:var(--card,var(--surface,#fff));--ink:var(--text,#152338);--soft:var(--text-muted,#53647c);--edge:var(--border,#d6e0eb);--accent:var(--primary-ink,#1851bf);--tint:color-mix(in srgb,var(--accent) 7%,var(--paper));background:var(--paper);border:1px solid var(--edge);border-radius:16px;color:var(--ink);font-size:14px;line-height:1.48;margin-block:12px 20px;overflow-wrap:anywhere;min-width:0}
.delivery *{box-sizing:border-box;min-width:0}
.delivery svg{width:17px;height:17px;flex:none}
.bar,.actions,.pages,.count,.control,.issueLink,.filters label,.consent{display:flex;align-items:center;gap:10px}
.bar,.count,.pages{padding:16px 20px;flex-wrap:wrap}
.bar h2{display:flex;gap:9px;align-items:center;font-size:17px;line-height:1.35;margin:0;margin-inline-end:auto}
.delivery button,.delivery select,.filters label,dialog input:not([type=checkbox]){border:1px solid var(--edge);border-radius:9px;background:var(--paper);color:var(--ink);padding:9px 12px;font:inherit;min-height:42px;max-width:100%}
.delivery button{display:inline-flex;justify-content:center;align-items:center;gap:6px;font-weight:650;cursor:pointer;color:var(--accent)}
.delivery button:disabled{opacity:.5;cursor:default}
.delivery button.primary{color:white;background:#2056ca;border-color:transparent}
.delivery :is(summary,button,a):hover:not(:disabled,.primary){background:var(--tint)}
.delivery :is(button,summary,a,select,input):focus-visible,.filters label:focus-within{outline:2px solid var(--accent);outline-offset:2px}
.delivery p{margin:0 20px 14px}
.delivery small,.note,.count,time{display:block;font-size:13px;color:var(--soft)}
.filters{display:grid;grid-template-columns:minmax(160px,1.6fr) 1fr 1fr auto;gap:8px;padding-inline:20px}
.filters input{appearance:none;flex:1;color:inherit;background:none;border:none;font:inherit;outline:none!important;padding:0;width:100%}
.filters label{color:var(--soft)}
.delivery .count,.pages{display:flex;justify-content:space-between;min-height:51px;gap:4px;padding-block:7px}
.count button{border:0;padding:6px;min-height:36px;font-size:13px}
.record,.controls,.pages,.control{border-top:1px solid var(--edge)}
summary{list-style:none;cursor:pointer;padding:15px 20px}
summary::-webkit-details-marker{display:none}
.record summary{display:grid;grid-template-columns:36px minmax(170px,1fr) minmax(130px,auto) minmax(125px,auto) 18px;align-items:center;gap:14px}
.glyph{background:var(--tint);color:var(--accent);display:grid;place-items:center;width:36px;height:36px;border-radius:10px}
.subject small{margin-top:3px}
.state{font-size:12px;font-weight:700;justify-self:end;padding:4px 9px;color:var(--accent);background:var(--tint);border-radius:7px}
.issue,.issueLink,[role=alert]{color:#a03916}
.good,[role=status]{color:#07705c}
:global(.adm-dark) .delivery .issue,:global(.adm-dark) .delivery .issueLink,:global(.adm-dark) .delivery [role=alert]{color:#ffb39d}
:global(.adm-dark) .delivery .good,:global(.adm-dark) .delivery [role=status]{color:#62e3b6}
.state.issue,.state.good{background:color-mix(in srgb,currentColor 10%,var(--paper))}
details[open] .chev{transform:rotate(180deg)}
details[open] summary,.info{background:var(--tint)}
.info{padding:0 20px 16px;padding-inline-start:70px}
.info p,.signals p,dialog p{margin:10px 0}
.actions{margin-top:12px;flex-wrap:wrap}
.signals{padding:0 20px 18px}
.signals h3{font-size:15px;margin:4px 0}
.delivery .issueLink{display:flex;text-decoration:none;border:none;padding:12px 0;width:100%;justify-content:flex-start;border-bottom:1px solid var(--edge);border-radius:0;font-weight:600;text-align:start}
.issueLink strong,.control small{margin-inline-start:auto}
.signals small{margin-top:10px}
.controls summary{font-weight:700;list-style:revert}
.controls summary span{margin-inline-start:8px;color:var(--soft);font-weight:400}
.control{padding:12px 20px}
.empty{text-align:center;padding:24px 0}
dialog{margin:auto;border:1px solid var(--edge);border-radius:16px;background:var(--paper);color:var(--ink);width:min(92vw,430px);padding:22px}
dialog::backdrop{background:#07193288}
dialog .bar{padding:0;flex-wrap:nowrap}
dialog .consent{margin:18px 0}
dialog input:not([type=checkbox]),dialog .primary{width:100%}
dialog input[type=checkbox]{flex:none;width:18px;height:18px}
@media(max-width:980px){
.filters{grid-template-columns:1fr 1fr}
.filters label,.filters button{grid-column:span 2}
.record summary{grid-template-columns:32px 1fr 18px;gap:6px 10px}
.subject{grid-column:2}
.chev{grid-area:1/3}
time,.state{grid-column:2;justify-self:start}
.info{padding:8px 14px 14px}
.delivery .bar,.count,.filters,summary,.control,.pages{padding-inline:12px}
.delivery select,.filters input{font-size:16px}
.delivery .control{flex-wrap:wrap}
}
@media(max-width:420px){.filters select{grid-column:span 2}.bar h2{flex-basis:100%}.delivery .bar{gap:5px}}
</style>
