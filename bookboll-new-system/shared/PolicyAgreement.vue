<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { ArrowLeft, Check, CheckCircle2, ChevronRight, FileText, History, Languages, LockKeyhole, ShieldCheck, X } from 'lucide-vue-next'

const props = defineProps({
  api: {type:Function, required:true},
  surface: {type:String, required:true},
  locale: String,
  identity: [String,Number],
  quiet: Boolean,
})
const emit = defineEmits(['signout','checked'])
const modal=ref(null), panel=ref(null), state=ref(null), view=ref('review'), reading=ref(null)
const language=ref('en'), busy=ref(false), error=ref(''), blocked=ref(false)
const provider=computed(()=>props.surface==='dashboard')
const path=computed(()=>provider.value?'/business/agreements':'/customer/agreements')
const ar=computed(()=>language.value==='ar')
const t=(en,arabic)=>ar.value ? arabic : en
const name=computed(()=>provider.value ? t('Provider terms','شروط مقدمي الخدمة') : t('Customer terms','شروط العملاء'))
const ownerNeeded=computed(()=>state.value?.pending && !state.value?.subject.can_sign)
const release=computed(()=>state.value?.current)
const date=value=>new Date(value.replace(' ','T')+'Z').toLocaleDateString(ar.value?'ar':'en-GB',{year:'numeric',month:'short',day:'numeric'})
let generation=0, previous='review', snoozed=''
const stamp=data=>[data.user_id,data.subject.id,data.current?.id].join('-')
function close(){
  if(busy.value)return
  if(state.value)snoozed=stamp(state.value)
  modal.value?.close()
}
async function display(page){
  view.value=page
  await nextTick()
  if(!modal.value)return
  if(!modal.value.open)modal.value.showModal()
  panel.value?.scrollTo(0,0)
  modal.value.querySelector('h2')?.focus({preventScroll:true})
}
async function load(kind='login'){
  if(!props.identity || busy.value || (kind==='login' && props.quiet))return
  const id=++generation
  const result=await props.api(path.value)
  if(id!==generation)return
  language.value=props.locale==='ar'?'ar':'en'
  if(kind==='login') emit('checked',Boolean(result.data?.pending))
  error.value=''
  blocked.value=kind==='required'
  if(!result.success){
    if(kind==='login' && [401,403].includes(result.status))return
    state.value=null
    return display('retry')
  }
  state.value=result.data
  if(kind==='history')return display('history')
  if(result.data.pending && (kind==='required'||stamp(result.data)!==snoozed))return display('review')
  if(kind==='required')return display('done')
}
async function read(version){
  const id=generation
  busy.value=true
  error.value=''
  const result=await props.api('/marketplace/policies/'+state.value.document+'/'+version, {token:''})
  if(id!==generation)return
  busy.value=false
  if(!result.success || !result.data?.release){
    error.value=t('Could not load the terms. Try again.','تعذّر تحميل الشروط. حاول مرة أخرى.')
    return
  }
  reading.value=result.data.release
  previous=view.value
  await display('text')
}
async function agree(){
  if(busy.value || !state.value?.pending || !state.value.subject.can_sign)return
  const id=generation
  busy.value=true
  error.value=''
  const res=await props.api(path.value,{method:'POST',body:{
    policy_id:release.value.id, subject_id:state.value.subject.id, user_id:state.value.user_id,
    accepted:true, locale:language.value, surface:props.surface,
  }})
  if(id!==generation)return
  busy.value=false
  if(res.status===409)return load('required')
  if(!res.success){
    error.value=t('Acceptance could not be confirmed. Try again.','تعذّر تأكيد الموافقة. حاول مرة أخرى.')
    return
  }
  state.value=res.data
  if(res.data.pending)return display('review')
  // Never replay a checkout or other write for the user.
  if(blocked.value)return display('done')
  close()
}
function reset(){
  generation++
  busy.value=false
  modal.value?.close()
  state.value=null
  snoozed=''
  load()
}
function required(event){
  if(event.detail===(provider.value?'provider':'customer'))load('required')
}
function history(){ load('history') }
watch(()=>props.locale,lang=>{ language.value=lang==='ar'?'ar':'en' })
watch(()=>props.identity,reset)
watch(()=>props.quiet,value=>{if(!value && !modal.value?.open)load()})
onMounted(()=>{
  window.addEventListener('bookboll-policy-required',required)
  window.addEventListener('bookboll-agreements',history)
  load()
})
onUnmounted(()=>{
  generation++
  window.removeEventListener('bookboll-policy-required',required)
  window.removeEventListener('bookboll-agreements',history)
})
</script>
<template>
  <dialog ref="modal" data-no-translate class="agreement" :dir="ar?'rtl':'ltr'" :lang="language"
      aria-labelledby="agreement-title" @cancel.prevent="close" @click.self="close">
    <div class="sheet">
      <header>
        <span class="seal"><component :is="ownerNeeded?LockKeyhole:view==='history'?History:view==='done'?CheckCircle2:ShieldCheck" :size="23"/></span>
        <button class="language" :disabled="busy" @click="language=ar?'en':'ar'"><Languages :size="16"/>{{ar?'English':'العربية'}}</button>
        <button class="icon" :disabled="busy" :aria-label="t('Close','إغلاق')" @click="close"><X :size="20"/></button>
      </header>
      <main ref="panel">
        <h2 id="agreement-title" tabindex="-1">{{
          view==='history'?t('Agreements','الاتفاقيات'):
          view==='text'?name:
          view==='done'?t('Terms accepted','تم قبول الشروط'):
          view==='retry'?t('Could not load terms','تعذّر تحميل الشروط'):
          ownerNeeded?t('Owner approval needed','موافقة المالك مطلوبة'):
          provider?t('Review the provider terms','راجع شروط مقدمي الخدمة'):t('Review your terms','راجع شروط العملاء')
        }}</h2>
        <p v-if="state?.subject.business" class="business">{{state.subject.business}}</p>
        <template v-if="view==='text' && reading">
          <p>{{t('Version','الإصدار')}} {{reading.version}} · <bdi dir="ltr">{{reading.effective_at}}</bdi></p>
          <section v-for="(s,key) in reading.sections" :key="key">
            <h3>{{ar?s.title_ar:s.title}}</h3>
            <div class="copy">{{s[language]}}</div>
          </section>
        </template>
        <template v-else-if="view==='history' && state">
          <button v-if="state.pending" class="row" @click="display('review')"><FileText :size="18"/>{{t('Review updated terms','راجع الشروط المحدثة')}}<ChevronRight :size="16"/></button>
          <p v-if="!state.history.length">{{t('No accepted versions yet.','لم تتم الموافقة على أي إصدار بعد.')}}</p>
          <button v-for="item in state.history" :key="item.version" class="row" :disabled="busy" @click="read(item.version)">
            <CheckCircle2 :size="18"/><span>{{name}} · {{item.version}}<small>{{t('Accepted','تم القبول')}} {{date(item.accepted_at)}} · {{item.locale==='ar'?'العربية':'English'}}</small></span><ChevronRight :size="16"/>
          </button>
        </template>
        <template v-else-if="view==='review' && release">
          <p v-if="ownerNeeded">{{t('Ask a business owner to sign in and accept the terms for your team.','اطلب من مالك النشاط تسجيل الدخول وقبول الشروط لفريقك.')}}</p>
          <p v-else>{{provider?t('Accept on behalf of your business to continue managing it.','وافق نيابةً عن نشاطك لمتابعة إدارته.'):t('Accept before making a new booking, joining an event or starting a membership.','وافق قبل إجراء حجز جديد أو الانضمام إلى فعالية أو بدء عضوية.')}}</p>
          <div class="changes">
            <h3>{{t('What changed','ما الذي تغير؟')}}</h3>
            <div dir="auto">{{state.changes[0].summary}}</div>
            <details v-if="state.changes.length>1">
              <summary>{{t('Earlier changes','التغييرات السابقة')}} ({{state.changes.length-1}})</summary>
              <p v-for="item in state.changes.slice(1)" :key="item.version" dir="auto">{{item.version}} · {{item.summary}}</p>
            </details>
          </div>
          <button class="row terms" :disabled="busy" @click="read(release.version)">
            <FileText :size="19"/><span>{{t('Read full terms','اقرأ الشروط كاملة')}}<small>{{name}} · {{t('Version','الإصدار')}} {{release.version}} · {{date(release.effective_at)}}</small></span><ChevronRight :size="17"/>
          </button>
          <p class="hint">{{provider?t('You can still view your existing records.','يمكنك الاطلاع على سجلاتك السابقة.'):t('You can still view past records and manage refunds.','يمكنك الاطلاع على السجلات السابقة وإدارة المبالغ المستردة.')}}</p>
        </template>
        <p v-else-if="view==='done'">{{t('You can now retry your last action.','يمكنك الآن إعادة المحاولة.')}}</p>
        <p v-if="error" role="alert">{{error}}</p>
      </main>
      <footer>
        <button v-if="view==='text'" class="back" @click="display(previous)"><ArrowLeft :size="17"/>{{t('Back','رجوع')}}</button>
        <button v-else-if="view==='retry'" class="accept" @click="load('required')">{{t('Try again','حاول مرة أخرى')}}</button>
        <template v-else-if="view==='review' && !ownerNeeded">
          <button class="later" :disabled="busy" @click="close">{{t('Not now','لاحقًا')}}</button>
          <button class="accept" :disabled="busy" @click="agree"><Check :size="18"/>{{t('Accept and continue','الموافقة والمتابعة')}}</button>
        </template>
        <button v-else class="accept" @click="close">{{t('Close','إغلاق')}}</button>
      </footer>
      <div class="more" v-if="view==='review'||view==='retry'">
        <a href="mailto:support@bookboll.com">{{t('Contact support','تواصل مع الدعم')}}</a>
        <button :disabled="busy" @click="close(); emit('signout')">{{t('Sign out','تسجيل الخروج')}}</button>
      </div>
    </div>
  </dialog>
</template>
<style scoped>
.agreement{color:var(--text,#172841);background:var(--surface,#fff);width:min(462px,calc(100% - 28px));max-width:none;max-height:none;padding:0;margin:auto;border:1px solid var(--border,#dde6ee);border-radius:20px;box-shadow:0 20px 70px #0003;font:inherit;text-align:start;overflow:hidden;--link:var(--primary-ink,var(--brand-ink,#175dcc))}
.agreement::backdrop{background:rgb(5 16 35 / .55)}
.sheet{display:flex;flex-direction:column;max-height:calc(100dvh - 38px);overflow-wrap:anywhere;font-size:14px;line-height:1.55}
header,footer,.more,button,a{display:flex;align-items:center;gap:8px}
header,footer{padding:18px 24px 12px}
.seal{display:grid;place-items:center;width:44px;height:44px;border-radius:14px;background:color-mix(in srgb,var(--link) 11%,transparent);color:var(--link);margin-inline-end:auto}
main{overflow:auto;overscroll-behavior:contain;padding:2px 24px}
h2,h3,p{margin:0;color:inherit}
h2{font-size:22px;line-height:1.3;font-weight:750}
.agreement h2[tabindex="-1"]:focus{outline:none!important}
h3{font-size:15px;margin:18px 0 5px}
p,small{color:var(--text-muted,#52627a)}
p{margin:8px 0}
.business{font-weight:650;color:inherit}
button,a{font:inherit;background:none;border:none;color:var(--link);cursor:pointer;font-weight:600;min-height:42px;justify-content:center;border-radius:10px;padding:6px 10px}
button:hover,a:hover,.changes{background:color-mix(in srgb,var(--link) 7%,transparent)}
button:disabled{opacity:.65;cursor:wait}
svg{flex-shrink:0}
.agreement[dir=rtl] .row svg:last-child,.agreement[dir=rtl] .back svg{transform:scaleX(-1)}
.icon,.language,.more button,.more a{color:var(--text-muted,#52627a);font-size:13px}
.changes{border-radius:12px;padding:14px 16px;margin:16px 0 5px}
.changes h3{margin-top:0;color:var(--link)}
summary{cursor:pointer;margin-top:8px;color:var(--link)}
.copy,.changes div{white-space:pre-line}
.row{width:100%;text-align:start;padding:13px 3px;gap:12px;justify-content:start}
.row span{flex:1}
.row svg:last-child{margin-inline-start:auto}
small,.hint{display:block;font-size:13px;font-weight:400}
footer{gap:12px}
footer button{min-height:46px}
.later,.back{border:1px solid var(--border,#dbe5ea);color:inherit;flex:1}
.accept{background:#185bdb;color:#fff;flex:2}
.accept:hover{background:#1046b2}
.more{justify-content:center;padding:0 10px 8px}
@media(max-width:520px){
.agreement{width:100%;margin:auto 0 0;border-radius:20px 20px 0 0}
.sheet{max-height:94dvh;padding-bottom:env(safe-area-inset-bottom)}
header,footer,main{padding-inline:18px}
footer{gap:8px}
footer button{padding-inline:6px;font-size:13px}
h2{font-size:20px}
}
</style>
