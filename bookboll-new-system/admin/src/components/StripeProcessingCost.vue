<script setup>
import EstimatedAmount from './EstimatedAmount.vue'
import { paymentQuote } from '../lib/settlementEstimates.js'
import {computed,onBeforeUnmount,ref,watch} from 'vue'
import {Download,ExternalLink,FileText,RefreshCw,ShieldCheck} from 'lucide-vue-next'
import {apiFetch,getAdminToken} from '../lib/api.js'
const props=defineProps({paymentId:{type:[Number,String],required:true},scope:{type:String,default:'checkout'},membership:Boolean})
const data=ref(null),error=ref(''),busy=ref(''),clock=ref(Date.now())
const tick=setInterval(()=>{clock.value=Date.now()},5000)
let version=0
onBeforeUnmount(()=>{version++;clearInterval(tick)})
watch(()=>[props.paymentId,props.scope],async ([id,scope])=>{
  const v=++version;data.value=null;error.value='';busy.value=''
  try{const r=await apiFetch(`/admin/payments/${id}/processing-cost?scope=${scope}`);if(!r.success)throw Error(r.message);if(v===version)data.value=r.data}
  catch(e){if(v===version)error.value=e.message}
},{immediate:true})
const money=(v,c,f=100)=>new Intl.NumberFormat(undefined,{style:'currency',currency:c,currencyDisplay:c==='AUD'?'code':'symbol'}).format(v/f)
const quote = computed(() => paymentQuote(data.value?.cost, data.value?.currency, data.value?.minor_factor))
const settled=v=>money(v,data.value.cost.settlement_currency,data.value.settlement_minor_factor)
const canCheck=computed(()=>{
  const r=data.value?.report
  if(!r||['ready','restricted'].includes(r.status)||data.value.cost.status!=='confirmed')return false
  return r.can_check||r.checked_at&&clock.value-new Date(r.checked_at).getTime()>=(r.status==='pending'?10000:3600000)
})
async function report(){
  const v=version;busy.value='report';error.value=''
  try{const r=await apiFetch(`/admin/payments/${props.paymentId}/fee-report`,{method:'POST'});if(!r.success)throw Error(r.message);if(v===version)data.value.report=r.data}
  catch(e){if(v===version)error.value=e.message}finally{if(v===version)busy.value=''}
}
async function download(format){
  const v=version,id=props.paymentId;busy.value=format;error.value=''
  try{
    const base=(import.meta.env.VITE_API_URL||'http://localhost:8000/api').replace(/\/$/,'')
    const path=format==='report'?'fee-report':`processing-cost?download=1&format=${format}&scope=${props.scope}`
    const r=await fetch(`${base}/admin/payments/${id}/${path}`,{headers:{Authorization:`Bearer ${getAdminToken()}`,Accept:format==='pdf'?'application/pdf':'text/csv'}})
    if(!r.ok)throw Error('This document is not available. Refresh the payment and try again.')
    if(v!==version)return
    const url=URL.createObjectURL(await r.blob()),a=document.createElement('a')
    a.href=url;a.download=format==='report'?`stripe-fee-report-extract-${id}.csv`:`bookboll-fee-statement-${id}.${format}`
    a.click();setTimeout(()=>URL.revokeObjectURL(url),1000)
  }catch(e){if(v===version)error.value=e.message}finally{if(v===version)busy.value=''}
}
</script>
<template>
  <section class="stripe-cost" aria-label="Payment gateway (Stripe) processing fee evidence">
    <div class="cost-heading"><ShieldCheck :size="20"/><h3>Payment gateway (Stripe) fee evidence</h3></div>
    <p v-if="error" class="cost-error" role="alert">{{error}}</p>
    <p v-if="!data&&!error" role="status">Loading Stripe evidence…</p>
    <template v-if="data">
      <p v-if="data.cost.status!=='confirmed'">Waiting for Stripe to confirm the actual processing cost.</p>
      <template v-else>
        <div class="cost-allocation">
          <div><span>{{data.scope==='checkout'?(data.complete_charge_access?'Payment gateway (Stripe) fee for this online payment':'Your business’s share of the Stripe fee'):membership?'Stripe fee for this membership payment':'Stripe fee allocated to this booking'}}</span><strong>{{settled(data.cost.settlement_fee_minor)}}<EstimatedAmount :minor="data.cost.settlement_fee_minor" :quote="quote" :allocated-minor="data.cost.amount_minor"/></strong></div>
          <small v-if="data.scope==='checkout' && data.booking_count">{{data.booking_count}} {{data.booking_count===1?'booking':'bookings'}} · One online payment</small><small v-if="data.booking_ref">{{data.booking_ref}}</small>
          <p>{{data.cost.payer==='provider'?'Deducted once from provider earnings. Any processing cost Stripe does not return remains after a refund.':data.cost.payer==='mixed'?'This payment includes processing costs paid by different recipients. Each booking’s wallet records its share.':'Covered by Bookboll. This cost is not deducted from the provider wallet.'}}</p>
          <small v-if="data.currency!==data.cost.settlement_currency && data.cost.settlement_currency!=='AUD'">{{money(data.cost.amount_minor,data.currency,data.minor_factor)}} equivalent in booking currency.</small>
        </div>
        <div v-if="data.dispute_fee_minor" class="cost-allocation"><div><span>Additional Stripe dispute fees</span><strong>{{settled(data.dispute_fee_minor)}}</strong></div><p>{{data.cost.payer==='provider'?'Charged to your wallet.':data.cost.payer==='mixed'?'Allocated using each payment’s fee payer.':'Covered by Bookboll.'}} Updated from Stripe’s dispute balance transactions, including any fee returns.</p></div>
        <details v-if="data.complete_charge_access" class="cost-breakdown" :open="data.scope==='checkout'">
          <summary>{{data.scope==='checkout'?'What makes up this fee':'Whole online payment fee'}} · {{settled(data.cost.stripe_fee_minor)}}<EstimatedAmount :minor="data.cost.stripe_fee_minor" :quote="quote"/></summary>
          <p>{{data.scope==='checkout'?'The amounts below are included in the Stripe fee above. They are not extra charges.':'The allocated fee above is included in this total.'}}</p>
          <dl>
            <template v-if="data.breakdown_verified"><div v-for="(fee,i) in data.cost.fee_details" :key="i"><dt>{{fee.description||'Stripe fee'}}</dt><dd>{{settled(fee.amount)}}<EstimatedAmount :minor="fee.amount" :quote="quote"/></dd></div></template>
            <p v-else>Stripe has not supplied a complete itemized breakdown yet.</p>
            <div class="cost-total"><dt>Total original processing fees</dt><dd>{{settled(data.cost.stripe_fee_minor)}}<EstimatedAmount :minor="data.cost.stripe_fee_minor" :quote="quote"/></dd></div>
          </dl>
          <small>Any tax listed above is included in this total.</small>
        </details>
        <div class="cost-document">
          <h4><FileText :size="17"/> Payment fee statement</h4>
          <p>A breakdown of {{data.scope==='checkout'?'this online payment and its total processing fee':membership?'this membership’s processing fee':'this booking’s allocated processing fee'}} with Stripe source records. Prepared by Bookboll; not a Stripe-issued receipt or tax invoice.</p>
          <div class="cost-actions"><button class="btn" :disabled="!!busy" @click="download('pdf')"><Download :size="15"/> {{busy==='pdf'?'Downloading…':'Download statement (PDF)'}}</button><button class="cost-text-button" :disabled="!!busy" @click="download('csv')">Statement data (CSV)</button></div>
        </div>
        <div class="cost-document">
          <h4><ShieldCheck :size="17"/> Stripe fee report</h4>
          <p role="status">{{data.report.message}}</p>
          <div class="cost-actions">
            <button v-if="data.report.status==='ready'" class="btn" :disabled="!!busy" @click="download('report')"><Download :size="15"/> Download Stripe report extract (CSV)</button>
            <button v-else-if="data.report.status!=='restricted'" class="btn" :disabled="!!busy||!canCheck" @click="report"><RefreshCw v-if="data.report.status!=='not_requested'" :size="15"/><Download v-else :size="15"/> {{busy==='report'?'Checking Stripe…':data.report.status==='not_requested'?'Get Stripe fee report':'Check report availability'}}</button>
          </div>
          <small v-if="data.report.status==='ready'">Only rows for this charge are included. The export escapes spreadsheet formulas; Stripe amounts are unchanged. This extract is not an invoice.</small>
          <small v-else-if="data.report.checked_at&&!canCheck&&data.report.status!=='restricted'">Last checked {{new Date(data.report.checked_at).toLocaleString()}}. {{data.report.status==='pending'?'You can check again shortly.':'You can check again in one hour.'}}</small>
        </div>
        <details class="cost-references"><summary>Source references &amp; official invoices</summary>
          <dl><div><dt>Stripe charge</dt><dd>{{data.cost.charge_id}}</dd></div><div><dt>Stripe balance transaction</dt><dd>{{data.cost.balance_transaction_id}}</dd></div><div><dt>Verified from Stripe</dt><dd>{{new Date(data.cost.verified_at).toLocaleString()}}</dd></div></dl>
          <p>{{data.allocation}}</p>
          <p>Stripe-issued fee invoices cover the Bookboll account’s billing period. They are separate from customer receipts and may include other businesses’ payments.</p>
          <div class="cost-actions"><a v-if="data.stripe_payment_url" :href="data.stripe_payment_url" target="_blank" rel="noopener noreferrer">View charge in Stripe <ExternalLink :size="13"/></a><a v-if="data.stripe_invoices_url" :href="data.stripe_invoices_url" target="_blank" rel="noopener noreferrer">Stripe invoice history <ExternalLink :size="13"/></a><a href="https://docs.stripe.com/reports/all-fees" target="_blank" rel="noopener noreferrer">About Stripe fee documents <ExternalLink :size="13"/></a></div>
        </details>
      </template>
    </template>
  </section>
</template>
<style scoped>
.stripe-cost{border:1px solid var(--border);border-radius:10px;padding:20px;background:var(--surface);text-align:left;font-size:13px}.cost-heading,.stripe-cost h4,.cost-actions,.cost-actions a{display:flex;align-items:center;gap:9px}.cost-heading{color:var(--text);margin-bottom:18px}.stripe-cost h3{font-size:16px;margin:0}.stripe-cost h4{font-size:13px;margin:0 0 7px}.stripe-cost p,.stripe-cost small{font-size:12px;line-height:1.65;color:var(--text-muted);margin:7px 0}.stripe-cost small{display:block}.cost-allocation{border-left:3px solid var(--brand,#2563eb);padding-left:14px;margin-bottom:22px}.cost-allocation>div{display:flex;align-items:center;justify-content:space-between;gap:14px}.cost-allocation strong{font-size:21px;white-space:nowrap;font-variant-numeric:tabular-nums}.cost-breakdown summary{cursor:pointer;font-weight:600;line-height:1.5;padding:10px 0}.cost-breakdown dl{margin:10px 0 3px}.stripe-cost dl>div{display:flex;gap:20px;justify-content:space-between;padding:9px 0;border-bottom:1px solid var(--border)}.stripe-cost dt{color:var(--text-muted)}.stripe-cost dd{margin:0;text-align:right;font-variant-numeric:tabular-nums;overflow-wrap:anywhere;max-width:65%}.stripe-cost .cost-total{border-top:1px solid var(--border);border-bottom:0;font-weight:700}.stripe-cost .cost-total dt{color:var(--text)}.cost-document{padding-top:19px;margin-top:18px;border-top:1px solid var(--border)}.cost-actions{flex-wrap:wrap;margin-top:12px;gap:12px}.cost-actions .btn{display:inline-flex;align-items:center;gap:7px;white-space:normal;text-align:left}.cost-text-button{border:0;background:transparent;color:var(--brand,#2563eb);font:inherit;padding:5px 0;cursor:pointer}.cost-text-button:disabled{opacity:.5;cursor:default}.cost-actions a{color:var(--brand,#2563eb);font-size:12px}.cost-references{margin-top:20px;padding-top:16px;border-top:1px solid var(--border)}.cost-references summary{font-size:12px;color:var(--text-muted);cursor:pointer}.cost-references dl{font-size:11px}.stripe-cost .cost-error{color:var(--danger,#c53030)}@media(max-width:600px){.stripe-cost{padding:15px}.cost-allocation>div{align-items:flex-start;flex-direction:column;gap:5px}.stripe-cost dd{max-width:58%}}
</style>
