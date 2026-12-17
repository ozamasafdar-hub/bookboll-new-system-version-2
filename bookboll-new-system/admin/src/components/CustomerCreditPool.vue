<script setup>
import {computed,ref,watch,onBeforeUnmount} from 'vue'
import {useRoute,useRouter} from 'vue-router'
import {ShieldCheck, CircleAlert, LockKeyhole, ArrowUpRight, ChevronDown, ChevronRight, Search} from 'lucide-vue-next'
import WalletAmount from './WalletAmount.vue'
import WalletMovement from './WalletMovement.vue'
import WalletDrawer from './WalletDrawer.vue'
import WalletTrace from './WalletTrace.vue'
import {poolQuote,poolExchange} from '../lib/walletMovements.js'
import {walletStatusTone} from '../lib/walletAmounts.js'
import {apiFetch} from '../lib/api.js'
import {walletMoney as money} from '../lib/walletDirectory.js'
import {movements} from '../lib/creditPool.js'
import RecordLinks from './RecordLinks.vue'

defineEmits(['open'])
const route=useRoute(),router=useRouter()

const buckets=[
 ['cleared_minor','Cleared'],['pending_minor','Pending release'],['reserved_minor','At checkout'],
 ['return_pending_minor','Restoring credit'],['card_pending_minor','Returning to cards']
]
const filters=ref({}),data=ref(null),busy=ref(false),error=ref(''),selected=ref(null)
const matched=computed(()=>data.value?.difference_minor===0 && data.value?.activity_difference_minor===0)

const signed=n=>(n>0?'+':'')+money(n)
const date=at=>new Date(at).toLocaleString(undefined,{dateStyle:'medium',timeStyle:'short'})
function destination(row){
 if(row.credit_kind==='bank') return row.state==='Credit restored'?'Customer wallet':row.amount_minor<0?'Original card':'Card refund hold'
 if(row.credit_kind==='reserved')return 'Checkout hold'
 if(row.credit_kind==='spent'){
   if(row.operator==='event_host')return 'Host credit and Bookboll fees'
   if(row.provider_name)return row.provider_name+' and Bookboll fees'
   return row.business_id?'Provider #'+row.business_id:'Bookboll balance'
 }
 return row.amount_minor<0?'Credit reversed':'Customer wallet'
}
let request=0
const query=computed(()=>{
 const {movement,search,from,to,page}=route.query
 return {movement:Object.hasOwn(movements,movement)?movement:'credit',search:search||'',from:from||'',to:to||'',page:Math.max(1,Number(page)||1)}
})
async function reload(){
 const id=++request
 busy.value=true
 error.value=''
 try{
  const result=await apiFetch('/admin/customer-wallets/pool',{query:query.value})
  if(id!==request)return
  if(!result.success)throw new Error(result.message||'Credit pool unavailable.')
  data.value=result.data
 }catch(e){if(id===request){error.value=e.message;data.value=null}}
 finally{if(id===request)busy.value=false}
}
function apply(page=1){
 const q={tab:'pool'}
 for(const key of ['search','movement','from','to'])if(filters.value[key])q[key]=filters.value[key]
 if(page>1)q.page=page
 router.push({path:'/customer-wallets',query:q})
}
watch(query,values=>{filters.value={...values};selected.value=null;reload()},{immediate:true})
onBeforeUnmount(()=>request++)
defineExpose({reload})
</script>

<template>
 <div class="pool" :aria-busy="busy">
  <section v-if="data" class="pool-overview">
   <div class="pool-summary">
    <div class="pool-total"><span><LockKeyhole :size="16"/>Protected customer credit</span><strong>{{money(data.pool.protected_minor)}}</strong>
     <small>Excluded from company and provider payouts.</small>
    </div>
    <div class="pool-check" :class="{problem:!matched}" :role="matched?'status':'alert'">
     <b><component :is="matched?ShieldCheck:CircleAlert" :size="17"/>{{matched?'Reconciled':'Review differences'}}</b>
     <span>Difference from wallets <strong>{{signed(data.difference_minor)}}</strong></span>
     <span v-if="data.activity_difference_minor">Difference from activity <strong>{{signed(data.activity_difference_minor)}}</strong></span>
    </div>
   </div>
   <details><summary>How the total adds up <ChevronDown :size="16"/></summary>
    <dl class="pool-buckets"><div v-for="[key,label] in buckets" :key="key"><dt>{{label}}</dt><dd>{{money(data.pool[key])}}</dd></div></dl>
    <p>Wallet backing {{money(data.wallets_minor)}} · Activity balance {{money(data.activity_minor)}}</p>
    <p>Clearing tracks the funds behind credit. Check Customers for what each person can spend.</p>
   </details>
  </section>
  <section class="pool-statement">
   <h2>Pool activity <small v-if="data">{{data.entries.total}} {{data.entries.total===1?'record':'records'}}</small></h2>
   <form @submit.prevent="apply()">
    <label>Search<input type="search" v-model.trim="filters.search" maxlength="100" placeholder="Customer, payment or booking"/></label>
    <label>Movement<select v-model="filters.movement"><option v-for="(name,key) in movements" :key="key" :value="key">{{name}}</option></select></label>
    <label>From<input type="date" v-model="filters.from"/></label><label>To<input type="date" :min="filters.from" v-model="filters.to"/></label>
    <button class="btn btn-primary" type="submit" :disabled="busy"><Search :size="15"/> Apply</button>
    <button class="btn" type="button" @click="filters={movement:'credit'};apply()">Reset</button>
   </form>
   <p v-if="error" role="alert" class="problem">{{error}}</p>
   <p v-else-if="busy" role="status">Checking credit activity…</p>
   <p v-else-if="!data?.entries.data.length">No credit activity matches these filters.</p>
   <template v-else>
    <div class="pool-grid pool-labels"><span>Movement</span><span>Customer</span><span>Pool change</span><span>Balance after</span></div>
    <article v-for="row in data.entries.data" :key="row.key">
     <div class="pool-grid pool-row">
      <span class="pool-type"><WalletMovement ledger="pool" :row="row" :title="row.description"/><small>{{date(row.created_at)}}</small></span>
      <span class="pool-person">{{row.customer || 'Customer #'+row.customer_id}}<small>Credit #{{row.credit_id}}</small><span class="pool-state" :data-tone="walletStatusTone(row.state)">{{row.state}}</span></span>
      <span class="pool-change" :class="{gain:row.amount_minor>0,loss:row.amount_minor<0}">
       <WalletAmount :minor="row.amount_minor" :quote="poolQuote(row)" :recorded-minor="row.native_minor" signed/>
       <small v-if="!row.amount_minor">{{money(row.related_minor)}} within pool</small>
      </span>
      <span class="pool-running"><small>Balance after</small>{{money(row.balance_after_minor)}}</span>
      <button type="button" class="pool-open" :aria-label="'View '+row.description+' for credit #'+row.credit_id+', '+signed(row.amount_minor)+', '+date(row.created_at)" aria-haspopup="dialog" @click="selected=row.key"><ChevronRight :size="17"/></button>
     </div>
     <WalletDrawer v-if="selected===row.key" :title="row.description" :subtitle="date(row.created_at)" @close="selected=null">
      <div class="pool-movement">
       <div><b>{{row.customer || 'Customer #'+row.customer_id}}</b><small>{{row.state}}</small></div>
       <WalletAmount :minor="row.amount_minor" :quote="poolQuote(row)" :recorded-minor="row.native_minor" signed/>
      </div>
      <WalletTrace :row="row" ledger="pool"/>
      <div class="pool-trace">
      <b>{{destination(row)}}</b>
      <p v-if="row.amount_minor===0">{{money(row.related_minor)}} held or released within the pool</p>
      <p v-if="row.credit_kind==='host'">Host earnings stay in Bookboll credit. They cannot be returned to a card.</p>
      <p v-if="row.credit_kind==='spent' && row.provider_share_minor!=null">Provider share {{money(row.provider_share_minor)}} · Bookboll fee {{money(row.sale_fee_minor)}}</p>
      <p v-if="poolExchange(row)">Checkout total {{money(row.sale_minor)}} · {{poolExchange(row).label}} the {{money(poolExchange(row).minor)}} exchange difference.</p>
      <p v-if="row.event_id">Event #{{row.event_id}}</p>
      <p v-if="row.native_minor!=null">Source amount {{money(Math.abs(row.native_minor),row.native_currency,row.native_factor)}}</p>
      <nav aria-label="Related credit records">
       <button @click="selected=null;$emit('open',row.customer_id)">Open wallet <ArrowUpRight :size="14"/></button>
       <RouterLink v-if="row.source_payment_id" :to="{path:'/payments',query:{payment:row.source_payment_id}}">Original payment #{{row.source_payment_id}} <ArrowUpRight :size="14"/></RouterLink>
      </nav>
      <RecordLinks v-if="row.credit_payment_id || row.booking_id || row.member_id" :member-id="row.member_id" :booking-id="row.booking_id" :payment-id="row.credit_payment_id" current="pool"/>
     </div>
     </WalletDrawer>
    </article>
    <footer v-if="data.entries.last_page>1">
      <button class="btn" :disabled="query.page<=1" @click="apply(query.page-1)">Previous</button>
      <span>{{query.page}} / {{data.entries.last_page}}</span>
      <button class="btn" :disabled="query.page>=data.entries.last_page" @click="apply(query.page+1)">Next</button>
    </footer>
   </template>
  </section>
 </div>
</template>

<style scoped>
.pool{container-type:inline-size;display:grid;gap:16px;color:var(--text);font-size:14px;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
.pool section{background:var(--surface);border:1px solid var(--border);border-radius:14px;min-width:0}
.pool-summary,.pool-total span,.pool-check b,summary,.pool-trace nav,footer,.pool-trace nav>*{display:flex;align-items:center;gap:9px}
.pool-summary{justify-content:space-between;flex-wrap:wrap;gap:18px;padding:22px}
.pool-total,.pool-check{display:grid;gap:6px}
.pool-total>strong{font-size:clamp(24px,3.2vw,32px);letter-spacing:-.7px;line-height:1.25}
.pool-total span,.pool-check b {font-weight:650}
.pool-total svg,.pool-check b,.gain{color:var(--positive-ink)}
.pool-check{background:var(--positive-bg);padding:14px 18px;border-radius:10px;font-size:13px}
.pool-check span{display:flex;flex-wrap:wrap;gap:10px;justify-content:space-between}
.pool .problem{background:var(--warning-bg);padding:14px 18px}
.problem b,.pool .problem{color:var(--warning-ink)}
.pool small,.pool p,dt,.pool-labels{font-size:12.5px;color:var(--text-secondary);font-weight:400;line-height:1.5}
.pool small{display:block;margin-top:3px}
.pool p{margin:8px 0}
details{padding:0 22px 6px;border-top:1px solid var(--border)}
summary{min-height:44px;cursor:pointer;justify-content:space-between;font-weight:600;font-size:13px;list-style:none}
details[open] svg,[aria-expanded=true]>svg{transform:rotate(180deg)}
.pool-buckets{display:grid;grid-template-columns:repeat(auto-fit,minmax(132px,1fr));gap:12px;margin:4px 0 15px}
dd{margin:4px 0;font-weight:650}
.pool-statement{padding:18px}
h2{font-size:17px;display:flex;gap:10px;align-items:baseline;margin:0 0 16px}
form{display:grid;grid-template-columns:minmax(170px,1.6fr) minmax(130px,1fr) repeat(2,minmax(130px,1fr)) auto auto;align-items:end;gap:10px;margin-bottom:18px}
label{display:grid;gap:5px;font-size:12px;font-weight:600;min-width:0}
input,select{background:var(--surface);border:1px solid var(--border);border-radius:8px;font:inherit;font-size:13px;font-weight:400;color:var(--text);padding:0 8px;width:100%;min-width:0;box-sizing:border-box}
input,select,.btn{min-height:42px}
.pool-grid{display:grid;align-items:center;grid-template-columns:1.7fr 1.1fr 1fr 1fr 16px;gap:16px;padding:14px 10px;text-align:start}
.pool-labels{background:var(--bg);border-radius:8px;padding-block:10px}
.pool-row{width:100%;font:inherit;font-size:13px;line-height:1.45;background:transparent;border:0;color:inherit;cursor:pointer}
.pool-row:hover,.pool-row:focus-within,.pool-trace{background:color-mix(in srgb,var(--primary) 5%,var(--surface))}
article+article{border-top:1px solid var(--border)}
.pool-row{position:relative;isolation:isolate}
.pool-row>*{min-width:0}
.pool-type :deep(.movement-info){position:relative;z-index:2}
.pool-type>small{padding-inline-start:37px}
.pool-open{border:0;color:var(--info-ink);background:transparent;display:grid;place-items:center;padding:0;cursor:pointer}
.pool-open::after{content:"";position:absolute;inset:0;z-index:1}
.pool-open:focus-visible::after{outline:2px solid var(--info-ink);outline-offset:-2px}
.pool-state{font-size:12px;display:inline-block;margin-top:4px;font-weight:600}
.pool-state[data-tone=warning]{color:var(--warning-ink)}
.pool-state[data-tone=success]{color:var(--positive-ink)}
.pool-state[data-tone=danger]{color:var(--danger-ink)}
.pool-change{font-weight:650}
.pool-movement{display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:center;overflow-wrap:anywhere}
.pool-movement small{display:block;font-size:13px;color:var(--text-secondary);margin-top:5px}
.pool-movement .wallet-amount{font-size:20px;font-weight:700;align-items:flex-end}
.pool-trace{border-radius:12px;line-height:1.55}
.pool-trace nav{display:flex;gap:10px}
.pool-trace nav>*{display:inline-flex;align-items:center;gap:5px}
.pool-trace nav button{color:var(--info-ink);font-weight:650}
.pool-change,.pool-running,.pool-labels span:nth-child(n+3){text-align:end}
.pool-running small{display:none}
.loss{color:var(--danger-ink)}
.pool-trace{padding:12px 16px 18px;font-size:13px}
.pool-trace nav{flex-wrap:wrap}
.pool-trace nav>*{color:var(--info-ink);border:0;cursor:pointer;padding:0 6px;min-height:42px;font:inherit;font-weight:600;background:transparent;text-decoration:none}
footer{margin-top:12px;justify-content:space-between}
@container(max-width:860px){form{grid-template-columns:repeat(4,minmax(0,1fr))}form label:nth-child(-n+2){grid-column:span 2}}
@container(max-width:680px){
 .pool-summary,.pool-statement{padding:14px}.pool-check{width:100%}details{padding-inline:14px}
 form{grid-template-columns:repeat(2,minmax(0,1fr))}
 .pool-labels{display:none}
 .pool-row{grid-template-columns:minmax(0,1.2fr) minmax(0,1fr);grid-template-areas:"type change" "person balance";padding:14px 3px;gap:10px;position:relative}
 .pool-type{grid-area:type;align-items:flex-start}.pool-change{grid-area:change}.pool-person{grid-area:person;padding-inline-start:24px}
 .pool-running{grid-area:balance}.pool-running small{display:block;margin:0}
 .pool-open{position:absolute;inset:0;width:100%;height:100%}.pool-open svg{position:absolute;bottom:25px;inset-inline-start:3px}
 .pool small{font-size:12px}.pool-type>small{padding-inline-start:0}.pool-row .pool-type{grid-column:1/-1}.pool-row{grid-template-areas:"type type" "person change" "person balance"}
}
</style>
