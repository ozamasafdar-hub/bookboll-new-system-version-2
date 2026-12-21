<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { ArrowLeft, Check, CheckCircle2, ChevronRight, FileText, History, LockKeyhole, ShieldCheck, X } from 'lucide-vue-next'

const props = defineProps({
  router: {type:Object, required:true},
  api: {type:Function, required:true},
  surface: {type:String, required:true},
  locale: String,
  identity: [String,Number],
  quiet: Boolean,
})
const emit = defineEmits(['signout','checked'])
const modal=ref(null), panel=ref(null), state=ref(null), view=ref('review'), reading=ref(null)
const busy=ref(false), error=ref(''), locked=ref(true)
const provider=computed(()=>props.surface==='dashboard')
const path=computed(()=>provider.value?'/business/agreements':'/customer/agreements')
const ar=computed(()=>props.locale==='ar')
const t=(en,arabic)=>ar.value ? arabic : en
const name=computed(()=>provider.value ? t('Provider terms','شروط مقدمي الخدمة') : t('Customer terms','شروط العملاء'))
const ownerNeeded=computed(()=>state.value?.pending && !state.value?.subject.can_sign)
const release=computed(()=>state.value?.current)
const showChanges=computed(()=>{
  const data=state.value
  if(!data?.changes?.length)return false
  if(data.current?.scope)return true
  if(data.previous_version!=null)return data.previous_version>0
  // Older servers label private addenda but leave general signatures unlabelled.
  return data.history?.some(item=>!item.label && item.version<data.current.version)
})
const date=value=>new Date(value.replace(' ','T')+'Z').toLocaleDateString(ar.value?'ar':'en-GB',{year:'numeric',month:'short',day:'numeric'})
let generation=0, previous='review'
let checking, timer, removeGuard
function lock(value){
  locked.value=value
  emit('checked',value)
}
function close(){
  if(!busy.value && !locked.value)modal.value?.close()
}
// Some browsers issue a non-cancellable close on repeated Escape or Back.
function restorePrompt(){
  if(locked.value && !props.quiet && modal.value?.isConnected && !modal.value.open)display(view.value)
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
  if(!props.identity || props.quiet || (busy.value && kind!=='required'))return
  const id=++generation
  if(kind!=='history')lock(true)
  busy.value=true
  error.value=''
  const result=await props.api(path.value,{timeout:12000}).catch(()=>null)
  if(id!==generation)return
  busy.value=false
  if(!result?.success || typeof result.data?.pending!=='boolean'){
    lock(true)
    state.value=null
    return display('retry')
  }
  state.value=result.data
  lock(result.data.pending)
  if(locked.value)return display('review')
  if(kind==='history')return display('history')
  close()
}
async function read(item){
  const {version}=item
  const id=generation
  busy.value=true
  error.value=''
  const result=await (item.label
    ? props.api(path.value,{query:{copy:item.id}})
    : props.api('/marketplace/policies/'+state.value.document+'/'+version, {token:''})).catch(()=>null)
  if(id!==generation)return
  busy.value=false
  if(!result?.success || !result.data?.release){
    error.value=t('Could not load the terms. Try again.','تعذّر تحميل الشروط. حاول مرة أخرى.')
    return
  }
  reading.value={...result.data.release,label:item.label}
  previous=view.value
  await display('text')
}
async function agree(){
  if(busy.value || !state.value?.pending || !state.value.subject.can_sign)return
  // Ignore any older status response that arrives after this decision.
  const id=++generation
  checking=null
  busy.value=true
  error.value=''
  const res=await props.api(path.value,{method:'POST',body:{
    policy_id:release.value.id, subject_id:state.value.subject.id, user_id:state.value.user_id,
    accepted:true, locale:'en', surface:props.surface,
  }}).catch(()=>null)
  if(id!==generation)return
  busy.value=false
  if(res?.status===409)return load('required')
  if(!res?.success || typeof res.data?.pending!=='boolean'){
    error.value=t('Acceptance could not be confirmed. Try again.','تعذّر تأكيد الموافقة. حاول مرة أخرى.')
    return
  }
  state.value=res.data
  if(res.data.pending)return display('review')
  // Never replay a checkout or other write for the user.
  lock(false)
  close()
}
function reset(){
  generation++
  checking=null
  busy.value=false
  modal.value?.close()
  state.value=null
  lock(true)
  load()
}
function required(event){
  if(!locked.value && event.detail===(provider.value?'provider':'customer'))load('required')
}
// A tab can be idle when a release takes effect. Check only its current status,
// never replay the action that received a 428 or let an older check unlock it.
async function checkStatus(id){
  const result=await props.api(path.value,{query:{check:1},timeout:12000}).catch(()=>null)
  if(id!==generation || props.quiet)return
  if(!result?.success || typeof result.data?.pending!=='boolean'){
    if(!locked.value)await load('required')
    return
  }
  if(result.data.pending!==locked.value ||
     (locked.value && result.data.policy_id!==release.value?.id)){
    await load('required')
  }
}
function recheck(){
  if(!props.identity || props.quiet || document.hidden)return
  if(locked.value && (busy.value || !state.value?.pending))return
  if(!checking){
    const task=checkStatus(generation).finally(()=>{ if(checking===task)checking=null })
    checking=task
  }
  return checking
}
function history(){ if(!locked.value)load('history') }
watch(()=>[props.identity,props.quiet],reset)
onMounted(()=>{
  // The API independently blocks protected requests from the effective time.
  removeGuard=props.router.beforeEach(async to=>{
    if(locked.value || props.quiet || to.meta?.area==='auth')return
    await recheck()
    if(locked.value && props.identity)return false
  })
  timer=window.setInterval(recheck,15000)
  document.addEventListener('visibilitychange',recheck)
  for(const event of ['focus','pageshow','online'])window.addEventListener(event,recheck)
  window.addEventListener('bookboll-policy-required',required)
  window.addEventListener('bookboll-agreements',history)
  load()
})
onUnmounted(()=>{
  generation++
  removeGuard?.()
  window.clearInterval(timer)
  document.removeEventListener('visibilitychange',recheck)
  for(const event of ['focus','pageshow','online'])window.removeEventListener(event,recheck)
  window.removeEventListener('bookboll-policy-required',required)
  window.removeEventListener('bookboll-agreements',history)
})
</script>
<template>
  <dialog ref="modal" data-no-translate class="agreement" translate="no" :dir="ar?'rtl':'ltr'" :lang="ar?'ar':'en'"
      aria-labelledby="agreement-title" :closedby="locked ? 'none' : 'closerequest'"
      @keydown.esc.prevent.stop="close" @cancel.prevent="close" @close="restorePrompt" @click.self="close">
    <div class="sheet">
      <header>
        <span class="seal"><component :is="ownerNeeded?LockKeyhole:view==='history'?History:ShieldCheck" :size="23"/></span>
        <span class="language">{{t('Terms in English','الشروط باللغة الإنجليزية')}}</span>
        <button v-if="!locked" class="icon" :disabled="busy" :aria-label="t('Close','إغلاق')" @click="close"><X :size="20"/></button>
      </header>
      <main ref="panel">
        <h2 id="agreement-title" tabindex="-1">{{
          view==='history'?t('Agreements','الاتفاقيات'):
          view==='text'?(reading?.label || name):
          view==='retry'?t('Could not load terms','تعذّر تحميل الشروط'):
          ownerNeeded?t('Owner approval needed','موافقة المالك مطلوبة'):
          release?.scope==='fees'?'Review your commission rates':
            provider?t('Review the provider terms','راجع شروط مقدمي الخدمة'):t('Review your terms','راجع شروط العملاء')
        }}</h2>
        <p v-if="state?.subject.business" class="business">{{state.subject.business}}</p>
        <template v-if="view==='text' && reading">
          <p>{{t('Version','الإصدار')}} {{reading.version}} · <bdi dir="ltr">{{reading.effective_at}}</bdi></p>
          <section v-for="(s,key) in reading.sections" :key="key" lang="en" dir="ltr">
            <h3>{{s.title}}</h3>
            <div class="copy">{{s.en}}</div>
          </section>
        </template>
        <template v-else-if="view==='history' && state">
          <p v-if="!state.history.length">{{t('No accepted versions yet.','لم تتم الموافقة على أي إصدار بعد.')}}</p>
          <button v-for="item in state.history" :key="item.id" class="row" :disabled="busy" @click="read(item)">
            <CheckCircle2 :size="18"/><span>{{item.label || name}} · {{item.version}}<small>{{t('Accepted','تم القبول')}} {{date(item.accepted_at)}} · {{item.locale==='ar'?'العربية':'English'}}</small></span><ChevronRight :size="16"/>
          </button>
        </template>
        <template v-else-if="view==='review' && release">
          <p v-if="ownerNeeded">{{t('Ask a business owner to sign in and accept the terms for your team.','اطلب من مالك النشاط تسجيل الدخول وقبول الشروط لفريقك.')}}</p>
          <p v-else>{{provider?t('Accept on behalf of your business to continue managing it.','وافق نيابةً عن نشاطك لمتابعة إدارته.'):t('Accept the terms to continue to your account.','وافق على الشروط للمتابعة إلى حسابك.')}}</p>
          <div v-if="showChanges" class="changes">
            <h3>{{release.label || t('What changed','ما الذي تغير؟')}}</h3>
            <div dir="ltr" lang="en">{{state.changes[0].summary}}</div>
            <details v-if="state.changes.length>1">
              <summary>{{t('Earlier changes','التغييرات السابقة')}} ({{state.changes.length-1}})</summary>
              <p v-for="item in state.changes.slice(1)" :key="item.version" dir="ltr" lang="en">{{item.version}} · {{item.summary}}</p>
            </details>
          </div>
          <button v-if="!(ownerNeeded && release.scope==='fees')" class="row terms" :disabled="busy" @click="read(release)">
            <FileText :size="19"/><span>{{release.scope==='fees'?'See rate changes':t('Read full terms','اقرأ الشروط كاملة')}}<small>{{release.label || name}} · {{t('Version','الإصدار')}} {{release.version}} · {{date(release.effective_at)}}</small></span><ChevronRight :size="17"/>
          </button>
        </template>
        <p v-if="error" role="alert">{{error}}</p>
      </main>
      <footer>
        <button v-if="view==='text'" class="back" @click="display(previous)"><ArrowLeft :size="17"/>{{t('Back','رجوع')}}</button>
        <button v-else-if="view==='retry'" class="accept" :disabled="busy" @click="load('required')">{{t('Try again','حاول مرة أخرى')}}</button>
        <button v-else-if="ownerNeeded" class="accept" :disabled="busy" @click="load('required')">{{t('Check again','تحقّق مجددًا')}}</button>
        <template v-else-if="view==='review'">
          <button class="accept" :disabled="busy" @click="agree"><Check :size="18"/>{{t('Accept and continue','الموافقة والمتابعة')}}</button>
        </template>
        <button v-else class="accept" @click="close">{{t('Close','إغلاق')}}</button>
      </footer>
      <div class="more" v-if="view==='review'||view==='retry'">
        <a href="mailto:support@bookboll.com">{{t('Contact support','تواصل مع الدعم')}}</a>
        <button :disabled="busy" @click="emit('signout')">{{t('Sign out','تسجيل الخروج')}}</button>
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
main{overflow-wrap:anywhere;overflow:auto;overscroll-behavior:contain;padding:2px 24px}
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
small{display:block;font-size:13px;font-weight:400}
footer{gap:12px}
footer button{min-height:46px}
.back{border:1px solid var(--border,#dbe5ea);color:inherit;flex:1}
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
