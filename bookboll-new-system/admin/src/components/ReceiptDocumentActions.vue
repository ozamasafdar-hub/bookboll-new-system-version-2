<script setup>
import { CAP } from '../lib/permissions.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { computed, ref, watch } from 'vue'
import { Download, Share2, Mail, Link2, ReceiptText, ExternalLink, Link2Off, MessageCircle, X } from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'
import WalletDrawer from './WalletDrawer.vue'

const props = defineProps({ refundId:Number, path:{type:String,required:true}, title:String, description:String, filename:String, invoice:Boolean })
const {can}=useCurrentUser()
const allowed=computed(()=>can(CAP.ACCEPT_PAYMENTS)&&can(props.invoice?CAP.EXPORT_BOOKINGS:props.path.includes('/provider-members/')?CAP.EXPORT_SUBSCRIPTIONS:CAP.EXPORT_PAYMENTS))
const working=ref(false), status=ref(''), error=ref(''), item=ref(null), open=ref(false)
const attach=ref(false), confirmRevoke=ref(false), manual=ref(false)
let version=0
function close(){
  version++
  open.value=false
  working.value=false
  item.value=null
  status.value=error.value=''
  attach.value=confirmRevoke.value=manual.value=false
}
watch(()=>props.path, close)
async function request(action){
  if(working.value)return
  const ticket=++version
  working.value=true
  status.value=error.value=''
  try {
    const result=await apiFetch(props.path+'/document',{method:'POST',body:{action,attach:attach.value,...(props.refundId ? {refund_id:props.refundId} : {})}})
    if(ticket!==version)return
    if(!result.success)throw Error(result.message||'Document unavailable.')
    item.value=result.data
    if(action==='email')status.value=result.data.preview?'Preview only. Email delivery is disabled.':'Email sent.'
    if(action==='revoke'){
      confirmRevoke.value=manual.value=false
      status.value='Previous links disabled. You can share the new link below.'
    }
  } catch(e){if(ticket===version)error.value=e.message}
  finally{if(ticket===version)working.value=false}
}
async function copy(){
  try{await navigator.clipboard.writeText(item.value.url);status.value='Link copied.'}
  catch{manual.value=true}
}
async function share(){
  if(!navigator.share)return copy()
  try{await navigator.share({title:props.title,url:item.value.url})}
  catch(e){if(e.name!=='AbortError')await copy()}
}
function show(){
  open.value=true
  request('link')
}
</script>
<template>
  <div v-if="allowed" class="receipt-tools">
    <button type="button" class="document-trigger" @click="show"><ReceiptText :size="16"/>{{invoice?'Booking invoice':title==='Refund receipt'?'Refund receipt':'View receipt'}}<ExternalLink :size="14"/></button>
    <WalletDrawer v-if="open" nested :title="title" :subtitle="item?.reference || 'Bookboll'" @close="close">
      <div class="doc-panel">
        <p v-if="description">{{description}}</p>
        <div v-if="error" role="alert">{{error}}</div>
        <button v-if="!item && !working" @click="request('link')">Try again</button>
        <p v-if="!item && working" role="status">Preparing document…</p>
        <template v-if="item">
          <div class="doc-actions">
            <a class="main" :href="item.url" target="_blank" rel="noopener noreferrer"><ExternalLink/>View {{invoice?'invoice':'receipt'}}</a>
            <a :href="item.url+'/pdf'" rel="noreferrer"><Download/>Download PDF</a>
          </div>
          <section>
            <h3>Share a private link</h3>
            <p>Anyone with the link can view this document for 30 days.</p>
            <div class="doc-actions">
              <button @click="copy"><Link2/>Copy link</button>
              <button @click="share"><Share2/>Share</button>
              <a :href="'https://wa.me/?text='+encodeURIComponent(item.url)" target="_blank" rel="noopener noreferrer"><MessageCircle/>WhatsApp</a>
            </div>
            <input v-if="manual" type="text" aria-label="Copy document link" readonly :value="item.url" @focus="$event.target.select()"/>
          </section>
          <section v-if="item.can_email">
            <h3>Email the customer</h3>
            <label><input type="checkbox" v-model="attach"/> Also attach a PDF</label>
            <button @click="request('email')" :disabled="working"><Mail/>Send {{attach?'link and PDF':'link'}}</button>
          </section>
          <p v-else>No customer email on file.</p>
          <div role="status" v-if="status">{{status}}</div>
          <button v-if="!confirmRevoke" class="reset" @click="confirmRevoke=true"><Link2Off/>Disable previous links</button>
          <section v-else>
            <p>All previous links, including emailed links, will stop working.</p>
            <div class="doc-actions">
              <button :disabled="working" class="reset" @click="request('revoke')">Disable links</button>
              <button @click="confirmRevoke=false"><X/>Cancel</button>
            </div>
          </section>
        </template>
      </div>
    </WalletDrawer>
  </div>
</template>
<style scoped>
.document-trigger,.doc-panel button,.doc-panel a{display:inline-flex;align-items:center;justify-content:center;gap:7px;min-height:40px;padding:9px 12px;border:1px solid var(--border);border-radius:9px;background:var(--surface);color:var(--info-ink);line-height:1.3;font-family:inherit;font-size:13px;font-weight:600;cursor:pointer;text-decoration:none}
.document-trigger{background:var(--info-bg);border:0;margin:4px 0 10px}
.doc-panel{display:grid;gap:20px;line-height:1.55;color:var(--text);font-size:14px}
.doc-panel section{display:grid;gap:12px;border-top:1px solid var(--border);padding-top:18px}
.doc-panel svg{width:16px;height:16px}.doc-panel h3,.doc-panel p{margin:0}.doc-panel h3{font-size:16px}
.doc-panel p{color:var(--text-muted);overflow-wrap:anywhere}.doc-panel label{display:flex;align-items:center;gap:9px}
.doc-actions{display:flex;flex-wrap:wrap;gap:8px}.doc-actions>*{flex:1 0 auto}
.doc-panel .main{background:#1655ce;color:white;border-color:transparent}
.doc-panel .reset,.doc-panel [role=alert]{color:var(--danger-ink)}.doc-panel [role=status]{color:var(--positive-ink)}
.doc-panel input[type=text]{width:100%;min-width:0}.doc-panel input[type=checkbox]{width:18px;height:18px}
.doc-panel button:disabled{opacity:.55;cursor:wait}.doc-panel button:hover,.document-trigger:hover{border-color:var(--primary)}
@media(max-width:560px){.document-trigger,.doc-panel button,.doc-panel a{min-height:44px}.doc-actions>*{flex-basis:45%}}
</style>
