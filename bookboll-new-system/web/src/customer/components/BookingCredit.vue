<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Wallet, RefreshCw, ShieldCheck, Clock3 } from 'lucide-vue-next'
import { apiFetch } from '../../lib/api.js'
import { customer, isCustomer } from '../../lib/customerSession.js'
const props=defineProps({currency:String,dueNow:{type:Number,default:0},checkout:Boolean,modelValue:Boolean,purpose:{type:String,default:'booking'}})
const emit=defineEmits(['update:modelValue','amount','quote'])
const balances=ref([]),entries=ref([]),quote=ref(null),loading=ref(false),quoting=ref(false),error=ref('')
let version=0,timer,expiry
const money=(n,c='AUD')=>{const f=new Intl.NumberFormat(undefined,{style:'currency',currency:c,currencyDisplay:'code'});return f.format(Number(n||0)/10**f.resolvedOptions().maximumFractionDigits)}
const balance=computed(()=>balances.value.find(b=>b.currency===props.currency)||{})
const available=computed(()=>Number(balance.value?.available_minor||0))
function reset(){quote.value=null;emit('update:modelValue',false);emit('amount',0);emit('quote',null);clearTimeout(expiry)}
async function load(){reset();error.value='';if(!isCustomer.value)return;loading.value=true;try{const r=await apiFetch('/customer/booking-credits');if(!r.success)throw Error(r.message);balances.value=r.data?.balances||[];entries.value=r.data?.entries||[];await getQuote()}catch(e){error.value=e.message||'Credit could not be loaded.'}finally{loading.value=false}}
async function getQuote(){const current=++version;reset();if(!props.checkout||!available.value||props.dueNow<=0)return;quoting.value=true;error.value='';try{const r=await apiFetch('/customer/booking-credits/quote',{method:'POST',body:{currency:props.currency,due:props.dueNow}});if(current!==version)return;if(!r.success)throw Error(r.message);quote.value=r.data;expiry=setTimeout(()=>{reset();error.value='Your credit reservation quote expired. Refresh it before using credit.'},Math.max(0,new Date(r.data.expires_at).getTime()-Date.now()))}catch(e){if(current===version)error.value=e.message||'A credit quote is unavailable.'}finally{if(current===version)quoting.value=false}}
function select(value){emit('update:modelValue',value);emit('amount',value?Number(quote.value?.native_amount||0):0);emit('quote',value?quote.value?.id:null)}
watch(()=>customer.value?.id,load,{immediate:true})
watch(()=>[props.currency,props.dueNow],()=>{version++;reset();clearTimeout(timer);timer=setTimeout(getQuote,250)})
onBeforeUnmount(()=>{version++;clearTimeout(timer);clearTimeout(expiry)})
</script>
<template>
  <section v-if="isCustomer && (!checkout || balances.length > 0 || error)" class="booking-credit" aria-label="Bookboll credit">
    <div class="bc-heading"><span class="bc-icon"><Wallet :size="20" /></span><div><h3>Bookboll credit</h3><span>Your available balance</span></div><strong v-if="checkout">{{ money(available,currency) }}</strong></div>
    <p v-if="loading || quoting" role="status">{{ quoting ? 'Checking available credit…' : 'Loading credit…' }}</p>
    <p v-if="error" role="status">{{ error }} <button type="button" class="bc-retry" @click="checkout ? getQuote() : load()"><RefreshCw :size="14" /> Refresh</button></p>
    <p v-if="checkout && !available && balances.length">No available {{currency}} credit. Your other currency balances stay in your wallet.</p>
    <template v-if="checkout && quote?.aud_minor > 0">
      <label class="bc-use"><input type="checkbox" :checked="modelValue" @change="select($event.target.checked)" /><span>Use {{ money(quote.native_minor,currency) }} credit<strong>Pay {{ currency }} {{ Number(quote.native_amount).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:3}) }} of this {{ purpose }}</strong></span></label>
      <p>Credit and payment must use the same currency. Your quote is valid for 15 minutes.</p>
      <p><ShieldCheck :size="13" /> Eligible refunds return the credit used to your wallet.</p>
    </template>
    <template v-if="!checkout">
      <div v-if="!balances.length" class="bc-balance"><strong>No credit yet</strong><span>Your refunds and event earnings will appear here.</span></div>
      <div v-for="item in balances" :key="item.currency" class="bc-currency">
        <div class="bc-balance"><strong>{{ money(item.available_minor,item.currency) }}</strong><span>Available for {{item.currency}} payments</span></div>
        <div class="bc-pending"><span v-if="item.pending_minor">Under process <b>{{money(item.pending_minor,item.currency)}}</b></span><span v-if="item.reserved_minor">In checkout <b>{{money(item.reserved_minor,item.currency)}}</b></span><span v-if="item.refund_pending_minor">Refund awaiting funding <b>{{money(item.refund_pending_minor,item.currency)}}</b></span><span v-if="item.debt_minor">Balance to recover <b>{{money(item.debt_minor,item.currency)}}</b></span></div>
      </div>
      <p>Your share of online event payments becomes Bookboll credit after the event ends and the funds clear. Money collected on arrival stays with you. Refunds and earnings keep their original currency. Use each balance on bookings, events and memberships in that currency. Event earnings cannot be withdrawn. Loyalty points stay separate.</p>
      <div class="bc-bank-help"><div><strong>Prefer a bank refund?</strong><p>For unused refund credit, message our team with your payment reference.</p></div><a href="https://ig.me/m/bookboll.qa" target="_blank" rel="noopener noreferrer">Contact us ↗</a></div>
      <details v-if="entries.length"><summary>Credit activity</summary><article v-for="entry in entries" :key="entry.id"><div><strong>{{ entry.title }}</strong><small>{{ entry.settlement_pending ? 'Awaiting backing funds' : (entry.state === 'pending' ? 'Under process' : entry.state.replaceAll('_',' ')) }}</small><small v-if="entry.state === 'pending'"><Clock3 :size="12" /> {{ entry.banked ? 'Available after the event ends' : 'Waiting for cleared funds' }}</small></div><b>{{ money(entry.remaining_minor,entry.currency) }}</b><small v-for="r in entry.bank_refunds" :key="r.id">Bank refund · {{money(r.amount_minor,r.currency)}} · {{r.status==='failed'||r.status==='canceled'?'Credit restored':r.status}}</small></article></details>
    </template>
  </section>
</template>
<style scoped>
.bc-bank-help{margin-top:18px;padding:16px;background:var(--panel,#fff);border:1px solid #bedfd4;border-radius:12px;display:flex;align-items:center;gap:16px;flex-wrap:wrap}.bc-bank-help strong{font-size:14px}.bc-bank-help p{margin-top:4px}.bc-bank-help a{background:#0f766e;color:white;border-radius:8px;padding:11px 16px;text-decoration:none;font-size:13px;font-weight:650;white-space:nowrap}

.booking-credit{padding:20px;margin:18px 0;border:1px solid var(--success-border,#a7d8cb);border-radius:16px;background:var(--success-bg,#edf8f3);color:var(--text)}.bc-heading{display:flex;align-items:center;gap:10px}.bc-icon{display:grid;place-items:center;width:40px;height:40px;border-radius:12px;background:#d3efe5;color:#076955;flex-shrink:0}.bc-heading h3{font-size:16px;margin:0}.bc-heading span:not(.bc-icon){font-size:12px;color:var(--text-muted)}.bc-heading>strong{margin-inline-start:auto;font-size:14px}.booking-credit p{font-size:12px;line-height:1.6;color:var(--text-muted);margin:12px 0 0}.booking-credit p svg{vertical-align:middle}.bc-balance{display:grid;gap:4px;margin:18px 0}.bc-balance strong{font-size:30px;letter-spacing:-.7px;color:var(--success-ink,#08664e)}.bc-balance span{font-size:12px}.bc-pending{display:grid;gap:8px;font-size:12px}.bc-pending span{display:flex;justify-content:space-between;gap:10px}.bc-use{display:flex;gap:12px;align-items:flex-start;cursor:pointer;margin-top:16px;font-size:14px;line-height:1.6}.bc-use strong{display:block;font-size:12px;font-weight:500}.bc-use input{width:20px;height:20px;flex-shrink:0;margin:3px 0;accent-color:var(--brand)}.bc-retry{display:inline-flex;gap:5px;align-items:center;min-height:36px;color:var(--brand-ink);background:none;border:0;cursor:pointer}.booking-credit details{margin-top:16px;border-top:1px solid #c9e3db;padding-top:12px;font-size:12px}.booking-credit summary{cursor:pointer;min-height:30px}.booking-credit article{display:flex;justify-content:space-between;gap:15px;padding:12px 0;border-bottom:1px solid #c9e3db}.booking-credit article div{min-width:0}.booking-credit article strong{overflow-wrap:anywhere}.booking-credit small{display:block;margin-top:4px;color:var(--text-muted)}.booking-credit article>b{white-space:nowrap}@media(max-width:400px){.booking-credit{padding:15px}.bc-heading{flex-wrap:wrap}.bc-heading>strong{font-size:12px}}
</style>

