<script setup>
import {computed,ref,watch} from 'vue'
import {ArrowUpRight,ChevronDown,ListFilter,Wallet,Download,ChevronLeft,ChevronRight,Landmark,Clock3,TriangleAlert} from 'lucide-vue-next'
import {walletMoney as money} from '../lib/walletDirectory.js'
import {payoutLabel,payoutStage} from '../lib/payoutState.js'
import {apiFetch,apiBaseUrl,getAdminToken} from '../lib/api.js'
import {useCurrentUser} from '../lib/currentUser.js'
import {CAP} from '../lib/permissions.js'
import WalletDrawer from './WalletDrawer.vue'

const props=defineProps({wallet:Object,payout:Object})
const emit=defineEmits(['close','entry','receipt'])
const {can}=useCurrentUser()
const report=ref(null),error=ref(''),downloading=ref(false),limit=ref(25)
const search=ref('')
watch(search,()=>{limit.value=25})
const entries=computed(()=>{
  const rows=report.value?.rows||[]
  const term=search.value.trim().toLowerCase()
  return term?rows.filter(row=>('#'+row.entry+' '+row.label+' '+row.date).toLowerCase().includes(term)):rows
})
// Only group display lines. Keep the server total and original lines for reconciliation.
const summary=computed(()=>{
  const groups={'Customer payments':0,'Refunds & reversals':0,'Credit sales after fees & returns':0,'Fees & adjustments':0,'Bank transfers':0}
  for(const [label,amount] of Object.entries(report.value?.lines||{})){
    let group='Fees & adjustments'
    if(label==='Customer payments') group=label
    else if(['Customer credit sales after fees','Customer credit returned'].includes(label)) group='Credit sales after fees & returns'
    else if(['Refund','Refund failed','Processor reversal','Processor recovery'].includes(label)) group='Refunds & reversals'
    else if(['Bank transfers','Bank transfers returned'].includes(label)) group='Bank transfers'
    groups[group]+=amount
  }
  return Object.entries(groups).filter(([,amount])=>amount!==0)
})
const path='/admin/business-wallets/'+props.wallet.id+'/report'
const now=new Intl.DateTimeFormat('en-CA',{year:'numeric',month:'2-digit',timeZone:props.wallet.timezone}).formatToParts()
const month=ref(now.find(x=>x.type==='year').value+'-'+now.find(x=>x.type==='month').value)
function moveMonth(step){
  const [year,index]=month.value.split('-').map(Number)
  if(year&&index) month.value=new Date(Date.UTC(year,index-1+step,1)).toISOString().slice(0,7)
}
const params=computed(()=>props.payout?{payout_id:props.payout.id}:{month:month.value})
watch(params,async(query,old,cleanup)=>{
  const controller=new AbortController()
  cleanup(()=>controller.abort())
  report.value=null;error.value='';search.value='';limit.value=25
  if(!props.payout&&!/^\d{4}-\d{2}$/.test(month.value)){error.value='Choose a month.';return}
  try{
    const r=await apiFetch(path,{query,signal:controller.signal})
    if(!r.success)throw Error(r.message)
    if(!controller.signal.aborted)report.value=r.data
  }catch(e){if(!controller.signal.aborted)error.value=e.message||'Could not load statement.'}
},{immediate:true})
const timeline=computed(()=>{
  const p=props.payout
  if(!p)return []
  const steps=[['Requested',p.created_at],['Transfer submitted',p.wise?.submitted_at],['Sent / recorded',p.wise?.sent_at||p.paid_at]]
  return steps.filter(s=>s[1])
})
const inconsistent=computed(()=>timeline.value.some(([,time],i)=>i>0&&Date.parse(time)<Date.parse(timeline.value[i-1][1])))
const stage=computed(()=>props.payout&&payoutStage(props.payout))
const date=v=>new Date(v).toLocaleString(undefined,{timeZone:props.wallet.timezone,dateStyle:'medium',timeStyle:'short'})
async function download(format){
  downloading.value=true;error.value=''
  try{
    const base=apiBaseUrl()
    const r=await fetch(base+path+'?'+new URLSearchParams({...params.value,format}),{headers:{Authorization:'Bearer '+getAdminToken(),Accept:format==='pdf'?'application/pdf':'text/csv'}})
    if(!r.ok||!r.headers.get('content-type')?.includes(format))throw Error('Download unavailable. Refresh and try again.')
    const url=URL.createObjectURL(await r.blob()),a=document.createElement('a')
    a.href=url;a.download='wallet-'+props.wallet.id+'-'+(props.payout?'payout-'+props.payout.id:month.value)+'.'+format
    a.click();setTimeout(()=>URL.revokeObjectURL(url),2000)
  }catch(e){error.value=e.message}finally{downloading.value=false}
}
</script>
<template>
<WalletDrawer :title="payout?'Payout #'+payout.id:'Monthly statement'" :subtitle="'Wallet #'+wallet.id+' · AUD'" @close="emit('close')">
  <div class="pr">
    <section v-if="payout" class="pr-bank">
      <h3><Landmark :size="17"/> {{payout.bank_name||'Bank transfer'}} {{payout.bank_last4?'•••• '+payout.bank_last4:''}}</h3>
      <strong>{{money(payout.amount_minor)}}</strong>
      <p class="pr-status"><b :data-stage="stage">{{payoutLabel(payout)}}</b> {{payout.period_label||payout.cycle}}</p>
      <p v-if="inconsistent" class="pr-note"><TriangleAlert :size="16"/>The recorded dates are out of order. Check the transfer reference before taking action.</p>
      <div class="pr-line pr-step" v-for="[label,time] in timeline" :key="label"><span>{{label}}</span>{{date(time)}}</div>
      <p v-if="payout.wise?.external_id">Wise #{{payout.wise.external_id}} · Transfer fee {{money(payout.wise.fee_minor)}}</p>
      <p v-if="payout.reference">Reference {{payout.reference}}</p>
      <p v-if="payout.wise?.returned_minor">Returned to wallet {{money(payout.wise.returned_minor)}}</p>
      <button v-if="payout.has_receipt" @click="emit('receipt',payout)"><Download :size="15"/>Transfer receipt</button>
    </section>
    <div v-else class="pr-month">
      <button aria-label="Previous month" :disabled="downloading||!month" @click="moveMonth(-1)"><ChevronLeft :size="18"/></button>
      <input type="month" aria-label="Statement month" v-model="month" :disabled="downloading"/>
      <button aria-label="Next month" :disabled="downloading||!month" @click="moveMonth(1)"><ChevronRight :size="18"/></button>
    </div>
    <p v-if="error" role="alert">{{error}}</p>
    <p v-else-if="!report" role="status">Loading statement…</p>
    <template v-if="report">
      <section v-if="!payout" class="pr-month-net">
        <h3><Wallet :size="17"/>Monthly wallet change</h3>
        <strong :class="{negative:report.total<0}">{{report.total>0?'+':''}}{{money(report.total)}}</strong>
        <small>{{report.rows.length?'Includes pending funds. Payouts use cleared funds only.':'No activity this month.'}}</small>
        <div v-for="[label,amount] in summary" :key="label" class="pr-line">
          <span>{{label}}</span><b :class="{negative:amount<0}">{{amount>0?'+':''}}{{money(amount)}}</b>
        </div>
        <details v-if="Object.keys(report.lines).length">
          <summary>Full breakdown <ChevronDown :size="16"/></summary>
          <div v-for="(amount,label) in report.lines" :key="label" class="pr-line"><span>{{label}}</span><b :class="{negative:amount<0}">{{money(amount)}}</b></div>
        </details>
      </section>
      <div v-if="can(CAP.EXPORT_PAYMENTS)" class="pr-download">
        <button v-for="format in ['csv','pdf']" :key="format" :disabled="downloading" @click="download(format)"><Download :size="16"/> {{format.toUpperCase()}}</button>
      </div>
      <p v-if="report.estimated" class="pr-note"><Clock3 :size="17"/>{{report.rows.length?'Reconstructed from past entries. Only the request total is confirmed.':'The original item list was not saved. Only the request total is confirmed.'}}</p>
      <template v-if="payout && (report.rows.length||!report.estimated)">
        <h3>How the request was calculated</h3>
        <div v-for="(amount,label) in report.lines" :key="label" class="pr-line"><span>{{label}}</span><b :class="{negative:amount<0}">{{money(amount)}}</b></div>
        <div class="pr-line pr-total"><span>Requested</span><b>{{money(report.total)}}</b></div>
      </template>
      <details v-if="report.rows.length" class="pr-activity" :open="!!payout">
        <summary><ListFilter :size="17"/>Transactions ({{report.rows.length}}) <ChevronDown :size="16"/></summary>
        <input type="search" v-model="search" aria-label="Search transactions" placeholder="Search by entry #, type or date"/>
        <small role="status">{{entries.length?Math.min(limit,entries.length)+' of '+entries.length:'No matching transactions'}} · {{report.timezone}}</small>
        <button class="pr-entry" v-for="row in entries.slice(0,limit)" :key="row.entry" @click="emit('entry',row.entry)">
          <span>{{row.label}}<small>#{{row.entry}} · {{row.date}}</small></span><b :class="{negative:row.amount<0}">{{money(row.amount)}}</b><ArrowUpRight :size="15"/>
        </button>
        <button v-if="entries.length>limit" @click="limit+=25">Show more</button>
      </details>
    </template>
  </div>
</WalletDrawer>
</template>
<style scoped>
.pr{font-size:13px;line-height:1.5}.pr h3,.pr button,.pr-month,.pr-download,.pr-line,.pr-note{display:flex;align-items:center;gap:9px}
.pr h3{margin:22px 0 10px}.pr-bank{background:var(--bg);padding:16px;border:1px solid var(--border);border-radius:12px}
.pr-bank h3{margin-top:0}.pr-bank strong{font-size:23px}.pr p,.pr small{color:var(--text-muted)}.pr small{display:block;margin-top:4px}
.pr input{background:var(--surface);border:1px solid var(--border);color:var(--text);padding:9px;border-radius:8px;margin-inline-start:auto;min-width:0}
.pr-line{justify-content:space-between;padding:8px 0}.pr b{white-space:nowrap;font-variant-numeric:tabular-nums}
.pr-total,.pr .pr-entry{border-top:1px solid var(--border);padding:14px 0}.pr-total{font-weight:700}
.pr button{background:transparent;border:0;font:inherit;font-weight:600;color:var(--info-ink);cursor:pointer;min-height:42px}
.pr .pr-entry{text-align:start;width:100%;color:var(--text);border-radius:0}.pr-entry b{margin-inline-start:auto}.pr-entry:hover span{color:var(--info-ink)}
.pr-download button{border:1px solid var(--border);border-radius:8px;justify-content:center;flex:1}
.pr .negative,.pr [role=alert]{color:var(--danger-ink,#c33737)}.pr .pr-note{color:var(--warning-ink);background:var(--warning-bg);border-radius:8px;padding:12px}.pr svg{flex:none}
.pr-month input{flex:1;margin:0;min-height:44px;font:inherit;font-weight:600}
.pr-month button,.pr-download button{background:var(--info-bg);min-height:44px;border:0;border-radius:8px}
.pr-month button{width:44px;justify-content:center}
.pr button:disabled{opacity:.6;cursor:default}
.pr button:hover:not(:disabled){background:var(--info-bg)}
.pr-month-net{margin:16px 0 12px;padding:16px 16px 6px;background:var(--bg);border-radius:12px;border:1px solid var(--border)}
.pr-month-net h3{margin:0 0 4px;font-size:14px}
.pr-month-net h3 svg,.pr summary{color:var(--info-ink)}
.pr-month-net small{margin:0 0 10px}
.pr-month-net .pr-line{flex-wrap:wrap;gap:3px 10px;padding:6px 0}
.pr-month-net b{margin-inline-start:auto}
.pr details{border-top:1px solid var(--border);margin-top:8px}
.pr summary{display:flex;gap:8px;align-items:center;min-height:44px;font-weight:600;cursor:pointer}
.pr summary::-webkit-details-marker{display:none}
.pr summary svg:last-child{margin-inline-start:auto}
.pr details[open] summary svg:last-child{transform:rotate(180deg)}
.pr .pr-activity input{box-sizing:border-box;width:100%;min-height:44px;font:inherit}
.pr-activity>small{margin:8px 0}
@media(max-width:420px){.pr-month-net{padding:12px 10px 4px}.pr-month{gap:4px}.pr-month input{padding:6px}}
.pr-month-net strong{font-size:25px;font-variant-numeric:tabular-nums;letter-spacing:-.5px}
.pr-month-net strong:not(.negative){color:var(--text)}
.pr-download{margin:12px 0 18px}.pr small{font-size:12px}
.pr-status{display:flex;align-items:center;gap:10px;margin:10px 0 16px}
.pr-status b{font-size:12px;padding:4px 8px;border-radius:6px;background:var(--info-bg);color:var(--info-ink)}
.pr-status [data-stage=sent]{background:var(--positive-bg);color:var(--positive-ink)}
.pr-status :is([data-stage=needs_review],[data-stage=return_pending],[data-stage=approval]){background:var(--warning-bg);color:var(--warning-ink)}
.pr-status :is([data-stage=returned],[data-stage=cancelled]){background:var(--danger-bg);color:var(--danger-ink)}
.pr-step{border-top:1px solid var(--border);flex-wrap:wrap;gap:4px 12px;font-size:12px}
.pr-step span{font-weight:600}
.pr .pr-entry{flex-wrap:wrap;gap:4px 10px}
.pr-entry span{flex:1 1 130px;overflow-wrap:anywhere}
.pr-entry svg{color:var(--info-ink)}
</style>
