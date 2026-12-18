<script setup>
import SaleContributions from '../components/SaleContributions.vue'
import WalletMovement from '../components/WalletMovement.vue'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Wallet, Users, LockKeyhole, RefreshCw, Search, ArrowUpRight, X, ShieldCheck, Clock3, RotateCcw, PauseCircle } from 'lucide-vue-next'
import CreditPool from '../components/CustomerCreditPool.vue'
import CreditSourceSummary from '../components/CreditSourceSummary.vue'
import {sourceStatus} from '../lib/creditPool.js'
import { useRoute } from 'vue-router'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP } from '../lib/permissions.js'
const {can,currentUser}=useCurrentUser()
import { apiFetch } from '../lib/api.js'
import RefundTimeline from '../components/RefundTimeline.vue'
const route=useRoute()
const poolView=computed(()=>route.query.tab==='pool')
const poolPanel=ref(null)
const bankRefund=ref(null),bankAmount=ref(''),bankReason=ref(''),bankError=ref(''),bankKey=ref('')
function customerEscape(event){
  // Let the expanded movement tooltip consume the first Escape.
  if(event.target.closest?.('.movement-info[aria-expanded="true"]'))return
  event.stopPropagation()
  if(!review.value && !bankRefund.value)detail.value=null
}
function startBankRefund(entry){bankRefund.value=entry;const digits=new Intl.NumberFormat('en',{style:'currency',currency:entry.currency}).resolvedOptions().maximumFractionDigits;bankAmount.value=(entry.remaining_minor/10**digits).toFixed(digits);bankReason.value='Customer requested bank refund';bankError.value='';bankKey.value=crypto.randomUUID()}
async function issueBankRefund(){
 if(busy.value || !canRefund.value || !bankRefund.value?.bank_refund_eligible)return
 const entry=bankRefund.value;const digits=new Intl.NumberFormat('en',{style:'currency',currency:entry.currency}).resolvedOptions().maximumFractionDigits
 const raw=String(bankAmount.value).trim()
 const [whole,fraction='']=raw.split('.')
 const amount=Number(whole)*10**digits+Number(fraction.padEnd(digits,'0'))
 if(!/^\d+(?:\.\d+)?$/.test(raw)||fraction.length>digits||!Number.isSafeInteger(amount)||amount<=0||amount>entry.remaining_minor){bankError.value='Enter a valid '+entry.currency+' amount up to '+money(entry.remaining_minor,entry.currency)+'.';return}
 busy.value=true;bankError.value=''
 try{const r=await apiFetch('/admin/customer-wallets/credits/'+entry.id+'/bank-refund',{method:'POST',body:{amount_minor:amount,request_key:bankKey.value,reason:bankReason.value.trim()}});if(!r.success){bankError.value=r.message;return}bankRefund.value=null;await open(detail.value.customer.id);await load()}finally{busy.value=false}
}
async function refreshBankRefund(id){busy.value=true;try{const r=await apiFetch('/admin/customer-wallets/bank-refunds/'+id+'/refresh',{method:'POST'});if(!r.success)error.value=r.message;else{await open(detail.value.customer.id);await load()}}finally{busy.value=false}}

const data=ref(null),detail=ref(null),loading=ref(false),error=ref(''),search=ref(''),sort=ref('name'),page=ref(1),busy=ref(false),review=ref(null),reason=ref('')
const money=(n,c='AUD')=>{const f=new Intl.NumberFormat(undefined,{style:'currency',currency:c,currencyDisplay:'code'});return f.format(Number(n||0)/10**f.resolvedOptions().maximumFractionDigits)}
const cards=[
 {key:'available_minor',label:'Available credit',icon:Wallet,tone:'green'},
 {key:'pending_minor',label:'Pending credit',icon:Clock3,tone:'blue'},
 {key:'reserved_minor',label:'In checkout',icon:ShieldCheck,tone:'purple'},
 {key:'refund_pending_minor',label:'Refunds pending',icon:RotateCcw,tone:'amber'}
]
const currency=ref('')
const totals=computed(()=>data.value?.currency_totals || [])
const visibleBalances=items=>(items||[]).filter(b=>!currency.value || b.currency===currency.value)
const canRefund=computed(()=>['super_admin','admin'].includes(currentUser.value?.role) && can(CAP.REFUND_STRIPE))
const canSortAmount=computed(()=>!!currency.value || totals.value.length===1)
function changeFilter(){
 if(!canSortAmount.value)sort.value='name'
 page.value=1
 load()
}
const entryLabel=entry=>entry.source_type==='event_earnings'?'Host earnings':entry.payment_type==='event_join'?'Event join refund':entry.decision_state?'Customer refund':entry.title
let request=0,searchTimer
async function load(){if(poolView.value)return poolPanel.value?.reload();const id=++request;loading.value=true;error.value='';const r=await apiFetch('/admin/customer-wallets',{query:{currency:currency.value||undefined,search:search.value,sort:sort.value,direction:sort.value==='name'?'asc':'desc',page:page.value}});if(id!==request)return;loading.value=false;if(r.success){data.value=r.data;if(!canSortAmount.value && sort.value!=='name')changeFilter()}else error.value=r.message||'Unable to load customer wallets.'}
async function open(id){busy.value=true;error.value='';const r=await apiFetch('/admin/customer-wallets/'+id);busy.value=false;if(r.success)detail.value=r.data;else error.value=r.message}
async function refresh(){if(!can(CAP.MANAGE_CREDIT_HOLDS) || (!currentUser.value?.platform_scope_all && currentUser.value?.role!=='super_admin'))return load();busy.value=true;const r=await apiFetch('/admin/customer-wallets/refresh',{method:'POST'});if(!r.success)error.value=r.message;else {await load();if(detail.value)await open(detail.value.customer.id)}busy.value=false}
function beginReview(entry){review.value=entry;reason.value=''}
async function saveHold(){if(reason.value.trim().length<5)return;busy.value=true;const r=await apiFetch('/admin/customer-wallets/credits/'+review.value.id+'/hold',{method:'POST',body:{hold:review.value.state!=='on_hold',reason:reason.value.trim()}});busy.value=false;if(!r.success){error.value=r.message;return}review.value=null;await open(detail.value.customer.id);await load()}
watch(search,()=>{clearTimeout(searchTimer);searchTimer=setTimeout(changeFilter,250)})
watch([poolView,()=>route.query.customer],async ([pool,customer],_,cleanup)=>{
 let active=true
 cleanup(()=>{active=false})
 detail.value=null
 error.value=''
 clearTimeout(searchTimer)
 if(!pool) await load()
 if(active && /^\d+$/.test(String(customer||'')))await open(Number(customer))
},{immediate:true})
onBeforeUnmount(()=>{request++;clearTimeout(searchTimer)})
</script>
<template>
 <div class="page cw-page">
  <header class="cw-heading"><div><h1>Customer wallets</h1><p v-if="poolView">Protected funds and credit activity in AUD.</p><p v-else>Balances in each customer’s checkout currency.</p></div><button class="btn btn-secondary" :disabled="busy||loading" @click="poolView ? load() : refresh()"><RefreshCw :size="16" /> Refresh</button></header>
  <nav v-if="data?.can_view_pool || poolView" aria-label="Customer wallets" class="cw-tabs">
   <RouterLink to="/customer-wallets" :aria-current="!poolView?'page':undefined"><Users :size="17"/>Customers</RouterLink>
   <RouterLink to="/customer-wallets?tab=pool" :aria-current="poolView?'page':undefined"><LockKeyhole :size="16"/>Credit pool</RouterLink>
  </nav>
  <p v-if="error" class="cw-error" role="alert">{{ error }}</p>
  <CreditPool v-if="poolView" ref="poolPanel" @open="open" />
  <template v-else>
  <section class="cw-metrics" aria-label="Customer balances by currency">
   <article v-for="card in cards" :key="card.key" :class="card.tone">
    <span class="cw-symbol"><component :is="card.icon" :size="19" /></span><span>{{ card.label }}</span>
    <strong v-for="item in visibleBalances(totals)" :key="item.currency">{{money(item[card.key],item.currency)}}</strong>
    <strong v-if="!visibleBalances(totals).length">—</strong>
   </article>
  </section>
  <p class="cw-policy"><ShieldCheck :size="15" /> Only unused refunds can go back to the original payer’s card. Host earnings stay in Bookboll credit.</p>
  <p v-if="data?.pool_difference_minor" role="alert" class="cw-error">Protected pool differs from customer balances by {{ money(Math.abs(data.pool_difference_minor)) }}. Review pool activity before payout.</p>
  <section class="cw-records"><header><div><h2>Credit holders</h2><small>{{ data?.total||0 }} {{ data?.total===1?'customer':'customers' }}</small></div><label class="cw-search"><Search :size="16" /><input v-model="search" placeholder="Name, email, payment or credit ID" aria-label="Search customer wallets" /></label><label class="cw-sort">Currency <select v-model="currency" @change="changeFilter"><option value="">All currencies</option><option v-for="b in totals" :key="b.currency">{{ b.currency }}</option><option v-if="currency && !totals.some(b=>b.currency===currency)">{{currency}}</option></select></label>
   <label class="cw-sort">Sort by <select v-model="sort" @change="changeFilter"><option value="name">Customer name</option><option :disabled="!canSortAmount" value="available">Available credit</option><option :disabled="!canSortAmount" value="pending">Pending credit</option><option :disabled="!canSortAmount" value="refunds">Pending refunds</option></select></label><small v-if="!canSortAmount" class="cw-sort-note">Choose a currency to sort by amount.</small></header>
   <p v-if="loading" class="cw-empty" role="status">Loading wallets…</p>
   <div v-else-if="!data?.data?.length" class="cw-empty"><Wallet :size="28" /><h3>No matching wallets</h3><p>Check your search or currency filter.</p></div>
   <div v-else class="cw-table-wrap"><table>
    <thead><tr><th>Customer</th><th v-for="card in cards" :key="card.key">{{card.label}}</th><th><span class="sr-only">Actions</span></th></tr></thead>
    <tbody><tr v-for="row in data.data" :key="row.id">
     <td data-label="Customer"><strong>{{row.name}}</strong><small>{{row.email}}</small>
      <template v-for="item in visibleBalances(row.balances)" :key="item.currency"><small v-if="item.debt_minor" class="cw-error">{{money(item.debt_minor,item.currency)}} to recover</small></template>
     </td>
     <td v-for="card in cards" :key="card.key" :data-label="card.label"><div class="cw-amounts"><span v-for="item in visibleBalances(row.balances)" :key="item.currency">{{money(item[card.key],item.currency)}}</span></div></td>
     <td><button class="btn btn-secondary" :disabled="busy" @click="open(row.id)">Open wallet <ArrowUpRight :size="14" /></button></td>
    </tr></tbody>
   </table></div>
   <footer v-if="data?.total>25"><button class="btn btn-secondary" :disabled="page===1||loading" @click="page--;load()">Previous</button><span>Page {{ page }} of {{ Math.ceil(data.total/25) }}</span><button class="btn btn-secondary" :disabled="page*25>=data.total||loading" @click="page++;load()">Next</button></footer>
  </section>
  </template>
  <Teleport to="body"><div v-if="detail" class="cw-backdrop" @click.self="!review && !bankRefund && (detail=null)"><section v-dialog-focus class="cw-drawer" role="dialog" aria-modal="true" aria-labelledby="cw-title" @keydown.esc="customerEscape"><header><div><small>Customer wallet</small><h2 id="cw-title">{{ detail.customer.name }}</h2><p>{{ detail.customer.email }}</p></div><button class="btn btn-secondary cw-close" aria-label="Close customer wallet" :disabled="busy || !!bankRefund || !!review" @click="detail=null"><X :size="20" /></button></header><div class="cw-body">
    <section v-for="item in detail.balances" :key="item.currency" class="cw-customer-balance">
     <div class="cw-total"><Wallet :size="22" /><span>Available credit</span><strong>{{money(item.available_minor,item.currency)}}</strong></div>
     <dl class="cw-balances"><div v-for="card in cards.slice(1)" :key="card.key"><dt>{{card.label}}</dt><dd>{{money(item[card.key],item.currency)}}</dd></div>
      <div v-if="item.debt_minor" class="cw-error"><dt>To recover</dt><dd>{{money(item.debt_minor,item.currency)}}</dd></div>
     </dl>
    </section>
    <details class="cw-accounting"><summary>Accounting backing · AUD</summary>
     <dl class="cw-balances"><div v-for="card in cards" :key="card.key"><dt>{{card.label}}</dt><dd>{{money(detail.backing[card.key])}}</dd></div>
      <div v-if="detail.backing.debt_minor"><dt>To recover</dt><dd>{{money(detail.backing.debt_minor)}}</dd></div>
     </dl>
    </details>
    <h3>Credit sources & activity</h3><article v-for="entry in detail.entries" :key="entry.id" class="cw-entry"><div class="cw-entry-title"><h4><WalletMovement :row="entry" ledger="customer" :title="entryLabel(entry)"/></h4><span class="cw-state" :class="entry.state">{{ sourceStatus(entry) }}</span></div><CreditSourceSummary :entry="entry" :money="money"/>
    <p v-if="entry.source_type==='event_earnings'" class="cw-host">Host earnings are for spending only. They can’t be refunded to a bank.</p>
    <SaleContributions :sale="entry.reward_sale || undefined"/>
      <RefundTimeline v-if="entry.reconciliation_payment_id" :payment-id="entry.reconciliation_payment_id" @checked="detail && open(detail.customer.id); load()"/>
    <details class="cw-accounting"><summary>Payment details</summary><p v-if="entry.title!==entryLabel(entry)">{{entry.title}}</p><p>Recorded backing: {{money(entry.backing_aud_minor)}} · Remaining: {{money(entry.remaining_backing_aud_minor)}}</p><p>{{ entry.banked ? 'Backing received in Wise' : 'Awaiting matched Stripe payout and Wise receipt' }}</p><p v-if="entry.available_at">{{entry.source_type==='refund_credit'?'Credit issued':'Event release'}}: {{ new Date(entry.available_at).toLocaleString() }}</p><p v-if="entry.refund_consent?.recorded_at">Credit refund recorded {{new Date(entry.refund_consent.recorded_at).toLocaleString()}} · User #{{entry.refund_consent.recorded_by}}</p></details><p v-if="entry.blocked_reason" class="cw-error">{{ entry.blocked_reason }}</p><div class="cw-entry-actions"><button v-if="canRefund && entry.source_type==='refund_credit' && entry.bank_refund_eligible" class="btn btn-primary" :disabled="busy" @click="startBankRefund(entry)">Refund to original payment</button><RouterLink v-if="entry.payment_id && can(CAP.VIEW_PAYMENTS)" :to="{path:'/payments',query:{payment:entry.payment_id}}" @click="detail=null">Source payment <ArrowUpRight :size="13" /></RouterLink><button v-if="can(CAP.MANAGE_CREDIT_HOLDS) && (entry.remaining_minor>0 || entry.state==='on_hold')" class="cw-review" @click="beginReview(entry)"><PauseCircle :size="14" /> {{ entry.state==='on_hold' ? 'Release review hold' : 'Pause spending' }}</button></div><div v-for="r in entry.bank_refunds" :key="r.id" class="cw-bank-record"><b>{{money(r.amount_minor,r.currency)}}</b><span>{{r.status==='failed'||r.status==='canceled'?'Bank refund failed · credit restored':r.status==='succeeded'?'Refunded to original payment':'Bank refund processing · credit reserved'}}</span><button v-if="canRefund && !['succeeded','failed','canceled'].includes(r.status)" class="cw-review" :disabled="busy" @click="refreshBankRefund(r.id)">Check status</button></div><div v-if="entry.uses.length" class="cw-uses"><div v-for="use in entry.uses" :key="use.id"><span><RouterLink v-if="use.payment_id && can(CAP.VIEW_PAYMENTS)" :to="{path:'/payments',query:{payment:use.payment_id}}" @click="detail=null">Payment #{{ use.payment_id }} <ArrowUpRight :size="12" /></RouterLink><span v-else>{{use.title}}</span><small>{{ use.state==='refund_pending'?'Refund awaiting funding':use.state.replaceAll('_',' ') }}</small></span><b>{{ money(use.amount_minor,entry.currency) }}</b></div></div></article></div></section></div>
   <div v-if="review" class="cw-backdrop cw-modal-backdrop" @click.self="review=null"><section v-dialog-focus class="cw-modal" role="dialog" aria-modal="true" aria-labelledby="cw-review-title" @keydown.esc.stop="review=null"><ShieldCheck :size="28" /><h2 id="cw-review-title">{{ review.state==='on_hold'?'Release credit hold?':'Pause credit spending?' }}</h2><p>This affects the unspent credit from this receipt. Its amount and history stay intact.</p><label>Reason<textarea v-model="reason" rows="3" maxlength="255" placeholder="Record the reason for this review" /></label><footer><button class="btn btn-secondary" :disabled="busy" @click="review=null">Cancel</button><button class="btn btn-primary" :disabled="busy||reason.trim().length<5" @click="saveHold">{{ review.state==='on_hold'?'Release hold':'Pause spending' }}</button></footer></section></div>
   <div v-if="bankRefund" class="cw-backdrop cw-modal-backdrop"><section v-dialog-focus class="cw-modal" role="dialog" aria-modal="true" aria-labelledby="cw-bank-title"><RotateCcw :size="28"/><h2 id="cw-bank-title">Refund to original payment</h2><p>{{detail.customer.name}} · {{entryLabel(bankRefund)}} · Payment #{{bankRefund.payment_id}}</p><label>Refund amount ({{bankRefund.currency}})<input v-model="bankAmount" inputmode="decimal" :disabled="busy"/></label><small>Unused credit: {{money(bankRefund.remaining_minor,bankRefund.currency)}}</small><label>Reason<textarea v-model="bankReason" rows="2" maxlength="255" :disabled="busy"/></label><p>Credit is reserved until the card refund completes. The sale won’t be reversed again.<span v-if="bankRefund.refund_fee_payer"> {{bankRefund.refund_fee_payer==='provider'?'The provider':'Bookboll'}} covers the original fees.</span></p><p v-if="bankError" class="cw-error" role="alert">{{bankError}}</p><footer><button class="btn btn-secondary" :disabled="busy" @click="bankRefund=null">Keep credit</button><button class="btn btn-primary" :disabled="busy||bankReason.trim().length<5" @click="issueBankRefund">{{busy?'Processing…':'Refund online'}}</button></footer></section></div>
  </Teleport>
 </div>
</template>
<style scoped>
.cw-tabs{display:flex;gap:16px;border-bottom:1px solid var(--border);margin-bottom:18px}
.cw-tabs a{display:flex;align-items:center;gap:7px;min-height:46px;padding:0 5px;border-bottom:3px solid transparent;font-size:14px;font-weight:600;color:var(--text-secondary);text-decoration:none}
.cw-tabs a[aria-current=page]{border-color:var(--primary);color:var(--info-ink)}
@media(max-width:380px){.cw-tabs{gap:6px}.cw-tabs a{font-size:13px}}
.cw-bank-record{display:flex;gap:8px;flex-wrap:wrap;align-items:center;border-top:1px solid #dbe5e9;margin-top:12px;padding-top:12px;font-size:12px}.cw-modal input{border:1px solid #cbd8df;border-radius:8px;padding:12px;font:inherit;width:100%;box-sizing:border-box}.cw-modal small{display:block;color:#62798a;margin:8px 0 18px}

.cw-page{max-width:1500px}.cw-heading{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:24px}.cw-heading h1{margin:0;font-size:26px;letter-spacing:-.6px}.cw-heading p,.cw-policy{color:var(--muted,#62798a);font-size:13px}.cw-heading p{margin:8px 0 0}.cw-metrics{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px}.cw-metrics article{display:grid;grid-template-columns:36px 1fr;align-items:center;gap:12px;padding:20px;border:1px solid var(--border,#dbe5e9);border-radius:14px;background:var(--surface);font-size:12px}.cw-symbol{display:grid;place-items:center;width:36px;height:36px;border-radius:11px}.green .cw-symbol{background:#e2f4eb;color:#08745b}.blue .cw-symbol{background:var(--info-bg);color:var(--info-ink)}.purple .cw-symbol{background:var(--purple-bg);color:var(--purple-ink)}.amber .cw-symbol{background:var(--warning-bg);color:var(--warning-ink)}.cw-metrics strong{grid-column:1/-1;font-size:25px;letter-spacing:-.5px}.cw-policy{display:flex;align-items:flex-start;gap:7px;line-height:1.6;margin:16px 0 24px}.cw-policy svg{flex-shrink:0;margin-top:3px}.cw-records{border:1px solid var(--border,#dbe5e9);border-radius:14px;background:var(--surface);overflow:hidden}.cw-records>header{display:flex;gap:16px;align-items:center;padding:20px;flex-wrap:wrap}.cw-records h2{font-size:16px;margin:0 0 5px}.cw-records small{font-size:12px;color:var(--muted,#62798a)}.cw-search{display:flex;align-items:center;gap:8px;flex:1;max-width:380px;min-width:180px;margin-inline-start:auto;border:1px solid var(--border,#dbe5e9);border-radius:8px;padding:0 12px}.cw-search input{border:0;min-width:0;width:100%;height:42px;background:transparent}.cw-sort{font-size:12px;display:flex;gap:8px;align-items:center}.cw-sort select{border:1px solid var(--border,#dbe5e9);border-radius:8px;min-height:42px;padding:0 8px;background:var(--surface);color:inherit}.cw-table-wrap{overflow:auto}table{width:100%;border-collapse:collapse;font-size:13px}th{background:var(--bg,#f5f8f9);color:var(--muted,#62798a);font-weight:500;text-align:left}th,td{padding:16px 20px;border-top:1px solid var(--border,#dbe5e9)}td small{display:block;margin-top:4px;overflow-wrap:anywhere}td:not(:first-child){white-space:nowrap}.cw-empty{text-align:center;padding:56px 20px;color:var(--muted,#62798a)}.cw-empty h3{font-size:16px;color:var(--text,#17303c)}.cw-records footer,.cw-modal footer{display:flex;align-items:center;justify-content:flex-end;gap:12px;padding:16px}.cw-error{color:#b32943;font-size:13px}.cw-backdrop{position:fixed;inset:0;z-index:2400;background:#0e21384d;display:flex;justify-content:flex-end;backdrop-filter:blur(3px)}.cw-drawer{width:600px;max-width:100%;height:100dvh;background:var(--surface);display:flex;flex-direction:column;color:var(--text,#17303c)}.cw-drawer>header{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;padding:24px;border-bottom:1px solid var(--border,#dbe5e9)}.cw-drawer h2{font-size:20px;margin:7px 0;overflow-wrap:anywhere}.cw-drawer header p,.cw-drawer header small{font-size:12px;margin:0;color:var(--muted,#62798a);overflow-wrap:anywhere}.cw-close{padding:10px;flex-shrink:0}.cw-body{overflow:auto;padding:24px}.cw-total{background:#e9f6f0;border:1px solid #cde7dc;border-radius:14px;padding:22px;display:grid;grid-template-columns:26px 1fr;gap:12px;color:#126f57;font-size:13px}.cw-total strong{grid-column:1/-1;font-size:32px;letter-spacing:-.6px}.cw-balances{font-size:13px;margin:22px 0 30px}.cw-balances>div{display:flex;justify-content:space-between;gap:12px;padding:9px 0}.cw-balances dd{margin:0;font-weight:650;white-space:nowrap}.cw-body h3{font-size:15px}.cw-entry{padding:18px;border:1px solid var(--border,#dbe5e9);border-radius:12px;margin-top:14px}.cw-entry-title{display:flex;align-items:flex-start;gap:10px;justify-content:space-between;margin-bottom:14px}.cw-entry h4{margin:0;font-size:14px;line-height:1.5;overflow-wrap:anywhere}.cw-entry p{font-size:12px;color:var(--muted,#62798a);line-height:1.5}.cw-state{padding:4px 7px;border-radius:6px;background:#edf2f5;font-size:11px;white-space:nowrap;text-transform:capitalize}.cw-state.available{background:#e4f4e8;color:#0a6742}.cw-state.on_hold{background:var(--warning-bg);color:var(--warning-ink)}.cw-entry-actions{display:flex;gap:16px;align-items:center;flex-wrap:wrap}.cw-entry a,.cw-review{color:#167b75;text-decoration:none;display:inline-flex;gap:4px;align-items:center;font-size:12px}.cw-review{border:0;background:none;cursor:pointer;min-height:40px;padding:0}.cw-uses{margin-top:12px;border-top:1px solid var(--border,#dbe5e9)}.cw-uses>div{display:flex;justify-content:space-between;gap:10px;padding:13px 0;font-size:12px}.cw-uses small{display:block;margin-top:4px;color:var(--muted,#62798a)}.cw-modal-backdrop{z-index:2500;align-items:center;justify-content:center;padding:16px}.cw-modal{width:440px;max-width:100%;background:var(--surface);color:var(--text,#17303c);padding:24px;border-radius:18px;box-shadow:0 24px 80px #0d203638}.cw-modal>svg{color:#167b75}.cw-modal h2{font-size:20px}.cw-modal p{font-size:13px;line-height:1.6;color:var(--muted,#62798a)}.cw-modal label{display:grid;gap:8px;font-size:13px}.cw-modal textarea{resize:vertical;width:100%;box-sizing:border-box;border:1px solid var(--border,#dbe5e9);border-radius:8px;padding:10px;font:inherit}.cw-modal footer{padding:20px 0 0}.sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0)}@media(max-width:1000px){.cw-metrics{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:700px){.cw-heading h1{font-size:22px}.cw-metrics{gap:9px}.cw-metrics article{padding:14px;grid-template-columns:1fr;gap:9px}.cw-symbol{width:30px;height:30px}.cw-metrics strong{font-size:20px}.cw-records>header{padding:16px}.cw-search{max-width:none;margin:0;flex-basis:100%}.cw-sort{width:100%;justify-content:space-between}.cw-sort select{flex:1}thead{display:none}tbody,tr,td{display:block}tr{padding:14px 16px;border-top:1px solid var(--border,#dbe5e9)}td{border:0;padding:6px 0;display:flex;justify-content:space-between;gap:10px}td:first-child{display:block;margin-bottom:6px}td:not(:first-child)::before{content:attr(data-label);color:var(--muted,#62798a)}td:last-child{justify-content:flex-end}td:last-child .btn{min-height:40px}.cw-drawer>header,.cw-body{padding:18px}.cw-entry-title{flex-wrap:wrap}.cw-entry{padding:14px}.cw-modal{padding:20px}.cw-policy{font-size:12px}}
.cw-metrics strong,.cw-amounts{font-variant-numeric:tabular-nums;overflow-wrap:anywhere}.cw-metrics article:has(strong+strong) strong{font-size:18px}.cw-metrics article{min-width:0}.cw-amounts{display:grid;gap:6px}.cw-sort-note{width:100%;text-align:end}.cw-table-wrap :is(td,th){padding:14px 12px}.cw-table-wrap td:first-child{min-width:135px;overflow-wrap:anywhere}.cw-accounting summary{font-size:13px;cursor:pointer;min-height:40px;padding:10px 0;color:var(--muted)}.cw-balances{margin:10px 0 16px}.cw-modal{max-height:90dvh;overflow:auto}.cw-entry .cw-host{color:var(--text);background:var(--bg);padding:10px;border-radius:8px}.cw-total,.cw-state.available,.green .cw-symbol{background:var(--positive-bg,#e9f6f0);color:var(--positive-ink,#126f57);border-color:var(--border)}.cw-sort select,.cw-modal :is(input,textarea){background:var(--surface);color:var(--text)}.cw-state{background:var(--bg);color:var(--text)}.cw-entry a,.cw-review{color:var(--primary-ink)}.cw-error,.cw-entry .cw-error{color:var(--danger-ink)}.cw-modal small{color:var(--muted)}
@media(max-width:700px){.cw-metrics article:has(strong+strong) strong{font-size:16px}.cw-table-wrap td{padding:6px 0}.cw-table-wrap td:first-child{min-width:0}.cw-amounts{text-align:end}.cw-sort-note{text-align:start}.cw-total strong{font-size:26px;overflow-wrap:anywhere}.cw-total{grid-template-columns:26px minmax(0,1fr)}}
</style>
