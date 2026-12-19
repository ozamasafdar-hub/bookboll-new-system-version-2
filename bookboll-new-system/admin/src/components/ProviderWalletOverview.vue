<script setup>
import {computed,ref,watch} from 'vue'
import {Wallet, CalendarClock, ChevronDown, ArrowUpRight, Clock3, Landmark, CircleCheck, HandCoins, FileText} from 'lucide-vue-next'
import {walletMoney as money} from '../lib/walletDirectory.js'
import WalletDrawer from './WalletDrawer.vue'

const props=defineProps({wallet:Object,balances:Object,overview:Object,bank:Object,reviewable:Boolean,needsAttention:Boolean})
const emit=defineEmits(['processing','payouts','entry','report','available','review'])
const panel=ref('')
const recoveryFilter=ref('all')
const debts=computed(()=>props.overview?.debts||[])
const openCount=computed(()=>debts.value.filter(d=>d.remaining>0).length)
const recoveryRows=computed(()=>debts.value.filter(d=>recoveryFilter.value==='all'||(recoveryFilter.value==='open')===(d.remaining>0)))
const preference='bb-wallet-display-'+props.wallet.id
const currency=ref(localStorage.getItem(preference)||'AUD')
watch(currency,v=>localStorage.setItem(preference,v))
const rate=computed(()=>props.overview?.rates.find(q=>q.currency===currency.value))
const date=v=>new Date(v).toLocaleDateString(undefined,{day:'numeric',month:'short',year:'numeric',timeZone:props.wallet.timezone||undefined})
const estimate=n=>money(n*rate.value.originalMinor/rate.value.audMinor,rate.value.currency,rate.value.factor)
const schedule=computed(()=>props.balances.payout_schedule)
const localDate=(v,year=false)=>new Date(v+'T12:00:00').toLocaleDateString('en-GB',{day:'numeric',month:'short',year:year?'numeric':undefined})
const frequency=v=>v==='twice_monthly'?'Twice monthly':'Monthly'
const ready=computed(()=>props.bank.bank_last4 && props.bank.auto_payout!==false && !schedule.value?.paused)
// Available already excludes pending requests. Add them back only for the opening line.
const cleared=computed(()=>{
  const b=props.balances
  return b.available_minor==null ? null : b.available_minor+(b.awaiting_payout_minor||0)
})
const payoutNote=computed(()=>{
  const b=props.balances
  if(b.owed_minor) return 'Your next '+money(b.owed_minor)+' in cleared earnings will repay Bookboll automatically.'
  if(b.available_minor<0) return 'A pending payout exceeds your cleared funds. Bookboll will review it.'
  if(b.processing_costs_pending) return 'Payouts are on hold until processing fees are confirmed.'
  if(!b.month_end_minor) return b.awaiting_payout_minor?'All cleared funds are reserved for existing payouts.':'Only cleared earnings count towards your payout.'
  if(!props.bank.bank_last4) return 'Add a receiving bank account to enable payouts.'
  if(!ready.value) return 'Automatic payout requests are paused.'
  if(b.month_end_minor<schedule.value?.minimum_minor) return 'This balance carries forward until it reaches '+money(schedule.value.minimum_minor)+'.'
  return 'Only cleared earnings are included. Refunds can reduce this amount.'
})
const cards=computed(()=>{
  const b=props.balances

  return [
    {label:'Available for payout',icon:Wallet,amount:b.month_end_minor,action:'calculation',
      requestDate:schedule.value?.request_date,
      hint:props.overview?.next?.reason||(!props.bank.bank_last4?'Bank details required':!ready.value?'Automatic requests paused':schedule.value?.request_date?'':'Cleared funds')},
    {label:'Under process',icon:Clock3,amount:b.under_process_minor,action:'processing',
      hint:'View pending entries'},
    {label:props.needsAttention || b.available_minor<0 && b.awaiting_payout_minor>0?'Payout on hold':'In transfer',icon:Landmark,amount:b.awaiting_payout_minor,action:'pending',
      hint:props.needsAttention || b.available_minor<0 && b.awaiting_payout_minor>0?'Needs attention · View requests':b.payout_processing_minor?money(b.payout_processing_minor)+' transferring':b.payout_review_minor?'Awaiting approval':'View requests'},
    {label:'Owed to Bookboll',icon:HandCoins,amount:b.owed_minor,action:'debt',hint:b.owed_minor?'Cleared earnings repay this':'View recovery history'},

  ]
})
function activate(key){
  if(key==='processing')emit('processing')
  else if(['pending','sent'].includes(key))emit('payouts',key)
  else panel.value=panel.value===key?'':key
}
function open(id){panel.value='';emit('entry',id)}
</script>
<template>
<section class="pw-summary" aria-label="Wallet overview">
  <div class="pw-cards">
    <button v-for="card in cards" :key="card.action" :class="card.action" type="button" :aria-expanded="card.action==='calculation'?panel==='calculation':undefined" @click="activate(card.action)">
      <span><component :is="card.icon" :size="17"/>{{card.label}}<ChevronDown v-if="card.action==='calculation'" :size="14"/><ArrowUpRight v-else :size="14"/></span>
      <strong :class="{negative:card.action==='debt'&&card.amount}">{{money(card.amount)}}</strong>
      <small v-if="rate">≈ {{estimate(card.amount||0)}}</small>
      <small v-if="card.requestDate" class="pw-next-request">
        Next payout request
        <time :datetime="card.requestDate">{{localDate(card.requestDate,true)}}</time>
      </small>
      <small v-if="card.hint" :class="{'pw-blocker':card.requestDate}">{{card.hint}}</small>
    </button>
  </div>
  <div v-if="reviewable" class="pw-review">
    <button class="btn btn-primary" @click="emit('review')">Review payout <ArrowUpRight :size="15"/></button>
  </div>
  <div v-if="schedule" class="pw-schedule">
    <CalendarClock :size="19" aria-hidden="true"/>
    <div>
      <b>Next payout period · {{Number(schedule.period_start.slice(-2))}}–{{localDate(schedule.period_end,true)}}</b>
      <small>{{frequency(schedule.frequency)}} · {{schedule.frequency==='twice_monthly'?'Requests on the 1st and 16th':'Requests on the 1st'}}</small>
      <small v-if="schedule.minimum_minor">Balances below {{money(schedule.minimum_minor)}} carry forward.</small>
    </div>
    <button class="pw-included" v-if="wallet.id!=='unsettled'" @click="emit('available')">View cleared entries <ArrowUpRight :size="15"/></button>
    <span v-if="schedule.next_frequency!==schedule.frequency">{{frequency(schedule.next_frequency)}} from {{localDate(schedule.effective_month+'-01',true)}}</span>
  </div>
  <div class="pw-toolbar">
    <button @click="activate('calculation')" :aria-expanded="panel==='calculation'">Payout calculation <ChevronDown :size="15"/></button>
    <label v-if="overview?.rates.length">Estimate
      <select v-model="currency" aria-label="Estimated display currency"><option value="AUD">AUD only</option><option v-for="q in overview.rates" :key="q.currency" :value="q.currency">≈ {{q.currency}}</option></select>
    </label>
    <button v-if="wallet.id!=='unsettled'" @click="emit('report')"><FileText :size="16"/>Monthly statement</button>
  </div>
  <p v-if="rate">Estimates use the recorded rate from {{date(rate.date)}}. Payouts settle in AUD.</p>
  <div v-if="panel==='calculation'" class="pw-calculation">
    <p v-if="cleared===null" role="status">Payout details are unavailable.</p>
    <template v-else>
      <div><span>Cleared balance</span><b :class="{negative:cleared<0}">{{money(cleared)}}</b></div>
      <div v-if="balances.awaiting_payout_minor"><span>Reserved for payouts</span><b class="negative">{{money(-balances.awaiting_payout_minor)}}</b></div>
      <div class="pw-total"><span>Available for payout</span><b>{{money(balances.month_end_minor)}}</b></div>
      <p class="pw-note">{{payoutNote}}</p>
      <details v-if="overview && Object.keys(overview.summary||overview.lines||{}).length">
        <summary>How your balance adds up <ChevronDown :size="16"/></summary>
        <div v-for="(amount,label) in (overview.summary||overview.lines)" :key="label"><span>{{label}}</span><b :class="{negative:amount<0}">{{money(amount)}}</b></div>
        <div v-if="balances.available_minor<0 && balances.awaiting_payout_minor" class="pw-total"><span>After reservations</span><b :class="{negative:balances.available_minor<0}">{{money(balances.available_minor)}}</b></div>
        <p>Includes previous periods. Pending payouts are deducted once.</p>
        <p v-if="schedule">Period closes {{localDate(schedule.period_end,true)}} ({{schedule.timezone}}).</p>
        <p v-if="bank.bank_last4">Bank ending {{bank.bank_last4}}</p>
        <p v-if="balances.processing_costs_pending">Processing fees are awaiting confirmation.</p>
      </details>
    </template>
  </div>
</section>
<WalletDrawer v-if="panel==='debt'" title="Owed to Bookboll" subtitle="Cleared wallet balance" @close="panel=''">
  <div class="pw-debts">
    <div class="pw-outstanding">
      <strong :class="{negative:balances.owed_minor}">{{money(balances.owed_minor)}}</strong>
      <p>{{balances.owed_minor?'Future cleared earnings cover this automatically.':'Your cleared wallet has no shortfall.'}} Pending payouts are excluded.</p>
    </div>
    <h3>Advance and fee recovery</h3>
    <p>Already included in your wallet balance. Recovery updates when Bookboll matches cleared funds.</p>
    <nav v-if="debts.length" aria-label="Recovery status">
      <button v-for="(label,key) in {all:'All',open:'Open',done:'Recovered'}" :key="key" :aria-pressed="recoveryFilter===key" @click="recoveryFilter=key">{{label}} <span>{{key==='all'?debts.length:key==='open'?openCount:debts.length-openCount}}</span></button>
    </nav>
    <p v-if="!recoveryRows.length" role="status">{{debts.length?'No records with this status.':'No advances or fees to track.'}}</p>
    <article v-for="d in recoveryRows" :key="d.entry">
      <button @click="open(d.entry)"><span>{{d.label}}<small>{{date(d.date)}} · #{{d.entry}}</small></span><ArrowUpRight :size="16"/></button>
      <div class="pw-recovered"><span>Recovered {{money(d.recovered)}} of {{money(d.total)}}</span>
        <b :class="{negative:d.remaining}">{{d.remaining?money(d.remaining)+' left':'Recovered'}}</b>
      </div>
      <progress :max="d.total||1" :value="d.recovered" aria-label="Recovered"></progress>
    </article>
  </div>
</WalletDrawer>
</template>
<style scoped>
.pw-summary{background:var(--surface);border:1px solid var(--border);border-radius:14px;overflow:hidden;margin:10px 0 18px}
.pw-cards{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:1px;background:var(--border)}
.pw-summary button,.pw-debts button{color:var(--info-ink);font:inherit;cursor:pointer;border:0;background:transparent;display:flex;align-items:center;gap:6px;padding:0;text-align:start}
.pw-cards button{background:var(--surface);padding:19px 15px;flex-direction:column;align-items:stretch;color:var(--text);gap:9px;overflow-wrap:anywhere}
.pw-cards .calculation,.pw-cards button:hover{background:color-mix(in srgb,var(--primary) 7%,var(--surface))}
.pw-cards span{display:flex;align-items:center;gap:6px;font-weight:600;font-size:12px;min-height:32px}
.pw-cards svg{color:var(--info-ink);flex:none}.pw-cards svg:last-child{margin-inline-start:auto}
.pw-cards .processing svg:first-child,.pw-cards .debt svg:first-child{color:var(--warning-ink)}
.pw-cards .sent svg:first-child{color:var(--positive-ink)}
.pw-cards strong,.pw-outstanding strong{font-size:clamp(17px,1.5vw,24px);font-variant-numeric:tabular-nums;letter-spacing:-.5px}
.negative{color:var(--danger-ink,#c33737)}
.pw-summary small,.pw-summary p,.pw-debts p,.pw-debts small{color:var(--text-muted);font-size:12px;line-height:1.55}
.pw-next-request{display:flex;flex-wrap:wrap;gap:0 6px;align-items:baseline}
.pw-next-request time{font-weight:650;color:var(--info-ink);white-space:nowrap}
.pw-summary .pw-blocker{color:var(--warning-ink);font-weight:600}
.pw-summary>p{padding:0 18px 12px;margin:0}
.pw-toolbar,.pw-toolbar label,.pw-calculation div{display:flex;align-items:center;gap:10px;justify-content:space-between}
.pw-toolbar,.pw-calculation{border-top:1px solid var(--border);padding:12px 18px;font-size:13px}
.pw-toolbar{flex-wrap:wrap;gap:10px 18px}.pw-toolbar button:first-child{margin-inline-end:auto}
.pw-toolbar button,.pw-debts button{font-weight:600;min-height:35px}
.pw-toolbar label{white-space:nowrap}.pw-toolbar select{width:auto;max-width:100%}
.pw-toolbar select{background:var(--surface);color:var(--text);padding:6px;border-radius:6px;border:1px solid var(--border)}
.pw-calculation div{flex-wrap:wrap;gap:4px 12px;padding:7px 0}
.pw-calculation b{margin-inline-start:auto;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
.pw-calculation .pw-note{background:var(--info-bg);color:var(--info-ink);padding:10px 12px;border-radius:8px;margin:6px 0}
.pw-calculation summary{display:flex;gap:6px;align-items:center;cursor:pointer;color:var(--info-ink);font-weight:600;min-height:44px}
.pw-calculation summary::-webkit-details-marker{display:none}
.pw-calculation details[open] summary svg{transform:rotate(180deg)}
.pw-total,.pw-debts article{border-top:1px solid var(--border);padding-top:14px}
.pw-summary button[aria-expanded=true] svg:last-child{transform:rotate(180deg)}
.pw-calculation{max-width:710px;margin:auto}
.pw-calculation .pw-total{margin-top:8px;font-size:15px}
.pw-cards button:focus-visible{outline:2px solid var(--info-ink);outline-offset:-4px}
.pw-outstanding{padding:16px;background:var(--bg);border:1px solid var(--border);border-radius:10px}
.pw-outstanding strong{font-size:25px}.pw-outstanding p{margin:6px 0 0}
.pw-debts nav{display:flex;flex-wrap:wrap;gap:5px;margin:16px 0 8px}
.pw-debts nav button{font-size:12px;padding:0 8px;color:var(--text-secondary);border-radius:7px;min-height:42px}
.pw-debts nav button[aria-pressed=true]{background:var(--info-bg);color:var(--info-ink)}
.pw-debts article button{font-size:14px;line-height:1.5;width:100%;justify-content:space-between}
.pw-debts small{display:block;font-weight:400}
.pw-recovered{display:flex;justify-content:space-between;gap:6px;flex-wrap:wrap;margin-top:10px;font-size:12px;font-variant-numeric:tabular-nums}
.pw-recovered b:not(.negative){color:var(--positive-ink)}
.pw-debts progress{appearance:none;border:0;display:block}
.pw-debts progress,.pw-debts progress::-webkit-progress-bar{background:var(--border);border-radius:8px}
.pw-debts progress::-webkit-progress-value{background:var(--positive-ink);border-radius:8px}
.pw-debts progress::-moz-progress-bar{background:var(--positive-ink);border-radius:8px}
.pw-debts h3{margin-top:25px}.pw-debts progress{width:100%;height:5px;accent-color:var(--positive-ink);margin:8px 0 16px}
.pw-review{padding:0 15px 14px;background:var(--surface)}
.pw-review .btn{background:var(--primary);color:white;min-height:42px;padding:8px 15px}
.pw-schedule .pw-included{color:var(--info-ink);margin-inline-start:auto;min-height:42px}
@media(max-width:1200px){.pw-cards{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:800px){.pw-cards{grid-template-columns:repeat(2,minmax(0,1fr))}.pw-cards button{padding:14px 11px}.pw-toolbar button{min-height:42px}.pw-toolbar{gap:4px 14px;padding:9px 12px}}
@media(max-width:600px){
 .pw-cards button{gap:5px;padding:12px}
 .pw-cards span{line-height:1.3}.pw-cards button:not(.calculation) svg:last-child{display:none}
 .pw-toolbar label{flex:1 0 100%;order:1;border-top:1px solid var(--border);padding-top:8px}
 .pw-toolbar select{min-height:42px}.pw-toolbar{gap:6px;font-size:12px}
 .pw-debts nav button{padding-inline:6px;gap:4px}
}
.pw-schedule{display:flex;gap:10px;align-items:center;padding:14px 18px;border-top:1px solid var(--border);font-size:13px;color:var(--text);line-height:1.5}
.pw-schedule svg{color:var(--info-ink);flex:none}.pw-schedule small{display:block}.pw-schedule span{font-size:12px;color:var(--info-ink);background:var(--info-bg);padding:5px 10px;border-radius:8px;margin-left:auto}
@media(max-width:620px){.pw-schedule .pw-included{grid-column:2;margin:0}.pw-schedule{display:grid;grid-template-columns:auto 1fr;padding:12px;align-items:start}.pw-schedule span{grid-column:2;margin-left:0;justify-self:start}}
</style>
