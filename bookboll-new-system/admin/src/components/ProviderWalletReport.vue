<script setup>
import {computed,ref,watch} from 'vue'
import {ArrowUpRight,Download,CalendarDays,Landmark,Clock3} from 'lucide-vue-next'
import {walletMoney as money} from '../lib/walletDirectory.js'
import {payoutLabel} from '../lib/payoutState.js'
import {apiFetch,apiBaseUrl,getAdminToken} from '../lib/api.js'
import {useCurrentUser} from '../lib/currentUser.js'
import {CAP} from '../lib/permissions.js'
import WalletDrawer from './WalletDrawer.vue'

const props=defineProps({wallet:Object,payout:Object})
const emit=defineEmits(['close','entry','receipt'])
const {can}=useCurrentUser()
const report=ref(null),error=ref(''),downloading=ref(false),limit=ref(25)
const path='/admin/business-wallets/'+props.wallet.id+'/report'
const now=new Intl.DateTimeFormat('en-CA',{year:'numeric',month:'2-digit',timeZone:props.wallet.timezone}).formatToParts()
const month=ref(now.find(x=>x.type==='year').value+'-'+now.find(x=>x.type==='month').value)
const params=computed(()=>props.payout?{payout_id:props.payout.id}:{month:month.value})
watch(params,async(query,old,cleanup)=>{
  const controller=new AbortController()
  cleanup(()=>controller.abort())
  report.value=null;error.value='';limit.value=25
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
      <p>{{payoutLabel(payout)}} · {{payout.cycle}}</p>
      <div class="pr-line" v-for="[label,time] in timeline" :key="label"><span>{{label}}</span>{{date(time)}}</div>
      <p v-if="payout.wise?.external_id">Wise #{{payout.wise.external_id}} · Transfer fee {{money(payout.wise.fee_minor)}}</p>
      <p v-if="payout.reference">Reference {{payout.reference}}</p>
      <p v-if="payout.wise?.returned_minor">Returned to wallet {{money(payout.wise.returned_minor)}}</p>
      <button v-if="payout.has_receipt" @click="emit('receipt',payout)"><Download :size="15"/>Transfer receipt</button>
    </section>
    <label v-else><CalendarDays :size="18"/>Record month<input type="month" v-model="month" :disabled="downloading"></label>
    <p v-if="error" role="alert">{{error}}</p>
    <p v-else-if="!report" role="status">Loading statement…</p>
    <template v-if="report">
      <h3>{{payout?'How the request was calculated':'Earnings and deductions'}}</h3>
      <p v-if="report.estimated" class="pr-note"><Clock3 :size="16"/>Reconstructed from past entries. Only the request total is confirmed.</p>
      <p v-if="!payout">Includes all movements recorded this month, even if still processing.</p>
      <div v-for="(amount,label) in report.lines" :key="label" class="pr-line"><span>{{label}}</span><b :class="{negative:amount<0}">{{money(amount)}}</b></div>
      <div class="pr-line pr-total"><span>{{payout?'Requested':'Net wallet change'}}</span><b :class="{negative:report.total<0}">{{money(report.total)}}</b></div>
      <div v-if="can(CAP.EXPORT_PAYMENTS)" class="pr-download">
        <button v-for="format in ['csv','pdf']" :key="format" :disabled="downloading" @click="download(format)"><Download :size="16"/> {{format.toUpperCase()}}</button>
      </div>
      <h3>Wallet entries · {{report.rows.length}}</h3>
      <small>{{report.timezone}}</small>
      <button class="pr-entry" v-for="row in report.rows.slice(0,limit)" :key="row.entry" @click="emit('entry',row.entry)">
        <span>{{row.label}}<small>#{{row.entry}} · {{row.date}}</small></span><b :class="{negative:row.amount<0}">{{money(row.amount)}}</b><ArrowUpRight :size="15"/>
      </button>
      <button v-if="report.rows.length>limit" @click="limit+=25">Show more</button>
    </template>
  </div>
</WalletDrawer>
</template>
<style scoped>
.pr{font-size:13px;line-height:1.5}.pr h3,.pr button,.pr label,.pr-download,.pr-line,.pr-note{display:flex;align-items:center;gap:9px}
.pr h3{margin:22px 0 10px}.pr-bank{background:var(--bg);padding:16px;border:1px solid var(--border);border-radius:12px}
.pr-bank h3{margin-top:0}.pr-bank strong{font-size:23px}.pr p,.pr small{color:var(--text-muted)}.pr small{display:block;margin-top:4px}
.pr input{background:var(--surface);border:1px solid var(--border);color:var(--text);padding:9px;border-radius:8px;margin-inline-start:auto;min-width:0}
.pr-line{justify-content:space-between;padding:8px 0}.pr b{white-space:nowrap;font-variant-numeric:tabular-nums}
.pr-total,.pr .pr-entry{border-top:1px solid var(--border);padding:14px 0}.pr-total{font-weight:700}
.pr button{background:transparent;border:0;font:inherit;font-weight:600;color:var(--info-ink);cursor:pointer;min-height:42px}
.pr .pr-entry{text-align:start;width:100%;color:var(--text);border-radius:0}.pr-entry b{margin-inline-start:auto}.pr-entry:hover span{color:var(--info-ink)}
.pr-download button{border:1px solid var(--border);border-radius:8px;justify-content:center;flex:1}
.pr .negative,.pr [role=alert]{color:var(--danger-ink,#c33737)}.pr .pr-note{color:var(--warning-ink)}.pr svg{flex:none}
</style>
