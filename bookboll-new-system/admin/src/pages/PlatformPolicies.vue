<script setup>
import { computed, ref, onMounted, onUnmounted } from 'vue'
import { FileText, Store, ShieldCheck, Search, PencilLine, Eye, History, Columns2, Check, Save, Send, Clock3, ArrowUpRight, AlertTriangle, ChevronDown, ClipboardCheck } from 'lucide-vue-next'
import RuleScope from '../components/RuleScope.vue'
import { apiFetch } from '../lib/api.js'
import { businessBaseUrl, webBaseUrl } from '../lib/appBase.js'
import { appLang } from '../lib/autoTranslate.js'
import { tr } from '../lib/noticeLanguage.js'
import { markDirty, clearDirty } from '../lib/unsavedGuard.js'

const documents = computed(()=>[
  ['customer',tr('Customer terms','شروط العملاء'),FileText,webBaseUrl()+'/terms',tr('Customers · Marketplace, provider sites and checkout','العملاء · السوق ومواقع مقدمي الخدمة والدفع')],
  ['provider',tr('Provider terms','شروط مقدمي الخدمة'),Store,businessBaseUrl()+'/terms',tr('Providers · Business site, signup and dashboard','مقدمو الخدمة · موقع الأعمال والتسجيل ولوحة التحكم')],
  ['privacy',tr('Privacy','الخصوصية'),ShieldCheck,webBaseUrl()+'/privacy-policy',tr('Customers · Marketplace, provider sites and signup','العملاء · السوق ومواقع مقدمي الخدمة والتسجيل')]
])
const modes = computed(()=>[
  ['edit',tr('Edit','تحرير'),PencilLine],['preview',tr('Preview','معاينة'),Eye],
  ['compare',tr('Compare','مقارنة'),Columns2],['history',tr('History','السجل'),History],
  ['review',tr('Review','مراجعة'),ClipboardCheck]
])
const doc = ref('customer'), mode = ref('edit')
const topic = ref(''), search = ref(''), state = ref(null), busy = ref(false), dirty = ref(false)
const error = ref(''), message = ref(''), when = ref(''), reviewed = ref(false), confirmed = ref(false)
const active = computed(()=>documents.value.find(d=>d[0]===doc.value))
const draft = computed(()=>state.value?.draft)
const entries = computed(()=>Object.entries(draft.value?.sections || {}))
const section = computed(()=>draft.value?.sections[topic.value])
const matches = computed(()=>entries.value.filter(([,s])=>Object.values(s).join(' ').toLowerCase().includes(search.value.toLowerCase().trim())))
const latest = computed(()=>state.value?.history[state.value.scheduled?1:0])
const tokens = s => s.match(/\[\[\w+\]\]/g) || []
function resolved(text){
  return text.replace(/\[\[(\w+)\]\]/g,(tag,key)=>{
    const rule = state.value.rules[key]
    return rule ?? tag
  })
}
const field = ref(null)
const required = computed(()=>state.value.tokens[topic.value] || [])
function insert(token){
  const el = field.value
  if(!el || readonly.value || el.value.includes(token))return
  el.setRangeText(token,el.selectionStart,el.selectionEnd,'end')
  section.value.en=el.value
  el.focus()
  edit()
}
function correctTokens(id,text){
  return tokens(text).sort().join()===state.value.tokens[id].slice().sort().join()
}
const pending = computed(()=>entries.value.filter(([id,s])=>!/[a-z]/i.test(s.en.replace(/\[\[\w+\]\]/g,'')) || /\p{Script=Arabic}/u.test(s.en) || !correctTokens(id,s.en)))
const changed = computed(()=>entries.value.filter(([k,s])=>resolved(s.en).trim()!==latest.value?.sections[k]?.en))
const readonly = computed(()=>busy.value || state.value?.scheduled)
const canRelease = computed(()=> !readonly.value && !dirty.value && !state.value.rules_changed && changed.value.length && !pending.value.length && draft.value.summary.trim() && reviewed.value && confirmed.value)
function resetReview(){ reviewed.value=false; confirmed.value=false; when.value='' }
function edit(){
  dirty.value=true
  markDirty()
  resetReview()
  error.value=message.value=''
}
function windowConfirm(){ return window.confirm(tr('Discard unsaved edits?','تجاهل التغييرات غير المحفوظة؟')) }
const target = ref(null)
const everyone = computed(()=>doc.value==='customer' ? 'All customers' : 'All providers')
const audience = computed(()=>({
  scope:target.value?.scope || 'platform', target:target.value?.target, can_edit:true, venues:[],
  labels: target.value ? { [target.value.scope]:state.value?.audience?.label } : {}
}))
function choose(next){
  switchTo(doc.value,next.scope==='platform' ? null : next)
}
function switchTo(id,next=null){
  if(busy.value || (doc.value===id && target.value?.scope===next?.scope && target.value?.target===next?.target)) return
  if(dirty.value && !windowConfirm())return
  dirty.value=false
  clearDirty()
  clearTimeout(timer)
  target.value=next
  resetReview()
  doc.value=id
  state.value=null
  topic.value=search.value=''
  mode.value='edit'
  load()
}
function openTopic(id){
  topic.value=id
  mode.value='edit'
  search.value=''
}
function changeMode(id){
  mode.value=id
  resetReview()
  message.value=''
}
let timer
async function load(action='get'){
  if(busy.value)return
  let body
  if(action==='publish'){
    if(!canRelease.value)return
    if(when.value && !(new Date(when.value)>new Date())){
      error.value=tr('Choose a future time.','اختر وقتًا في المستقبل.')
      return
    }
    body={confirmed:true,reviewed:true,effective_at:when.value?new Date(when.value).toISOString():null}
  } else if(action==='save'){
    body={summary:draft.value.summary,sections:Object.fromEntries(entries.value.map(([key,{en}])=>[key,{en}]))}
  }
  if(body) Object.assign(body,{revision:state.value.revision,rule_id:state.value.rule_id})
  error.value=message.value=''
  busy.value=true
  const query = target.value ? '?'+new URLSearchParams({ scope:target.value.scope, target:target.value.target }) : ''
  const response=await apiFetch('/admin/platform-policies/'+doc.value+(action==='publish'?'/publish':'')+query,{
    method:action==='publish'?'POST':action==='save'?'PUT':'GET',body,timeout:20000
  })
  busy.value=false
  if(!response.success){
    error.value=response.status===409 ? tr('This draft or its rules changed. Copy your edits before reloading.','تغيرت المسودة أو القواعد. انسخ التعديلات قبل إعادة التحميل.') : response.message
    return
  }
  state.value=response.data
  if(!topic.value)topic.value=entries.value[0][0]
  dirty.value=false
  clearDirty()
  resetReview()
  clearTimeout(timer)
  if(state.value.scheduled){
    mode.value='history'
    timer=setTimeout(()=>load(),Math.max(2000,Math.min(3600000,Date.parse(state.value.history[0].effective_at)-Date.now()+1000)))
  }
  if(action==='save')message.value=tr('Draft saved','تم حفظ المسودة')
  if(action==='publish'){
    mode.value='history'
    message.value=state.value.scheduled?tr('Release scheduled','تمت جدولة النشر'):tr('Published','تم النشر')
  }
}
onMounted(()=>load())
onUnmounted(()=>clearTimeout(timer))
</script>

<template>
<div class="page policy" data-no-translate translate="no" :dir="appLang==='ar'?'rtl':'ltr'">
  <header>
    <div><h1>{{tr('Platform policies','سياسات المنصة')}}</h1>
      <p>{{tr('All policies are written and shown in English.','تُكتب جميع السياسات وتُعرض باللغة الإنجليزية.')}}</p>
    </div>
    <a v-if="!target" :href="active[3]" target="_blank" rel="noopener">{{tr('View live page','عرض الصفحة الحالية')}} <ArrowUpRight :size="16"/></a>
  </header>
  <nav class="docs">
    <button v-for="[key,name,icon] in documents" :key="key" :disabled="busy" :aria-pressed="key===doc" @click="switchTo(key)">
      <component :is="icon" :size="18"/>{{name}}
    </button>
  </nav>
  <p v-if="error" role="alert" class="warn">{{error}} <button @click="(!dirty||windowConfirm()) && load()">{{tr('Reload','تحديث')}}</button></p>
  <p v-if="!state && busy" role="status">{{tr('Loading…','جارٍ التحميل…')}}</p>
  <template v-if="state">
    <RuleScope v-if="doc!=='privacy' && state.can_publish" :policy="everyone" :current="audience" :disabled="busy" @choose="choose">
      <span v-if="target">{{doc==='provider' ? 'Only affected owners sign for their business.' : 'Only customers who use services here sign.'}} Global terms stay in place.</span>
      <span v-else>{{doc==='provider' ? 'Fee edits prompt only owners whose rates change.' : 'Choose a country, city or business for a local update.'}}</span>
    </RuleScope>
    <div v-if="state.rules_changed" class="warn"><AlertTriangle :size="17"/>{{tr('Checkout rules changed. Compare the text and save a fresh draft before publishing.','تغيّرت قواعد الدفع. قارن النص واحفظ المسودة مجددًا قبل النشر.')}}</div>
    <div class="paper">
      <div class="tools">
        <nav>
          <button v-for="[key,name,icon] in modes" :key="key" :aria-pressed="mode===key" @click="changeMode(key)"><component :is="icon" :size="16"/>{{name}}</button>
        </nav>
      </div>
      <div v-if="mode==='edit'" :class="target?'local-edit':'split'">
        <aside v-if="!target">
          <label class="search"><Search :size="16"/><input type="search" v-model="search" :placeholder="tr('Find a topic','ابحث عن موضوع')" :aria-label="tr('Find a topic','ابحث عن موضوع')"></label>
          <select lang="en" dir="ltr" v-if="!search" class="mobile" v-model="topic" :aria-label="tr('Topic','الموضوع')">
            <option v-for="[id,s] in entries" :key="id" :value="id">{{s.title}}</option>
          </select>
          <div class="topics" :class="{results:search}">
            <button lang="en" dir="ltr" v-for="[id,s] in matches" :key="id" :aria-pressed="topic===id" @click="openTopic(id)">
              <span>{{entries.findIndex(([k])=>k===id)+1}}</span>{{s.title}}
            </button>
            <p v-if="!matches.length">{{tr('No topics found','لا توجد نتائج')}}</p>
          </div>
        </aside>
        <div class="write" dir="ltr">
          <h2><label lang="en" for="policy-text">{{section.title}}</label></h2>
          <textarea ref="field" id="policy-text" lang="en" dir="ltr" :readonly="readonly" v-model="section.en" @input="edit" maxlength="15000" placeholder="Enter the English text for review"></textarea>
          <div v-if="required.length" class="rules">
            <p>{{tr('Checkout values · Select a missing value to insert it.','قيم الدفع · اضغط لإدراج القيمة الناقصة.')}}</p>
            <button v-for="token in required" :key="token" :disabled="readonly || section.en.includes(token)" @click="insert(token)">
              <Check v-if="section.en.includes(token)" :size="14"/><span v-else>+</span>
              <code dir="ltr">{{token}}</code>
            </button>
          </div>
        </div>
      </div>
      <div v-else-if="mode==='review'" class="read review">
        <h2>{{tr('Review changes','مراجعة التغييرات')}}</h2>
        <p v-if="target"><strong>{{state.audience.label}}</strong> · {{doc==='provider'?'Affected business owners only':'Affected customers only'}}</p>
        <p v-else>{{active[4]}}</p>
        <details v-if="pending.length"><summary>{{tr('Topics to review','مواضيع للمراجعة')}} · {{pending.length}}</summary>
          <button lang="en" dir="ltr" v-for="[key,s] in pending" :key="key" @click="openTopic(key)">{{s.title}}</button>
        </details>
        <label>{{tr('Change summary in English','ملخص التغييرات بالإنجليزية')}}<textarea lang="en" dir="ltr" maxlength="500" rows="2" :readonly="readonly" v-model="draft.summary" @input="edit" /></label>
        <template v-if="state.can_publish && !state.scheduled">
          <label>{{tr('Publish now or pick a local time','انشر الآن أو حدد وقتًا محليًا')}} · {{Intl.DateTimeFormat().resolvedOptions().timeZone}}
            <input type="datetime-local" v-model="when">
          </label>
          <label><input type="checkbox" v-model="reviewed">{{tr('I reviewed the terms and checkout rules.','راجعت النص وقواعد الدفع.')}}</label>
          <label><input type="checkbox" v-model="confirmed">{{tr('I confirm the audience and pages above. Published versions are permanent.','أؤكد الجمهور والصفحات أعلاه. النسخ المنشورة دائمة.')}}</label>
          <button class="primary publish" :disabled="!canRelease" @click="load('publish')"><Send :size="16"/>{{when?tr('Schedule publication','جدولة النشر'):tr('Publish now','النشر الآن')}}</button>
          <p v-if="dirty || !draft.summary.trim()">{{tr('Save a draft with a summary first.','احفظ مسودة مع ملخص أولاً.')}}</p>
        </template>
        <p v-else>{{state.scheduled?tr('A release is scheduled.','تمت جدولة النشر.'):tr('A Super Admin publishes reviewed drafts.','ينشر المشرف الأعلى المسودات بعد المراجعة.')}}</p>
      </div>
      <div v-else-if="mode==='history'" class="read">
        <p v-if="!state.history.length">{{tr('No releases yet. The existing page is still live.','لا توجد إصدارات بعد. لا تزال الصفحة الحالية منشورة.')}}</p>
        <details v-for="(item,i) in state.history" :key="item.version">
          <summary>v{{item.version}} · {{i===0 && state.scheduled?tr('Scheduled','مجدول'):tr('Effective','تاريخ السريان')}} · <bdi dir="ltr">{{item.effective_at}}</bdi><strong lang="en" dir="ltr">{{item.summary}}</strong></summary>
          <p>{{tr('Drafted by','المحرر')}} #{{item.editor}} · {{tr('Approved by','المعتمد')}} #{{item.publisher}} · {{item.published_at}}</p>
          <section v-for="(s,id) in item.sections" :key="id" dir="ltr" lang="en"><h3>{{s.title}}</h3><div>{{s.en}}</div></section>
        </details>
      </div>
      <div v-else class="read" dir="ltr" lang="en">
        <p v-if="mode==='compare' && !latest">{{tr('First release. Use View live page to check the original text.','الإصدار الأول. افتح الصفحة الحالية لمراجعة النص الأصلي.')}}</p>
        <p v-else-if="mode==='compare' && !changed.length">{{tr('No changes','لا توجد تغييرات')}}</p>
        <section v-for="[key,s] in (mode==='compare'?changed:entries)" :key="key">
          <h3>{{s.title}}</h3>
          <div :class="{pair:mode==='compare'&&latest}">
            <div v-if="mode==='compare' && latest"><strong>{{tr('Published','منشور')}}</strong>{{latest.sections[key]?.en}}</div>
            <div><strong v-if="mode==='compare'">{{tr('Draft','مسودة')}}</strong>{{resolved(s.en) || tr('Text required','النص مطلوب')}}</div>
          </div>
        </section>
      </div>
      <footer>
        <span role="status" :class="{saved:message}"><component :is="message?Check:Clock3" :size="16"/>{{message || (dirty?tr('Unsaved changes','تغييرات غير محفوظة'):state.scheduled?tr('Scheduled','مجدول'):tr('Private draft','مسودة خاصة'))}}</span>
        <button v-if="!state.scheduled" class="primary" :disabled="busy || (!dirty && !state.rules_changed)" @click="load('save')"><Save :size="16"/>{{tr('Save draft','حفظ المسودة')}}</button>
      </footer>
    </div>
  </template>
</div>
</template>

<style scoped>
.policy{max-width:1160px;margin:auto;color:var(--text);padding-bottom:44px;--tint:color-mix(in srgb,var(--primary) 9%,var(--surface))}
header,.docs,nav,footer,.tools,.search,.warn,footer span,a,button{display:flex;align-items:center;gap:8px}
header,footer,.tools{justify-content:space-between;flex-wrap:wrap}
h1,h2,h3,p{margin:0}
h1{font-size:25px;letter-spacing:-.5px}
h2{font-size:20px}
h3{font-size:17px;margin-bottom:12px}
p,footer span{font-size:13px;line-height:1.55;color:var(--text-muted);margin-top:5px}
svg{flex-shrink:0}
button,a,summary{cursor:pointer;font-size:14px;font-weight:600}
button,a{background:transparent;border:none;color:var(--primary-ink);padding:10px 12px;min-height:42px;border-radius:9px;justify-content:center}
button:hover,a:hover{background:var(--tint)}
button:disabled{cursor:default;opacity:.62}
.docs{margin:22px 0 14px;gap:10px}
.docs button,.paper,textarea,input[type=datetime-local],.search,select{border:1px solid var(--border);background:var(--surface);color:var(--text)}
.docs button{padding:12px 16px;min-height:46px}
nav button{color:var(--text-muted)}
button[aria-pressed=true],.topics button:hover{background:var(--tint);color:var(--primary-ink)}
.docs button[aria-pressed=true]{border-color:var(--primary)}
.paper{border-radius:16px;box-shadow:0 4px 15px #17294206}
.tools{padding:12px 16px;border-bottom:1px solid var(--border)}
.tools nav{gap:3px}
.local-edit .write h2{position:static;inline-size:auto;block-size:auto;clip-path:none;overflow-wrap:anywhere}
.local-edit .write textarea{height:220px}
.split{display:grid;grid-template-columns:270px minmax(0,1fr)}
aside{border-inline-end:1px solid var(--border);padding:16px 10px;min-width:0}
.search{padding:0 10px;border-radius:9px;margin:0 5px 10px;color:var(--text-muted)}
.search:focus-within{outline:2px solid var(--primary)}
.search input{min-width:0;background:transparent;color:var(--text);border:none;outline:0;padding:10px 0;width:100%}
.topics{max-height:410px;overflow-y:auto;scrollbar-width:thin}
.topics button{justify-content:flex-start;width:100%;padding:9px;text-align:start;font-size:13px;line-height:1.45;color:var(--text-secondary,var(--text))}
.topics button[aria-pressed=true]{color:var(--primary-ink)}
.topics span{font-variant-numeric:tabular-nums;font-size:12px;text-align:center;min-width:20px;color:var(--text-muted)}
.write,.read{padding:26px;min-width:0}
textarea,input[type=datetime-local],select{display:block;margin:14px 0 0;padding:13px;width:100%;border-radius:9px;font:inherit;font-weight:400;resize:vertical;line-height:1.65}
textarea{font-size:15px}
.write textarea{height:385px;min-height:180px}
.rules button{display:inline-flex;max-width:100%;padding:6px 8px;margin:5px 5px 0 0;min-height:38px;font-size:13px;background:var(--tint)}
.rules button:disabled{opacity:1;background:transparent;color:var(--text-muted)}
.rules code{overflow-wrap:anywhere}
.read{overflow-wrap:anywhere}
.read section{padding:20px 0;line-height:1.7;font-size:15px;white-space:pre-line}
.read section+section,details{border-top:1px solid var(--border)}
.pair{display:grid;grid-template-columns:1fr 1fr;gap:16px}
.pair>div{padding:16px;border-radius:10px;background:var(--tint)}
.pair>div:first-child{background:color-mix(in srgb,var(--text) 5%,var(--surface))}
strong{display:block;margin:8px 0;color:var(--primary-ink)}
details{margin-top:14px}
summary{padding:15px 0}
.review{max-width:680px;margin:auto}
.review label{display:block;margin:18px 0;font-size:14px;line-height:1.6;font-weight:500}
.review input[type=checkbox]{margin-inline-end:9px;width:18px;height:18px;vertical-align:middle;accent-color:var(--primary)}
.review details button{text-align:start}
footer{border-top:1px solid var(--border);padding:12px 20px;position:sticky;bottom:0;background:var(--surface);border-radius:0 0 16px 16px}
footer span{margin:0}
.saved{color:var(--success-ink,var(--text))}
.warn{color:var(--warning-ink,var(--text));background:var(--warning-bg,var(--surface));padding:12px;margin-bottom:12px;border-radius:10px}
.primary{color:white;background:#175bdb;padding:10px 17px}
.primary:hover{background:#124aba}
.mobile{display:none}
@media(max-width:800px){
.docs{display:grid;grid-template-columns:repeat(3,1fr);gap:6px;margin:12px 0}
.docs button,.tools nav button{flex-direction:column;font-size:12px;gap:5px;padding:9px 3px;height:100%;line-height:1.25}
.tools{padding:8px;justify-content:center}
.tools nav{display:grid;grid-template-columns:repeat(5,1fr);width:100%}
.split,.pair{display:block}
aside{border:0;padding:12px 14px 0}
.mobile,.topics.results{display:block}
.topics{display:none;max-height:175px}
.search,select{margin:0 0 8px}
select{padding:8px}
.write,.read{padding:14px}
.write h2{position:absolute;inline-size:1px;block-size:1px;overflow:hidden;clip-path:inset(50%)}
.write{padding-top:4px}
.write textarea{height:35dvh;margin-top:0}
.write:has(.rules) textarea{height:26dvh}
textarea,.search input{font-size:16px}
h1{font-size:22px}
h2{font-size:17px}
footer{padding:10px 12px calc(10px + env(safe-area-inset-bottom))}
footer span,.primary{font-size:12px}
header a{padding:0;min-height:30px}
}
</style>
