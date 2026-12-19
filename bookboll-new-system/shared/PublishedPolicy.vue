<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref } from 'vue'
const props = defineProps({ policy: {type:String, required:true} })
const locale = ref(location.pathname.startsWith('/ar/') || document.documentElement.lang === 'ar' || localStorage.getItem('bb_locale') === 'ar' ? 'ar' : 'en')
const ar = computed(()=>locale.value==='ar')
const titles = { customer:['Customer terms','شروط العملاء'], provider:['Provider terms','شروط مقدمي الخدمة'], privacy:['Privacy policy','سياسة الخصوصية'] }
const current = ref(null), ready = ref(false), failed = ref(false)
const api = (import.meta.env.VITE_API_URL || 'http://localhost:8000/api').replace(/\/$/, '')
const version = new URLSearchParams(location.search).get('policyVersion')
const link = n => location.pathname + (n ? '?policyVersion='+n : '')
let timer, request
async function refresh(){
  clearTimeout(timer)
  request?.abort()
  const controller = request = new AbortController()
  timer = setTimeout(refresh, 60000)
  try {
    const response = await fetch(api+'/marketplace/policies/'+props.policy+(version ? '/'+encodeURIComponent(version) : ''), {
      signal:controller.signal, cache:'no-store',headers:{Accept:'application/json'}
    })
    if(!response.ok) throw Error()
    const {data} = await response.json()
    if(controller.signal.aborted) return
    const changed = data.release?.version !== current.value?.version || !ready.value
    current.value = data.release
    ready.value = true
    failed.value = false
    clearTimeout(timer)
    if(!version) timer = setTimeout(refresh, Math.min(60000,(data.refresh_seconds || 60)*1000))
    if(changed && location.hash){
      await nextTick()
      document.getElementById(location.hash.slice(1))?.scrollIntoView()
    }
  } catch {
    if(!controller.signal.aborted) failed.value = true
  }
}
function resume(){ if(!document.hidden) refresh() }
onMounted(()=>{ refresh(); document.addEventListener('visibilitychange', resume) })
onUnmounted(()=>{ clearTimeout(timer); request?.abort(); document.removeEventListener('visibilitychange', resume) })
</script>

<template>
  <div v-if="failed" class="policy-note" role="alert">
    {{ ar?'تعذر التحقق من النسخة.':'Could not verify this version.' }}
    <button @click="refresh">{{ ar?'إعادة المحاولة':'Retry' }}</button>
  </div>
  <article v-if="current" data-no-translate class="public-policy" :lang="locale" :dir="ar?'rtl':'ltr'">
    <header>
      <button @click="locale=ar?'en':'ar'">{{ ar?'English':'العربية' }}</button>
      <strong>Bookboll · {{ ar?'الإصدار':'Version' }} {{ current.version }}</strong>
      <h1>{{ titles[policy][ar?1:0] }}</h1>
      <p>{{ ar?'ساري من':'Effective from' }} <bdi dir="ltr">{{ current.effective_at }}</bdi></p>
      <a v-if="version" :href="link()">{{ ar?'النسخة الحالية':'Current version' }}</a>
      <a v-if="current.version>1" :href="link(current.version-1)">{{ ar?'النسخة السابقة':'Previous version' }}</a>
    </header>
    <nav><a v-for="(s,key) in current.sections" :key="key" :href="'#'+key">{{ar?s.title_ar:s.title}}</a></nav>
    <section v-for="(s,key,i) in current.sections" :id="key" :key="key">
      <h2>{{i+1}}. {{ar?s.title_ar:s.title}}</h2>
      <p>{{s[locale]}}</p>
    </section>
    <slot name="links" :ar="ar" />
  </article>
  <slot v-else-if="ready && !version" />
  <p v-else-if="!failed" class="policy-note" role="status">{{ar?'جارٍ التحميل…':'Loading…'}}</p>
</template>

<style scoped>
.public-policy,.policy-note{max-width:810px;margin:auto;padding:32px 20px 72px;color:var(--text,#172942);line-height:1.75;overflow-wrap:anywhere}
.public-policy h1,.public-policy h2{line-height:1.3;margin:16px 0}
.public-policy h2{font-size:1.3rem}
.public-policy button,.policy-note button{padding:10px 14px;border:1px solid var(--border,#afbed0);border-radius:10px;background:transparent;color:inherit;cursor:pointer}
.public-policy button{float:inline-end}
.public-policy a{display:inline-block;margin-inline-end:16px;padding-block:6px;color:var(--primary-ink,inherit);text-decoration:underline}
.public-policy nav,.public-policy section{padding-block:16px;border-bottom:1px solid var(--border,#afbed0);scroll-margin-top:130px}
.public-policy p{white-space:pre-line}
</style>
