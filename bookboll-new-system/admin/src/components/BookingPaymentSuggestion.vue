<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import { Check, CheckCircle2, Link2, CalendarDays, Layers, Split, X, Clock, CircleAlert, LoaderCircle, ArrowLeft, ArrowRight } from 'lucide-vue-next'
import BookingPaymentActions from './BookingPaymentActions.vue'
import { apiFetch } from '../lib/api.js'
import { firstError } from '../lib/bookings.js'
import { fmt12 } from '../lib/slots.js'
const props=defineProps({bookingIds:{type:Array,required:true},initialLinks:{type:Array,default:()=>[]}})
const emit=defineEmits(['done'])
const rows=ref([]),selected=ref([]),mode=ref('combined'),loading=ref(true),busy=ref(false),error=ref(''),links=ref(props.initialLinks)
const stage=ref(props.initialLinks.length?'setup':'confirmed')
const title=computed(()=>stage.value==='confirmed'?(props.bookingIds.length===1?'Booking confirmed':'Bookings confirmed'):links.value.length?'Payment links':stage.value==='bookings'?'Select bookings':'Payment link details')
const totals=computed(()=>Object.entries(rows.value.reduce((all,b)=>{all[b.currency]=(all[b.currency]||0)+b.amount;return all},{})))
const dateLabel=value=>new Date(value+'T12:00:00').toLocaleDateString(undefined,{day:'numeric',month:'short',year:'numeric'})
const chosen=computed(()=>rows.value.filter(b=>selected.value.includes(b.id)))
const combinedAmount=ref(''),individualAmounts=ref({})
const factor=currency=>10**new Intl.NumberFormat('en',{style:'currency',currency}).resolvedOptions().maximumFractionDigits
watch(chosen,bookings=>{combinedAmount.value=bookings.reduce((s,b)=>s+b.amount,0)})
const allocations=computed(()=>{
  const bookings=[...chosen.value].sort((a,b)=>a.id-b.id)
  if(!bookings.length)return []
  if(mode.value==='separate')return bookings.map(b=>({...b,collect:Number(individualAmounts.value[b.id])||0}))
  const f=factor(bookings[0].currency),total=Math.round(Number(combinedAmount.value)*f),sum=bookings.reduce((s,b)=>s+Math.round(b.amount*f),0)
  const parts=bookings.map(b=>{const exact=total*(Math.round(b.amount*f)/sum);return {...b,minor:Math.floor(exact),fraction:exact-Math.floor(exact)}})
  let left=total-parts.reduce((s,b)=>s+b.minor,0)
  for(const b of [...parts].sort((a,b)=>b.fraction-a.fraction||a.id-b.id)){if(left--<=0)break;b.minor++}
  return parts.map(b=>({...b,collect:b.minor/f}))
})
const validAmounts=computed(()=>allocations.value.length>0&&allocations.value.every(b=>Number.isFinite(b.collect)&&b.collect>0&&b.collect*factor(b.currency)<=999999999))
const rates=computed(()=>[...new Set(chosen.value.map(b=>b.fee_rate))])
const feeLabel=computed(()=>rates.value.length===1?rates.value[0]+'% Bookboll fee + payment gateway fees':'Booking-specific Bookboll fee + payment gateway fees')

const money=(amount,currency)=>new Intl.NumberFormat(undefined,{style:'currency',currency}).format(amount)
async function load() {
  loading.value=true;error.value=''
  const r=await apiFetch('/admin/bookings/shared-payment-link/options',{method:'POST',body:{booking_ids:props.bookingIds}})
  if(r.success){rows.value=r.data.bookings;selected.value=rows.value.filter(b=>b.available&&b.amount>0).map(b=>b.id);individualAmounts.value=Object.fromEntries(rows.value.map(b=>[b.id,b.amount]))}
  else error.value=firstError(r,'Could not load payment options. Your bookings are saved.')
  loading.value=false
}
onMounted(load)
function done(){if(!busy.value) emit('done')}
async function generate() {
  if(busy.value||!validAmounts.value)return
  busy.value=true;error.value='';links.value=[]
  const groups=mode.value==='combined'?[selected.value]:selected.value.map(id=>[id])
  for(const ids of groups) {
    const r=await apiFetch('/admin/bookings/shared-payment-link',{method:'POST',body:{booking_ids:ids,amount:mode.value==='combined'?Number(combinedAmount.value):Number(individualAmounts.value[ids[0]]),expected_amounts:Object.fromEntries(chosen.value.filter(b=>ids.includes(b.id)).map(b=>[b.id,b.amount]))}})
    if(!r.success){error.value=firstError(r,'Could not prepare this link. Your bookings remain confirmed.');break}
    links.value.push(r.data)
  }
  busy.value=false
}
</script>
<template>
  <Teleport to="body"><div class="bps-backdrop" @click.self="done"><section class="bps" role="dialog" aria-modal="true" aria-labelledby="bps-title" v-dialog="done">
    <header><div :class="stage==='confirmed'?'bps-success':'bps-link-icon'"><CheckCircle2 v-if="stage==='confirmed'" :size="26"/><Link2 v-else :size="24"/></div><div><h2 id="bps-title">{{title}}</h2><p>{{stage==='confirmed'?'Your times are reserved.':'Let your customer pay before arrival.'}}</p></div><button class="bps-icon-button" :disabled="busy" @click="done" aria-label="Close payment link suggestion"><X :size="20"/></button></header>
    <div class="bps-body">
      <p v-if="loading" class="bps-loading" role="status"><LoaderCircle :size="20"/>Loading booking details…</p>
      <template v-else-if="stage==='confirmed'">
        <div class="bps-pending"><Clock :size="20"/><div><strong>Payment pending</strong><span>Due on arrival</span></div><div class="bps-due"><b v-for="[currency,amount] in totals" :key="currency">{{money(amount,currency)}}</b></div><button class="bps-primary bps-pending-action" :disabled="!rows.some(b=>b.available&&b.amount>0)" @click="stage='bookings'"><Link2 :size="18"/>Create online payment link</button></div>
        <div class="bps-confirmed-list"><article v-for="b in rows" :key="b.id"><CalendarDays :size="18"/><div><strong>{{b.listing}}</strong><span>{{dateLabel(b.date)}} · {{fmt12(b.start_time)}}–{{fmt12(b.end_time)}}</span><small>{{b.reference}}</small></div></article></div>
      </template>
      <template v-else-if="stage==='bookings'">
        <h3>{{rows.length>1?'Choose bookings to include':'Share a payment link'}}</h3>
        <div class="bps-bookings"><label v-for="b in rows" :key="b.id" :class="{'bps-unavailable':!b.available}"><input v-model="selected" type="checkbox" :value="b.id" :disabled="busy||!b.available||b.amount<=0" :aria-label="'Include '+b.reference"/><span class="bps-check"><Check :size="15"/></span><span class="bps-booking-info"><strong>{{b.listing}}</strong><span><CalendarDays :size="14"/>{{b.date}} · {{fmt12(b.start_time)}}–{{fmt12(b.end_time)}}</span><small>{{b.reference}}{{!b.available?' · Online payment unavailable':''}}</small></span><b>{{money(b.amount,b.currency)}}</b></label></div>
      </template>
      <template v-else-if="!links.length">
        <div class="bps-selection-summary"><CalendarDays :size="20"/><div><strong>{{chosen.length}} booking{{chosen.length===1?'':'s'}} selected</strong><span>Choose how to collect payment</span></div><button @click="stage='bookings'">Change</button></div>
        <fieldset v-if="rows.length>1" class="bps-mode"><legend>Payment links</legend><button type="button" :disabled="busy" :aria-pressed="mode==='combined'" @click="mode='combined'"><Layers :size="20"/><strong>One combined link</strong><small>One payment for your selection</small></button><button type="button" :disabled="busy" :aria-pressed="mode==='separate'" @click="mode='separate'"><Split :size="20"/><strong>Separate links</strong><small>One link for each booking</small></button></fieldset>
        <section v-if="chosen.length" class="bps-amounts">
          <label v-if="mode==='combined'" for="bps-total">Amount to collect ({{chosen[0].currency}})<input id="bps-total" v-model="combinedAmount" type="number" min="0" step="any" inputmode="decimal" :disabled="busy"/></label>
          <p v-if="mode==='combined'&&chosen.length>1">Split across bookings by their outstanding amounts.</p>
          <div class="bps-allocation-list" tabindex="0" role="region" aria-label="Booking payment amounts"><article v-for="b in allocations" :key="b.id"><div class="bps-allocation-title"><span><strong>{{b.listing}}</strong><small>{{dateLabel(b.date)}} · {{fmt12(b.start_time)}}–{{fmt12(b.end_time)}}</small><small>{{b.reference}}</small></span><b v-if="mode==='combined'">{{money(b.collect,b.currency)}}</b></div><label v-if="mode==='separate'" :for="'bps-amount-'+b.id">Amount to collect ({{b.currency}})<input :id="'bps-amount-'+b.id" v-model="individualAmounts[b.id]" type="number" min="0" step="any" inputmode="decimal" :disabled="busy"/></label><small v-if="b.collect<b.amount" class="bps-remaining">Remaining on arrival <b>{{money(b.amount-b.collect,b.currency)}}</b></small><small v-else-if="b.collect>b.amount" class="bps-increase">New booking total after payment <b>{{money(b.booking_total+b.collect-b.amount,b.currency)}}</b></small></article></div>
        </section>
        <div v-if="chosen.length" class="bps-fees"><span class="bps-fee-tag"><Link2 :size="14"/>{{feeLabel}}</span><small>Charged only when the customer pays online.</small></div>
      </template>
      <template v-else>
        <h3>{{links.length===1?'Your link is ready':'Your links are ready'}}</h3>
        <p class="bps-helper">Share a payment request or copy just the link.</p>
        <article v-for="link in links" :key="link.id" class="bps-link-card">
          <div class="bps-link-title">
            <strong>{{money(link.total_amount,link.currency)}}</strong>
            <span>{{link.booking_ids.length}} booking{{link.booking_ids.length===1?'':'s'}}</span>
          </div>
          <small>{{(link.booking_references || rows.filter(b=>link.booking_ids.includes(b.id)).map(b=>b.reference)).join(' · ')}}</small>
          <BookingPaymentActions :payment="link" />
          <span class="bps-fee-tag">{{link.fee_rates.join('% / ')}}% Bookboll fee + payment gateway fees</span>
          <p v-if="link.requires_account" class="bps-helper">Walk-in customers sign in or sign up before paying.</p>
        </article>
      </template>
      <p v-if="error" class="bps-error" role="alert"><CircleAlert :size="18"/><span>{{error}}</span><button v-if="!rows.length" @click="load">Retry</button><button v-else-if="stage==='setup'" :disabled="busy" @click="generate">Retry links</button></p>
    </div>
    <footer>
      <template v-if="stage==='confirmed'"><button class="bps-secondary bps-done" @click="done">Done</button></template>
      <template v-else-if="stage==='bookings'"><button class="bps-secondary" @click="stage='confirmed'"><ArrowLeft :size="16"/>Back</button><button class="bps-primary" :disabled="!chosen.length" @click="stage='setup'">Continue<ArrowRight :size="18"/></button></template>
      <template v-else><button class="bps-secondary" :disabled="busy" @click="links.length?done():stage='bookings'"><ArrowLeft v-if="!links.length" :size="16"/>{{links.length?'Done':'Back'}}</button><button v-if="!links.length" class="bps-primary" :disabled="busy||loading||!validAmounts" @click="generate"><LoaderCircle v-if="busy" :size="18"/><Link2 v-else :size="18"/>{{busy?'Preparing…':mode==='separate'&&chosen.length>1?'Create '+chosen.length+' links':'Create payment link'}}</button></template>
    </footer>
  </section></div></Teleport>
</template>
<style scoped>
.bps-amounts{margin-top:22px}.bps-amounts label{display:block;font-size:13px;font-weight:600}.bps-amounts input{display:block;width:100%;margin-top:8px;padding:12px;border:1px solid #9fb9da;border-radius:8px;background:var(--surface,#fff);color:inherit;font-size:20px}.bps-amounts>p{font-size:12px;color:var(--text-muted,#65798a);line-height:1.5}.bps-amounts article{padding:12px 0;border-bottom:1px solid var(--border,#dbe4ec)}.bps-allocation-title,.bps-amounts small{display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;font-size:12px}.bps-allocation-title{margin-bottom:8px}.bps-amounts small{margin-top:8px;color:var(--text-muted,#65798a)}.bps-amounts .bps-increase{color:#855007}
.bps-link-icon{display:grid;place-items:center;width:48px;height:48px;border-radius:50%;background:#edf4ff;color:#2463eb;flex:none}.bps-pending{display:grid;grid-template-columns:20px minmax(0,1fr) auto;align-items:center;gap:20px 12px;padding:22px;border:1px solid #ecd79d;background:#fff8e8;color:#805008;border-radius:10px;margin-bottom:18px}.bps-pending>svg{flex:none}.bps-pending strong{display:block;font-size:14px}.bps-pending span{display:block;font-size:12px;margin-top:4px}.bps-due{margin-left:auto;display:grid;gap:4px;font-variant-numeric:tabular-nums;font-size:16px;text-align:right;white-space:nowrap}.bps-confirmed-list{max-height:300px;overflow:auto}.bps-confirmed-list article{display:flex;align-items:flex-start;gap:12px;padding:16px 0;border-bottom:1px solid var(--border,#dbe4ec)}.bps-confirmed-list article:last-child{border:0;padding-bottom:0}.bps-confirmed-list article>svg{flex:none;color:var(--text-muted,#65798a);margin-top:2px}.bps-confirmed-list article>div{display:grid;gap:6px;min-width:0}.bps-confirmed-list strong{font-size:14px;line-height:1.45}.bps-confirmed-list span{font-size:13px;color:var(--text-muted,#65798a);line-height:1.5}.bps-confirmed-list small{font-size:11px;color:var(--text-muted,#65798a);overflow-wrap:anywhere}.bps footer .bps-secondary{display:flex;align-items:center;justify-content:center;gap:6px}@media(max-width:380px){.bps-pending{padding:18px;grid-template-columns:20px minmax(0,1fr)}.bps-due{grid-column:2;margin-left:0;text-align:left}.bps footer button{font-size:13px;padding:10px 12px}.bps-link-icon{width:38px;height:38px}}
.bps-backdrop{position:fixed;inset:0;z-index:1400;background:#14243670;display:grid;place-items:center;padding:20px}.bps{width:min(100%,640px);max-height:calc(100dvh - 40px);display:flex;flex-direction:column;overflow:hidden;background:var(--surface,#fff);color:var(--text,#172b33);border-radius:20px;box-shadow:0 20px 70px #10223d33}.bps *{box-sizing:border-box}.bps header{display:flex;gap:14px;align-items:center;padding:24px;border-bottom:1px solid var(--border,#dbe4ec);flex:none}.bps-success{display:grid;place-items:center;width:48px;height:48px;border-radius:50%;background:#e3f8ef;color:#0b856b;flex:none}.bps h2{font-size:21px;margin:0 0 5px}.bps header p{font-size:13px;color:var(--text-muted,#65798a);margin:0}.bps-icon-button{margin-left:auto;min-width:40px;min-height:40px;border:0;background:transparent;color:inherit;cursor:pointer}.bps-body{min-height:0;overflow:auto;overscroll-behavior:contain;padding:20px 24px}.bps-status{display:flex;gap:10px;align-items:center;background:var(--bg,#f4f7fa);padding:12px;border-radius:8px;margin:0 0 24px;font-size:13px}.bps-status svg{color:#57718a;flex:none}.bps h3{font-size:16px;margin:0 0 14px}.bps-bookings{max-height:260px;overflow:auto;border:1px solid var(--border,#dbe4ec);border-radius:12px}.bps-bookings label{display:flex;align-items:center;gap:10px;padding:14px;border-bottom:1px solid var(--border,#dbe4ec);cursor:pointer}.bps-bookings label:last-child{border:0}.bps-bookings input{position:absolute;opacity:0;width:20px;height:20px}.bps-check{display:grid;place-items:center;width:20px;height:20px;border:1px solid #a5b7c8;border-radius:5px;flex:none;color:transparent}.bps input:checked+.bps-check{color:white;background:#2463eb;border-color:#2463eb}.bps input:focus-visible+.bps-check{outline:3px solid #afc8ff;outline-offset:2px}.bps-booking-info{display:grid;gap:6px;flex:1;min-width:0}.bps-booking-info strong{font-size:13px}.bps-booking-info span{font-size:12px;color:var(--text-muted,#65798a);display:flex;align-items:center;gap:5px;flex-wrap:wrap}.bps-booking-info small{font-size:10px;color:var(--text-muted,#65798a)}.bps-bookings label>b{font-size:13px;white-space:nowrap;font-variant-numeric:tabular-nums}.bps-unavailable{opacity:.6}.bps-mode{display:grid;grid-template-columns:1fr 1fr;gap:10px;border:0;margin:24px 0 0;padding:0}.bps-mode legend{font-size:14px;font-weight:600;margin-bottom:12px}.bps-mode button{display:grid;gap:7px;text-align:left;padding:14px;border:1px solid var(--border,#dbe4ec);background:var(--surface,#fff);color:inherit;border-radius:10px;cursor:pointer}.bps-mode button[aria-pressed=true]{border-color:#2463eb;background:var(--info-bg,#eff5ff);box-shadow:0 0 0 1px #2463eb}.bps-mode svg{color:#2463eb}.bps-mode strong{font-size:13px}.bps-mode small,.bps-fees small{font-size:12px;line-height:1.5;color:var(--text-muted,#65798a)}.bps-fees{display:grid;gap:8px;margin:20px 0 0}.bps-fee-tag{display:inline-flex;gap:6px;align-items:center;width:fit-content;padding:6px 9px;border-radius:6px;background:#fff0cc;color:#855007;font-size:11px;font-weight:600;line-height:1.5}.bps footer{display:flex;gap:12px;padding:16px 24px;border-top:1px solid var(--border,#dbe4ec);flex:none}.bps footer button{min-height:46px;padding:12px 16px;border-radius:9px;font-weight:600;font-size:14px;cursor:pointer}.bps-primary{display:flex;align-items:center;justify-content:center;gap:8px;flex:1;border:0;background:#2463eb;color:white}.bps-secondary{border:1px solid var(--border,#dbe4ec);background:var(--surface,#fff);color:inherit}.bps button:disabled{opacity:.55;cursor:default}.bps button:focus-visible,.bps a:focus-visible{outline:3px solid #afc8ff;outline-offset:2px}.bps-link-card{padding:18px;border:1px solid var(--border,#dbe4ec);border-radius:12px;margin-top:12px;min-width:0}.bps-link-title{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:8px}.bps-link-title strong{font-size:22px}.bps-link-title span,.bps-link-card>small{font-size:12px;color:var(--text-muted,#65798a);overflow-wrap:anywhere}.bps-helper{font-size:12px;color:var(--text-muted,#65798a);line-height:1.6;margin:0 0 14px}.bps-link-card .bps-helper{margin:12px 0 0}.bps-error{display:flex;gap:8px;padding:12px;background:#fff0ee;color:#b42318;border-radius:8px;font-size:13px;line-height:1.5}.bps-error svg{flex:none}.bps-loading{display:flex;gap:10px;font-size:14px;align-items:center}@media(max-width:480px){.bps-backdrop{padding:10px}.bps{max-height:calc(100dvh - 20px);border-radius:16px}.bps header{padding:18px 14px;gap:10px}.bps h2{font-size:18px}.bps-success{width:38px;height:38px}.bps-body{padding:18px 14px}.bps footer{padding:12px 14px;padding-bottom:max(12px,env(safe-area-inset-bottom))}.bps-bookings label{padding:12px;flex-wrap:wrap}.bps-bookings label>b{margin-left:30px}.bps-mode button{padding:12px}.bps-link-card{padding:14px}}
.bps-pending-action{grid-column:1/-1;width:100%;min-height:48px;padding:12px 16px;border-radius:9px;font-size:14px;font-weight:600;line-height:1.4;cursor:pointer}.bps-pending-action svg{flex:none}.bps footer .bps-done{margin-left:auto;min-width:96px}
.bps-selection-summary{display:flex;align-items:center;gap:12px;background:var(--bg,#f4f7fa);padding:16px;border-radius:12px;margin-bottom:24px}.bps-selection-summary>svg{color:#2463eb;flex:none}.bps-selection-summary strong{display:block;font-size:14px}.bps-selection-summary span{display:block;font-size:12px;color:var(--text-muted,#65798a);margin-top:5px}.bps-selection-summary button{margin-left:auto;border:0;background:transparent;color:#2463eb;font-weight:600;cursor:pointer;padding:8px}.bps-allocation-title>span{flex:1;min-width:0}.bps-allocation-title>span>strong{font-size:13px;line-height:1.5}.bps-allocation-title>span>small{display:block;font-size:11px;margin-top:4px}.bps-amounts{padding:18px;border:1px solid var(--border,#dbe4ec);border-radius:12px;background:var(--surface,#fff)}.bps-amounts>label{font-size:14px}.bps-amounts>label input{font-size:28px;font-weight:600;padding:16px;background:var(--bg,#f7f9fc)}.bps-amounts article:last-child{border-bottom:0;padding-bottom:0}.bps-mode{margin-top:0}.bps-mode button{padding:18px}.bps-bookings{max-height:440px}.bps-allocation-title{align-items:flex-start}.bps-allocation-title>b{white-space:nowrap;padding-top:3px}@media(max-width:480px){.bps-amounts{padding:14px}.bps-mode button{padding:14px}.bps-selection-summary{padding:12px;gap:8px}}
.bps-allocation-list{max-height:min(340px,38dvh);overflow-y:auto;overscroll-behavior:contain;scrollbar-gutter:stable;padding-right:6px;margin-top:12px}.bps-allocation-list:focus-visible{outline:2px solid #2463eb;outline-offset:3px;border-radius:6px}.bps-amounts .bps-remaining,.bps-amounts .bps-increase{padding:10px 12px;border-radius:7px;line-height:1.45;gap:6px 12px}.bps-amounts .bps-remaining{background:#fff4cf;color:#805008}.bps-amounts .bps-increase{background:#eaf2ff;color:#1957b7}.bps-amounts .bps-remaining b,.bps-amounts .bps-increase b{white-space:nowrap}@media(max-width:480px){.bps-allocation-list{max-height:32dvh}}
</style>
