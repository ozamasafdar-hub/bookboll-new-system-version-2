<script setup>
import { nextTick, onMounted, onUnmounted, ref } from 'vue'
const props = defineProps({ policy: {type:String, required:true} })
const titles = { customer:'Customer terms', provider:'Provider terms', privacy:'Privacy policy' }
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
  <div lang="en" dir="ltr" translate="no" data-no-translate>
  <div v-if="failed" class="policy-note" role="alert">
    Could not verify this version.
    <button @click="refresh">Retry</button>
  </div>
  <article v-if="current" data-no-translate class="public-policy">
    <header>
      <strong>Bookboll · Version {{ current.version }}</strong>
      <h1>{{ titles[policy] }}</h1>
      <p>Effective from <bdi dir="ltr">{{ current.effective_at }}</bdi></p>
      <a v-if="version" :href="link()">Current version</a>
      <a v-if="current.version>1" :href="link(current.version-1)">Previous version</a>
    </header>
    <nav><a v-for="(s,key) in current.sections" :key="key" :href="'#'+key">{{s.title}}</a></nav>
    <section v-for="(s,key,i) in current.sections" :id="key" :key="key">
      <h2>{{i+1}}. {{s.title}}</h2>
      <p>{{s.en}}</p>
    </section>
    <slot name="links" />
  </article>
  <slot v-else-if="ready && !version" />
  <p v-else-if="!failed" class="policy-note" role="status">Loading…</p>
  </div>
</template>

<style scoped>
.public-policy,.policy-note{max-width:810px;margin:auto;padding:32px 20px 72px;color:var(--text,#172942);line-height:1.75;overflow-wrap:anywhere}
.public-policy h1,.public-policy h2{line-height:1.3;margin:16px 0}
.public-policy h2{font-size:1.3rem}
.public-policy button,.policy-note button{padding:10px 14px;border:1px solid var(--border,#afbed0);border-radius:10px;background:transparent;color:inherit;cursor:pointer}
.public-policy a{display:inline-block;margin-inline-end:16px;padding-block:6px;color:var(--primary-ink,inherit);text-decoration:underline}
.public-policy nav,.public-policy section{padding-block:16px;border-bottom:1px solid var(--border,#afbed0);scroll-margin-top:130px}
.public-policy p{white-space:pre-line}
</style>
