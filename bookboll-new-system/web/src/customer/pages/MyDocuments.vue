<script setup>
import { ref, watch } from 'vue'
import { Files, ReceiptText, ArrowUpRight, Download, Link2Off, RefreshCw } from 'lucide-vue-next'
import PersonalPage from '../components/PersonalPage.vue'
import { customer, isCustomer } from '../../lib/customerSession.js'
import { apiFetch } from '../../lib/api.js'
import { ensureSignedIn } from '../../lib/authGate.js'
import { useSeo } from '../../lib/seo.js'

useSeo({title:'My documents',path:'/my-documents',noindex:true})
const documents=ref([]), error=ref(''), loading=ref(false), more=ref(false), confirm=ref(null), message=ref('')
const archive=ref(false)
function switchTab(value){
  archive.value=value
  load(true)
}
async function original(doc){
  const token=++version
  loading.value=true
  error.value=''
  try{
    const res=await apiFetch('/customer/documents/original/'+doc.id,{method:'POST'})
    if(token!==version)return
    if(!res.success)throw Error(res.message)
    window.location.assign(res.data.url)
  }catch(e){if(token===version)error.value=e.message}
  finally{if(token===version)loading.value=false}
}
let page=0, version=0
async function load(reset=false) {
  const token=++version
  error.value=message.value=''
  confirm.value=null
  if(reset){page=0;documents.value=[];more.value=false}
  if(!isCustomer.value){loading.value=false;return}
  loading.value=true
  try{
    const res=await apiFetch('/customer/documents',{query:{page:page+1,archive:archive.value?1:0}})
    if(token!==version)return
    if(!res.success)throw Error(res.message)
    documents.value.push(...res.data.items)
    page++
    more.value=res.data.more
  }catch(e){if(token===version)error.value=e.message||'Could not load documents.'}
  finally{if(token===version)loading.value=false}
}
async function revoke(doc){
  const token=++version
  loading.value=true
  error.value=message.value=''
  try{
    const res=await apiFetch('/customer/documents/'+doc.id+'/revoke',{method:'POST'})
    if(token!==version)return
    if(!res.success)throw Error(res.message)
    doc.url=res.data.url
    message.value='Previous links disabled for '+doc.reference+'.'
    confirm.value=null
  }catch(e){if(token===version)error.value=e.message}
  finally{if(token===version)loading.value=false}
}
watch(()=>customer.value?.id,()=>load(true),{immediate:true})
</script>
<template>
  <PersonalPage title="My documents" description="Invoices, payment receipts and refunds.">
    <template #actions><button v-if="isCustomer" class="personal-button" :disabled="loading" @click="load(true)"><RefreshCw :size="16"/>Refresh</button></template>
    <section v-if="!isCustomer" class="personal-empty"><Files :size="38"/><h2>Sign in to view documents</h2><button class="personal-button primary" @click="ensureSignedIn()">Sign in</button></section>
    <section v-else class="documents" :aria-busy="loading">
      <div class="doc-actions">
        <button class="personal-button" :class="{primary:!archive}" :aria-pressed="!archive" @click="switchTab(false)">Documents</button>
        <button class="personal-button" :class="{primary:archive}" :aria-pressed="archive" @click="switchTab(true)">Older invoices</button>
      </div>
      <p v-if="error" role="alert">{{error}}</p>
      <p v-if="message" role="status">{{message}}</p>
      <section v-if="!loading&&!documents.length&&!error" class="personal-empty">
        <Files :size="40"/><h2>{{archive?'No older invoices':'No documents yet'}}</h2><p v-if="!archive">New invoices and receipts linked to your account will appear here.</p>
      </section>
      <article v-for="doc in documents" :key="doc.id">
        <div class="doc-info">
          <span><ReceiptText :size="20"/></span>
          <div><b>{{doc.title}}</b><small>{{doc.reference}} · {{doc.date}}</small></div>
          <strong>{{doc.total}}</strong>
        </div>
        <p>{{doc.subject}}</p>
        <p v-if="doc.status" class="attention">{{doc.status}}</p>
        <div v-if="archive" class="doc-links"><button v-if="doc.available" class="personal-button primary" :disabled="loading" @click="original(doc)">View original <ArrowUpRight :size="16"/></button><small v-else>Original unavailable. Contact Bookboll with the invoice number.</small></div>
        <div v-else class="doc-links">
          <a class="personal-button primary" target="_blank" :href="doc.url" rel="noopener noreferrer">View <ArrowUpRight :size="16"/></a>
          <a class="personal-button" :href="doc.url+'/pdf'" rel="noreferrer"><Download :size="16"/> PDF</a>
          <button class="personal-button reset" :disabled="loading" @click="confirm=confirm===doc.id?null:doc.id"><Link2Off :size="16"/>Disable old links</button>
        </div>
        <div v-if="!archive && confirm===doc.id">
          <p>Anyone with an earlier link, including an email link, will lose access. Your copy stays here.</p>
          <div class="doc-links">
            <button class="personal-button" @click="confirm=null">Cancel</button>
            <button class="personal-button primary" :disabled="loading" @click="revoke(doc)">Disable links</button>
          </div>
        </div>
      </article>
      <p role="status" v-if="loading">Loading…</p>
      <button v-if="more&&!loading" class="personal-button" @click="load()">Show more</button>
    </section>
  </PersonalPage>
</template>
<style scoped>
.documents{display:grid;gap:14px;max-width:840px;margin:auto}
article{background:var(--surface,#fff);border:1px solid var(--border,#dbe5f0);padding:20px;border-radius:16px;overflow-wrap:anywhere}
.doc-actions,.doc-info,.doc-links{display:flex;gap:12px;align-items:center;flex-wrap:wrap}
.doc-info span{display:grid;place-items:center;border-radius:12px;background:var(--primary-soft,#e4efff);color:var(--primary,#215bcc);width:42px;height:42px}
.doc-info strong{margin-left:auto;font-variant-numeric:tabular-nums}
small{display:block;margin-top:4px}small,p{color:var(--text-muted,#64748b);line-height:1.5}
p{font-size:14px;margin:12px 0}.attention,[role=alert]{color:var(--warning-ink,#b66b00)}
.doc-links{padding-top:14px;border-top:1px solid var(--border,#dbe5f0);gap:8px}
.doc-links .personal-button{min-height:42px;text-decoration:none}
.reset{margin-left:auto}
@media(max-width:540px){article{padding:14px}.doc-info strong{margin-left:0;width:100%}.doc-links .personal-button{flex:1;min-height:44px}.doc-links .reset{flex-basis:100%}}
</style>
