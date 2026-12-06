<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Wallet, RefreshCw, ShieldCheck, Clock3 } from 'lucide-vue-next'
import { apiFetch } from '../../lib/api.js'
import { customer, isCustomer } from '../../lib/customerSession.js'
const props=defineProps({currency:String,dueNow:{type:Number,default:0},checkout:Boolean,modelValue:Boolean})
const emit=defineEmits(['update:modelValue','amount','quote'])
const balance=ref(null),entries=ref([]),quote=ref(null),loading=ref(false),quoting=ref(false),error=ref('')
let version=0,timer,expiry
const money=(n,c='AUD')=>new Intl.NumberFormat(undefined,{style:'currency',currency:c,currencyDisplay:'code'}).format(Number(n||0)/100)
const available=computed(()=>Number(balance.value?.available_minor||0))
function reset(){quote.value=null;emit('update:modelValue',false);emit('amount',0);emit('quote',null);clearTimeout(expiry)}
async function load(){reset();error.value='';if(!isCustomer.value)return;loading.value=true;try{const r=await apiFetch('/customer/booking-credits');if(!r.success)throw Error(r.message);balance.value=r.data?.balances?.[0];entries.value=r.data?.entries||[];await getQuote()}catch(e){error.value=e.message||'Credit could not be loaded.'}finally{loading.value=false}}
async function getQuote(){const current=++version;reset();if(!props.checkout||!available.value||props.dueNow<=0)return;quoting.value=true;error.value='';try{const r=await apiFetch('/customer/booking-credits/quote',{method:'POST',body:{currency:props.currency,due:props.dueNow}});if(current!==version)return;if(!r.success)throw Error(r.message);quote.value=r.data;expiry=setTimeout(()=>{reset();error.value='Your conversion quote expired. Refresh it before using credit.'},Math.max(0,new Date(r.data.expires_at).getTime()-Date.now()))}catch(e){if(current===version)error.value=e.message||'A credit quote is unavailable.'}finally{if(current===version)quoting.value=false}}
function select(value){emit('update:modelValue',value);emit('amount',value?Number(quote.value?.native_amount||0):0);emit('quote',value?quote.value?.id:null)}
watch(()=>customer.value?.id,load,{immediate:true})
watch(()=>[props.currency,props.dueNow],()=>{version++;reset();clearTimeout(timer);timer=setTimeout(getQuote,250)})
onBeforeUnmount(()=>{version++;clearTimeout(timer);clearTimeout(expiry)})
</script>
<template>
  <section v-if="isCustomer && (!checkout || available > 0 || error)" class="booking-credit" aria-label="Bookboll booking credit">
    <div class="bc-heading"><span class="bc-icon"><Wallet :size="20" /></span><div><h3>Booking credit</h3><span>For your next game</span></div><strong v-if="checkout">{{ money(available) }}</strong></div>
    <p v-if="loading || quoting" role="status">{{ quoting ? 'Getting your conversion quote…' : 'Loading credit…' }}</p>
    <p v-if="error" role="status">{{ error }} <button type="button" class="bc-retry" @click="checkout ? getQuote() : load()"><RefreshCw :size="14" /> Refresh</button></p>
    <template v-if="checkout && quote?.aud_minor > 0">
      <label class="bc-use"><input type="checkbox" :checked="modelValue" @change="select($event.target.checked)" /><span>Use {{ money(quote.aud_minor) }} credit<strong>Pay {{ currency }} {{ Number(quote.native_amount).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:3}) }} of this booking</strong></span></label>
      <p v-if="currency !== 'AUD'">This quote fixes the AUD debit for 15 minutes. It uses a recent settled payment as a reference, not a new Stripe conversion.</p>
      <p><ShieldCheck :size="13" /> Refundable cancellations return the exact AUD credit used. No cash withdrawal.</p>
    </template>
    <template v-if="!checkout">
      <div class="bc-balance"><strong>{{ money(available) }}</strong><span>Available for bookings</span></div>
      <div class="bc-pending"><span v-if="balance?.pending_minor">Pending <b>{{ money(balance.pending_minor) }}</b></span><span v-if="balance?.reserved_minor">In checkout <b>{{ money(balance.reserved_minor) }}</b></span><span v-if="balance?.refund_pending_minor">Refund awaiting funding <b>{{ money(balance.refund_pending_minor) }}</b></span><span v-if="balance?.debt_minor">Balance to recover <b>{{ money(balance.debt_minor) }}</b></span></div>
      <p>Your 80% share of full online event payments becomes available after the event ends and the funds clear. Arrival payments do not earn credit. Your balance stays in AUD and cannot be withdrawn. Loyalty points stay separate.</p>
      <details v-if="entries.length"><summary>Credit activity</summary><article v-for="entry in entries" :key="entry.id"><div><strong>{{ entry.title }}</strong><small>{{ entry.settlement_pending ? 'Waiting for AUD settlement amount' : entry.state.replaceAll('_',' ') }}</small><small v-if="entry.state === 'pending'"><Clock3 :size="12" /> {{ entry.banked ? 'Available after the event ends' : 'Waiting for cleared funds' }}</small></div><b>{{ entry.settlement_pending ? 'Pending' : money(entry.remaining_minor) }}</b></article></details>
    </template>
  </section>
</template>
<style scoped>
.booking-credit{padding:20px;margin:18px 0;border:1px solid var(--success-border,#a7d8cb);border-radius:16px;background:var(--success-bg,#edf8f3);color:var(--text)}.bc-heading{display:flex;align-items:center;gap:10px}.bc-icon{display:grid;place-items:center;width:40px;height:40px;border-radius:12px;background:#d3efe5;color:#076955;flex-shrink:0}.bc-heading h3{font-size:16px;margin:0}.bc-heading span:not(.bc-icon){font-size:12px;color:var(--text-muted)}.bc-heading>strong{margin-inline-start:auto;font-size:14px}.booking-credit p{font-size:12px;line-height:1.6;color:var(--text-muted);margin:12px 0 0}.booking-credit p svg{vertical-align:middle}.bc-balance{display:grid;gap:4px;margin:18px 0}.bc-balance strong{font-size:30px;letter-spacing:-.7px;color:var(--success-ink,#08664e)}.bc-balance span{font-size:12px}.bc-pending{display:grid;gap:8px;font-size:12px}.bc-pending span{display:flex;justify-content:space-between;gap:10px}.bc-use{display:flex;gap:12px;align-items:flex-start;cursor:pointer;margin-top:16px;font-size:14px;line-height:1.6}.bc-use strong{display:block;font-size:12px;font-weight:500}.bc-use input{width:20px;height:20px;flex-shrink:0;margin:3px 0;accent-color:var(--brand)}.bc-retry{display:inline-flex;gap:5px;align-items:center;min-height:36px;color:var(--brand-ink);background:none;border:0;cursor:pointer}.booking-credit details{margin-top:16px;border-top:1px solid #c9e3db;padding-top:12px;font-size:12px}.booking-credit summary{cursor:pointer;min-height:30px}.booking-credit article{display:flex;justify-content:space-between;gap:15px;padding:12px 0;border-bottom:1px solid #c9e3db}.booking-credit article div{min-width:0}.booking-credit article strong{overflow-wrap:anywhere}.booking-credit small{display:block;margin-top:4px;color:var(--text-muted)}.booking-credit article>b{white-space:nowrap}@media(max-width:400px){.booking-credit{padding:15px}.bc-heading{flex-wrap:wrap}.bc-heading>strong{font-size:12px}}
</style>

