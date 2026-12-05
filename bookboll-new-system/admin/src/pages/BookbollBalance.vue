<script setup>
import CompanyPayoutBanks from '../components/CompanyPayoutBanks.vue'
import EstimatedAmount from '../components/EstimatedAmount.vue'
import { ref, computed, watch, onMounted, onUnmounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Landmark, ArrowUpRight, ArrowDownLeft, RefreshCw, LockKeyhole, FlaskConical, X, Download, Search, ChevronRight, Clock3, CircleCheck, Info, ExternalLink } from 'lucide-vue-next'
import { apiFetch, apiBaseUrl, getAdminToken } from '../lib/api.js'
import { dialogFocus as vDialogFocus } from '../lib/dialogFocus.js'
import { walletMoney } from '../lib/walletDirectory.js'
import { earningsQuote } from '../lib/settlementEstimates.js'
import TransactionCustomer from '../components/TransactionCustomer.vue'
import RecordLinks from '../components/RecordLinks.vue'

const route=useRoute(), router=useRouter()
const mode=ref('recorded'), tab=ref('earnings'), data=ref(null), result=ref(null), error=ref(''), message=ref(''), busy=ref(false), loading=ref(false)
const filters=ref({search:'',from:'',to:'',channel:'',status:'',page:1})
const selected=ref(null), transfer=ref(null), formOpen=ref(false), amount=ref(''), notes=ref(''), confirmed=ref(false), returnAmount=ref('')
const simulation=computed(()=>mode.value==='simulation'), testing=computed(()=>mode.value!=='recorded'), balances=computed(()=>data.value?.balances||{}), rows=computed(()=>result.value?.data||[])
const banksOpen = ref(false)
const recipientPicker = ref(false), recipients = ref([]), nextRecipientPage = ref(null)
const recipientId = ref(null), recipientError = ref('')
const selectedQuote = computed(() => earningsQuote(selected.value))
const cancelReason=ref(''),cancelConfirmed=ref(false)
const transferSimulation=computed(()=>transfer.value?.mode==='simulation')
const money=v=>v==null?'—':new Intl.NumberFormat('en-AU',{style:'currency',currency:'AUD',currencyDisplay:'code'}).format(Number(v)/100)
const signed=v=>v==null?'—':`${Number(v)>0?'+':''}${money(v)}`
const date=v=>v?new Date(v).toLocaleString(undefined,{dateStyle:'medium',timeStyle:'short'}):'—'
const statuses={quoted:'Ready to review',processing:'Processing',sent:'Sent by Wise',failed:'Failed',cancelled:'Cancelled',bounced_back:'Return pending',refunded:'Funds returned',needs_review:'Needs review'}
const status=(t,isSimulation=simulation.value)=>isSimulation&&t.status==='sent'?'Simulated sent':(t.funding_action==='authorize'?'Approve funding in Wise':t.funding_action==='review'?'Awaiting funding in Wise':statuses[t.status]||t.status)
async function call(path,opts){const r=await apiFetch('/admin/bookboll-balance'+path,opts);if(!r.success)throw Error(Object.values(r.errors||{}).flat()[0]||r.message);return r.data}
let request=0
async function load(){const seq=++request;loading.value=true;try{
 const [summary,list]=await Promise.all([call('',{query:{mode:mode.value}}),call('/'+(tab.value==='cash'?'activity':tab.value),{query:{...filters.value,mode:mode.value}})])
 if(seq===request){data.value=summary;result.value=list.entries;error.value=''}
}catch(e){if(seq===request)error.value=e.message}finally{if(seq===request)loading.value=false}}
async function action(fn){if(busy.value)return;busy.value=true;error.value='';message.value='';try{await fn()}catch(e){error.value=e.message}finally{busy.value=false}}
async function startSimulation(){await action(async()=>{await call('/simulation',{method:'POST'});data.value=null;result.value=null;mode.value='simulation';tab.value='cash';selected.value=null;transfer.value=null;filters.value={search:'',from:'',to:'',channel:'',status:'',page:1};await router.replace({query:{}});await load()})}
async function startSandbox(id = null) {
  await action(async () => {
    try {
      await call('/sandbox', { method:'POST', body:id ? { recipient_id:id } : {} })
    } catch (e) {
      if (!recipientPicker.value) throw e
      recipientError.value = e.message
      return
    }
    recipientPicker.value=false
    data.value=null; result.value=null; mode.value='wise_sandbox'; tab.value='cash'
    filters.value={search:'',from:'',to:'',channel:'',status:'',page:1}
    await load()
  })
}
async function listRecipients(more = false) {
  if (busy.value) return
  if (!more) {
    recipients.value=[]; recipientId.value=null; nextRecipientPage.value=null
  }
  recipientPicker.value=true; recipientError.value=''; busy.value=true
  try {
    const page=await call('/sandbox-recipients',{query:more?{seek:nextRecipientPage.value}:{}})
    recipients.value=[...recipients.value,...page.recipients]
    nextRecipientPage.value=page.next
  } catch(e) { recipientError.value=e.message }
  finally { busy.value=false }
}
async function transferToBank(bankId) {
  banksOpen.value = false
  mode.value = 'wise_sandbox'
  tab.value = 'transfers'
  selected.value = null
  transfer.value = null
  data.value = null
  result.value = null
  filters.value = {search:'', from:'', to:'', channel:'', status:'', page:1}
  await load()
  if (data.value?.bank?.saved_bank_id === bankId) openForm()
  else if (!error.value) error.value = 'The receiving bank changed. Choose the recipient again.'
}
function closeRecipients() { if(!busy.value) recipientPicker.value=false }
async function cancelTransfer(){await action(async()=>{transfer.value=await call(`/transfers/${transfer.value.transfer.id}/cancel`,{method:'POST',body:{notes:cancelReason.value,confirmed:cancelConfirmed.value}});cancelConfirmed.value=false;await load()})}
async function refreshTransfer(){await action(async()=>{transfer.value=await call(`/transfers/${transfer.value.transfer.id}/refresh`,{method:'POST'});await load()})}
async function recorded(){mode.value='recorded';tab.value='earnings';selected.value=null;transfer.value=null;result.value=null;data.value=null;filters.value={search:'',from:'',to:'',channel:'',status:'',page:1};await load()}
async function sandboxHistory() {
  mode.value='wise_sandbox'; tab.value='transfers'; selected.value=null; transfer.value=null
  data.value=null; result.value=null; filters.value={search:'',from:'',to:'',channel:'',status:'',page:1}
  await load()
}
function changeTab(value){if(loading.value||busy.value)return;tab.value=value;result.value=null;selected.value=null;transfer.value=null;filters.value.page=1;load()}
function clearFilters(){filters.value={search:'',from:'',to:'',channel:'',status:'',page:1};load()}
function openForm(){amount.value='';notes.value='';confirmed.value=false;transfer.value=null;formOpen.value=true}
function close(){if(!busy.value){selected.value=null;transfer.value=null;formOpen.value=false;router.replace({query:{}})}}
async function quote(){await action(async()=>{
 transferAnswers.value={};detailsChanged.value=false
 if(!/^\d+(\.\d{1,2})?$/.test(amount.value))throw Error('Enter an amount with up to two decimal places.')
 transfer.value=await call('/quotes',{method:'POST',body:{mode:mode.value,amount_minor:Math.round(Number(amount.value)*100),notes:notes.value,bank_id:data.value?.bank?.saved_bank_id}});formOpen.value=false;confirmed.value=false
})}
const transferAnswers = ref({})
const detailsChanged = ref(false)
function savedAnswer(field) { return transfer.value?.transfer_values?.[field.key.replace(/^details\./, '')] ?? '' }
function answer(field) { return transferAnswers.value[field.key] ?? savedAnswer(field) }
function editAnswer(field, value) {
  transferAnswers.value[field.key] = value
  detailsChanged.value = true
  confirmed.value = false
}
const incompleteDetails = computed(() => transfer.value?.transfer_fields?.some(field => field.required && !answer(field)))
async function applyDetails() {
  await action(async () => {
    const fields = Object.fromEntries(transfer.value.transfer_fields.map(field => [field.key, answer(field)]))
    transfer.value = await call('/transfers/' + transfer.value.transfer.id + '/details', {
      method: 'POST', body: {fingerprint: transfer.value.fingerprint, fields},
    })
    transferAnswers.value = {}
    confirmed.value = false
    detailsChanged.value = false
  })
}
async function submit() {
  await action(async () => {
    const id = transfer.value.transfer.id
    try {
      transfer.value = await call('/transfers/' + id + '/submit', {method:'POST',body:{
        fingerprint:transfer.value.fingerprint, confirmed:confirmed.value,
      }})
    } catch (submissionError) {
      confirmed.value = false
      // Wise can create the transfer before funding requires additional authorization.
      try {
        transfer.value = await call('/transfers/' + id)
      } catch {
        transfer.value = null
        tab.value = 'transfers'
        filters.value.page = 1
      }
      await load()
      throw submissionError
    }
    message.value = transfer.value.transfer.funding_action === 'authorize' ? 'Wise created the transfer. Open it in Wise to review funding.' : 'Test transfer reserved.'
    await load()
  })
}
async function openTransfer(id){if(loading.value)return;transferAnswers.value={};detailsChanged.value=false;await action(async()=>{transfer.value=await call('/transfers/'+id);selected.value=null;confirmed.value=false;cancelReason.value='';cancelConfirmed.value=false;returnAmount.value=((transfer.value.transfer.debit_minor-transfer.value.transfer.fee_minor)/100).toFixed(2)})}
async function simulateStatus(value){await action(async()=>{
 const payload={status:value};if(value==='refunded'){if(!/^\d+(\.\d{1,2})?$/.test(returnAmount.value))throw Error('Enter the returned amount.');payload.returned_minor=Math.round(Number(returnAmount.value)*100)}
 transfer.value=await call(`/transfers/${transfer.value.transfer.id}/simulate`,{method:'POST',body:payload});if(value==='bounced_back')returnAmount.value=((transfer.value.transfer.debit_minor-transfer.value.transfer.fee_minor)/100).toFixed(2);await load()
})}
async function receipt(){await action(async()=>{
 const r=await fetch(`${apiBaseUrl()}/admin/bookboll-balance/transfers/${transfer.value.transfer.id}/receipt`,{headers:{Authorization:`Bearer ${getAdminToken()}`}})
 if(!r.ok)throw Error('The receipt is not available yet. Refresh and try again.')
 const url=URL.createObjectURL(await r.blob()), a=document.createElement('a');a.href=url;a.download=`${transferSimulation.value?'SIMULATION':'wise-sandbox'}-transfer-${transfer.value.transfer.id}.pdf`;a.click();setTimeout(()=>URL.revokeObjectURL(url),1000)
})}
function csv(){const escape=v=>`"${String(v??'').replace(/^[=+@-]/,"'$&").replaceAll('"','""')}"`;const lines=[['Date','Description','Reference','AUD amount','Status'],...rows.value.map(r=>[date(r.created_at),r.description||'Company bank transfer',r.payment_ref||r.external_id||r.id,(r.amount_minor??r.debit_minor)==null?'':((r.amount_minor??-r.debit_minor)/100).toFixed(2),r.state||statuses[r.status]||'Recorded'])];const url=URL.createObjectURL(new Blob([lines.map(x=>x.map(escape).join(',')).join('\r\n')],{type:'text/csv;charset=utf-8;'}));const a=document.createElement('a');a.href=url;a.download=`bookboll-${mode.value}-${tab.value}-page-${filters.value.page}.csv`;a.click();setTimeout(()=>URL.revokeObjectURL(url),1000)}
let earningRequest = 0
async function openLinked() {
 const id = route.query.payment
 const version = ++earningRequest
 if (!id) return
 selected.value = null
 try {
   const data = await call('/earnings/'+id)
   if (version===earningRequest && route.query.payment===id) selected.value=data.entry
 } catch(e) { if(version===earningRequest) error.value=e.message }
}
watch(()=>route.query.payment,openLinked)
let timer
onMounted(async()=>{await load();await openLinked();timer=setInterval(()=>{if(!document.hidden&&!busy.value&&!transfer.value&&!formOpen.value&&!banksOpen.value&&!recipientPicker.value)load()},30000)})
onUnmounted(()=>clearInterval(timer))
</script>

<template><div class="page treasury-page">
 <header class="treasury-heading"><div><h1>Bookboll balance</h1><p>Bookboll earnings and bank transfers in AUD.</p></div><div class="treasury-actions"><router-link class="btn" to="/payment-setup">Provider wallets <ArrowUpRight :size="15"/></router-link><button class="btn" :disabled="loading||busy" @click="load"><RefreshCw :size="15"/> Refresh</button></div></header>
 <div v-if="data?.can_simulate && (testing || route.query.diagnostics==='transfers')" class="treasury-lock"><FlaskConical :size="17"/><span>{{simulation?'Transfer simulation':testing?'Wise sandbox · test funds':'Transfer diagnostics'}}</span><button v-if="data?.can_simulate&&!testing" class="btn" @click="startSimulation" :disabled="busy"><FlaskConical :size="15"/> Open transfer simulation</button><button v-if="data?.wise_sandbox_configured&&data?.wise_sandbox_has_destination&&!testing" class="btn" @click="startSandbox()" :disabled="busy">Open transfer preview</button><button v-if="route.query.diagnostics==='transfers' && data?.wise_sandbox_configured&&!simulation" class="btn" :disabled="busy" @click="listRecipients()">Choose Wise test bank</button><button v-if="testing" class="btn" @click="recorded" :disabled="busy">Back to recorded payments</button></div>
 <p v-if="error" role="alert" class="treasury-error">{{error}}</p><p v-if="message" role="status" class="treasury-message">{{message}}</p>
 <template v-if="data">
 <section class="treasury-summary" aria-label="Bookboll balance summary">
  <div class="treasury-available"><span>{{testing?(simulation?'Simulation balance':'Wise sandbox test balance'):'Available to transfer'}}</span><strong>{{money(balances.available_minor)}}</strong><small>{{simulation?'Simulated AUD funds':testing?'AUD test funds':'Bookboll’s reconciled share after reserves and transfers'}}</small><small v-if="!testing && balances.adjustment_hold_minor">{{money(balances.adjustment_hold_minor)}} held for refund or adjustment review</small><button class="btn btn-primary" :disabled="busy || (testing ? balances.available_minor<=0 || !data.bank : !data.can_simulate || !data.wise_sandbox_configured)" :title="testing ? undefined : data.can_simulate && data.wise_sandbox_configured ? 'Select a bank to test with sandbox funds.' : 'Live bank transfers are unavailable.'" @click="testing ? openForm() : banksOpen=true"><ArrowUpRight :size="16"/> {{testing || (data.can_simulate && data.wise_sandbox_configured) ? 'Test bank transfer' : 'Transfer to bank'}}</button></div>
  <div class="treasury-metric"><span><Clock3 :size="15"/> Awaiting reconciliation</span><strong>{{money(balances.awaiting_minor)}}</strong><small>Stripe earnings not yet matched to Wise cash</small></div>
  <div class="treasury-metric"><span>Transfers in progress</span><strong>{{money(balances.reserved_minor)}}</strong><small>Reserved and unavailable for another transfer</small></div>
  <div class="treasury-metric"><span>{{simulation?'Simulated transfers sent':'Transferred to bank'}}</span><strong>{{money(balances.sent_minor)}}</strong><small>Bank receipt is confirmed separately</small></div>
 </section>
 <section class="treasury-context treasury-bank" aria-label="Bank transfer recipient">
  <Landmark :size="20" aria-hidden="true"/>
  <div><strong>{{ testing ? 'Sandbox recipient' : 'Bank transfer recipient' }}</strong>
   <span v-if="data.bank">{{data.bank.bank_name}} · ending {{data.bank.last4}} · {{data.bank.holder}}</span>
   <span v-else>Add a personal or business bank account to receive a transfer.</span>
  </div>
  <button class="btn" :class="{'btn-primary':!data.bank}" @click="banksOpen=true">{{data.bank?'Manage recipients':'Add payout bank'}}</button>
  <small v-if="data.can_simulate && !data.wise_sandbox_configured">Wise sandbox connection required for test transfers.</small><small>Updated {{date(data.checked_at)}}</small>
 </section>
 <div v-if="!testing&&(balances.pending_evidence_count||balances.review_count||balances.offline_debt_count)" class="treasury-attention"><Info :size="16"/><span><template v-if="balances.pending_evidence_count">{{balances.pending_evidence_count}} payments await Stripe evidence. </template><template v-if="balances.review_count">{{balances.review_count}} refunds or adjustments need reconciliation. </template><template v-if="balances.offline_debt_count">Offline wallet fees are excluded from available cash until collected. </template><router-link to="/payments">View payments</router-link></span></div>
 <button v-if="!testing && tab==='transfers' && data.can_simulate" type="button" class="btn" @click="sandboxHistory">View sandbox transfers</button>
 <nav class="treasury-tabs" aria-label="Balance sections"><button v-if="!testing" :disabled="loading||busy" :aria-current="tab==='earnings'?'page':undefined" @click="changeTab('earnings')">Earnings</button><button :disabled="loading||busy" :aria-current="tab==='cash'?'page':undefined" @click="changeTab('cash')">Cash activity</button><button :disabled="loading||busy" :aria-current="tab==='transfers'?'page':undefined" @click="changeTab('transfers')">Bank transfers</button></nav>
 <section class="treasury-statement">
 <form class="treasury-filters" @submit.prevent="filters.page=1;load()"><label class="treasury-search">Search<input v-model="filters.search" placeholder="Payment, booking or reference"/></label><label>From<input v-model="filters.from" type="date"/></label><label>To<input v-model="filters.to" type="date" :min="filters.from"/></label><label v-if="tab==='earnings'">Source<select v-model="filters.channel"><option value="">All sources</option><option value="marketplace">Marketplace</option><option value="site">Own website</option></select></label><label v-if="tab==='transfers'">Status<select v-model="filters.status"><option value="">All statuses</option><option v-for="(label,key) in statuses" :key="key" :value="key">{{label}}</option></select></label><button class="btn" :disabled="loading"><Search :size="15"/> Search</button><button type="button" class="btn" @click="clearFilters">Reset</button></form>
 <div class="treasury-table-heading"><p>{{tab==='earnings'?'Bookboll’s share of recorded payments':tab==='cash'?(mode==='wise_sandbox'?'Transfer preview activity':'Money in and out of the company balance'):'Transfers from Bookboll to saved recipients'}}<small>{{tab==='earnings'?'Uses actual Stripe settlement amounts. Provider earnings are excluded.':simulation?'Simulation only. The AUD 2 test fee is not a Wise quote.':'Only reconciled cash appears here.'}}</small></p><button class="btn" :disabled="!rows.length" @click="csv"><Download :size="14"/> Export page</button></div>
 <div class="treasury-table" :aria-busy="loading"><table><thead><tr><th>Date</th><th>{{tab==='transfers'?'Transfer':'Transaction'}}</th><th>Status</th><th class="number">{{tab==='earnings'?'Bookboll net (AUD)':tab==='transfers'?'Total debit (AUD)':'Amount (AUD)'}}</th><th v-if="tab==='cash'" class="number">Balance (AUD)</th><th><span class="sr-only">Details</span></th></tr></thead><tbody>
 <tr v-for="row in rows" :key="row.id"><td>{{date(row.created_at)}}</td><td><strong>{{row.description||(simulation?'Simulated bank transfer':'Company bank transfer')}}</strong><small v-if="tab==='earnings'">{{row.booking_ref||row.payment_ref}}<br>{{row.listing_name}}</small><small v-else>{{row.external_id||`Reference ${row.id}`}}</small></td><td><span class="treasury-status" :class="row.status||(tab==='earnings'?'pending':'recorded')">{{row.state||(tab==='transfers'?status(row):'Recorded')}}</span></td><td class="number" :class="{positive:row.amount_minor>0}">{{tab==='transfers'?money(row.debit_minor):signed(row.amount_minor)}}<EstimatedAmount v-if="tab==='earnings'" :minor="row.amount_minor" :quote="earningsQuote(row)" :recorded-minor="row.original_earnings_minor"/><small v-if="tab==='transfers'">Includes {{money(row.fee_minor)}} fee</small></td><td v-if="tab==='cash'" class="number">{{money(row.balance_after_minor)}}</td><td><button v-if="tab==='transfers'||row.transfer_id" class="btn" :disabled="loading||busy" @click="openTransfer(row.transfer_id||row.id)">Details <ChevronRight :size="14"/></button><button v-else class="btn" :disabled="loading||busy" @click="tab==='earnings'?router.push({query:{payment:row.payment_id}}):selected=row">Details <ChevronRight :size="14"/></button></td></tr>
 <tr v-if="!rows.length"><td colspan="6" class="treasury-empty"><Landmark :size="26"/><h3>{{loading?'Loading records…':tab==='earnings'?'No matching earnings':tab==='transfers'?'No bank transfers yet':'No reconciled cash activity yet'}}</h3><p>{{tab==='cash'&&!simulation?'Stripe payments remain in Earnings until matched to money received in Wise.':simulation?'Create a test transfer to try fees, statuses and receipts.':'Try another date range or search. Earlier payment records are available in Payments.'}}</p></td></tr>
 </tbody></table></div><footer class="treasury-pagination"><span>{{result?.total||0}} records · Page {{result?.current_page||1}} of {{result?.last_page||1}}</span><div><button class="btn" :disabled="loading||filters.page<=1" @click="filters.page--;load()">Previous</button><button class="btn" :disabled="loading||filters.page>=(result?.last_page||1)" @click="filters.page++;load()">Next</button></div></footer>
 </section><p class="treasury-footnote">Provider funds and company funds are separate records. Bank transfers reduce cash; they do not reduce the earnings already recorded.</p>
 </template><p v-else-if="loading" role="status">Loading Bookboll balance…</p>

 <div v-if="recipientPicker" class="modal-backdrop" @click.self="closeRecipients">
  <section class="modal treasury-dialog" v-dialog-focus="closeRecipients" role="dialog" aria-modal="true" aria-labelledby="wise-recipient-title">
   <header class="modal-header"><div><h2 id="wise-recipient-title">Choose a Wise test bank</h2><p>External AUD recipients in the connected Wise sandbox.</p></div><button class="btn" aria-label="Close" :disabled="busy" @click="closeRecipients"><X :size="18"/></button></header>
   <div class="modal-body">
    <p v-if="recipientError" role="alert">{{recipientError}} <button class="btn" :disabled="busy" @click="listRecipients(!!nextRecipientPage)">Retry</button></p>
    <label v-if="recipients.length">Test bank<select v-model="recipientId" :disabled="busy"><option :value="null" disabled>Choose a recipient</option><option v-for="r in recipients" :key="r.id" :value="r.id">{{r.holder}} · {{r.last4?'ending '+r.last4:'Recipient #'+r.id}}</option></select></label>
    <p v-else-if="!recipientError" role="status">{{busy?'Loading Wise recipients…':'No eligible bank accounts on this page.'}}</p>
    <button v-if="nextRecipientPage" class="btn" :disabled="busy" @click="listRecipients(true)">Load more banks</button>
   </div>
   <footer class="modal-footer"><button class="btn" :disabled="busy" @click="closeRecipients">Cancel</button><button class="btn btn-primary" :disabled="busy||!recipientId" @click="startSandbox(recipientId)">Use test bank</button></footer>
  </section>
 </div>
 <CompanyPayoutBanks v-if="banksOpen" :request="call" :sandbox="data?.can_simulate && data?.wise_sandbox_configured" @transfer="transferToBank" @close="banksOpen=false" @changed="load"/>
 <div v-if="selected" class="modal-backdrop" @click.self="close"><section class="modal treasury-dialog" v-dialog-focus="close" role="dialog" aria-modal="true" aria-labelledby="treasury-detail-title"><header class="modal-header"><div><h2 id="treasury-detail-title">{{selected.description}}</h2><p>{{selected.booking_ref||'Company cash record'}}</p></div><button class="btn" aria-label="Close details" @click="close"><X :size="18"/></button></header><div class="modal-body">
 <div class="treasury-detail-amount"><span>{{tab==='earnings'?'Bookboll net earnings':'Cash movement'}}</span><strong>{{signed(selected.amount_minor)}}<EstimatedAmount :minor="selected.amount_minor" :quote="selectedQuote" :recorded-minor="selected.original_earnings_minor"/></strong><small>{{selected.state||'Recorded'}}</small></div>
 <dl v-if="selected.payment_id" class="treasury-breakdown"><dt>Customer payment settled</dt><dd>{{money(selected.gross_minor)}}<EstimatedAmount :minor="selected.gross_minor" :quote="selectedQuote" :recorded-minor="selected.original_minor"/></dd><dt>Bookboll commission</dt><dd>{{money(selected.commission_minor)}}<EstimatedAmount :minor="selected.commission_minor" :quote="selectedQuote" :recorded-minor="selected.original_commission_minor"/></dd><dt>Stripe processing cost</dt><dd>{{money(selected.stripe_fee_minor)}}<EstimatedAmount :minor="selected.stripe_fee_minor" :quote="selectedQuote" :allocated-minor="selected.original_processing_minor"/><small>Paid by {{selected.fee_payer==='provider'?'provider':'Bookboll'}}</small></dd><dt>Provider online share before refunds</dt><dd>{{money(selected.provider_share_minor)}}<EstimatedAmount :minor="selected.provider_share_minor" :quote="selectedQuote" :allocated-minor="selected.original_provider_share_minor"/></dd><template v-if="selected.adjustment_minor"><dt>Bookboll refund adjustment</dt><dd>{{signed(selected.adjustment_minor)}}<EstimatedAmount :minor="selected.adjustment_minor" :quote="selectedQuote"/></dd></template><dt>Original payment</dt><dd>{{walletMoney(selected.original_minor,selected.original_currency,selected.original_factor)}}</dd><dt>Stripe conversion rate</dt><dd>{{selected.exchange_rate??(selected.original_currency==='AUD'?'Same currency':'Awaiting Stripe evidence')}}</dd><dt>Stripe balance transaction</dt><dd class="treasury-reference">{{selected.stripe_transaction||'Awaiting evidence'}}</dd><dt>Payment reference</dt><dd>{{selected.payment_ref}}</dd></dl>
 <p v-if="selected.payment_id" class="treasury-explanation">This is an earnings record, not confirmation that money reached Wise. Refunds and adjustments must be reconciled before funds become available.</p>
 <TransactionCustomer :record="selected.records" @navigate="selected=null"/>
 <RecordLinks v-if="selected.payment_id" :booking-id="selected.booking_id" :booking-ref="selected.booking_ref" :payment-id="selected.payment_id" current="treasury" @navigate="selected=null"/>
 <dl v-else-if="selected.type==='wise_deposit_share'" class="treasury-breakdown"><dt>Wise deposit reference</dt><dd>{{selected.metadata.wise_reference}}</dd><dt>Stripe payout</dt><dd>{{selected.metadata.stripe_payout}}</dd><dt>Bookboll share</dt><dd>{{signed(selected.amount_minor)}}</dd><dt>Provider share in this payment</dt><dd>{{money(selected.metadata.provider_share_minor)}}</dd></dl><template v-else-if="['system_fee_collection','system_fee_reversal'].includes(selected.type)"><p>{{selected.type==='system_fee_collection'?'System fee collected from the provider’s reconciled funds.':'Voided system fee returned to the provider’s wallet.'}}</p><dl class="treasury-breakdown"><dt>System fee reference</dt><dd>#{{selected.metadata.system_fee_debt_id}}</dd><dt>Wallet entry</dt><dd>#{{selected.metadata.provider_entry_id}}</dd></dl><router-link class="btn" :to="{path:'/payment-setup',query:{business:selected.metadata.business_id}}">Open provider wallet</router-link><router-link class="btn" :to="{path:'/payments',query:{payment:selected.payment_id}}">View funding payment</router-link></template><template v-else-if="selected.type==='stripe_dispute_fee'"><p>{{selected.amount_minor<0?'Stripe dispute fee covered by Bookboll.':'Stripe returned this dispute fee to Bookboll.'}}</p><dl class="treasury-breakdown"><dt>Dispute</dt><dd>{{selected.metadata.dispute_fee_id}}</dd><dt>Amount</dt><dd>{{signed(selected.amount_minor)}}</dd></dl><router-link class="btn" :to="{path:'/payments',query:{payment:selected.payment_id}}">View payment</router-link></template><template v-else-if="selected.type==='provider_payout_return'"><p>Wise returned this provider payout to the shared transfer balance. The same amount was credited to the provider’s wallet; it is not Bookboll revenue.</p><router-link class="btn" :to="{path:'/payment-setup',query:{business:selected.metadata.business_id}}">Open provider wallet</router-link></template><template v-else-if="selected.type==='provider_payout_test'"><p>Provider payout from the shared transfer balance. Bookboll’s earnings are recorded separately.</p><dl class="treasury-breakdown"><dt>Provider receives</dt><dd>{{money(selected.metadata.recipient_minor)}}</dd><dt>Wise fee</dt><dd>{{money(selected.metadata.wise_fee_minor)}}</dd><dt>Wise transfer</dt><dd>{{selected.metadata.wise_transfer_id}}</dd></dl><router-link class="btn" :to="{path:'/payment-setup',query:{business:selected.metadata.business_id}}">Open provider wallet</router-link></template><p v-else>{{testing?'This record contains test funds only.':'Reconciled company cash record.'}}</p>
 </div><footer class="modal-footer"><button class="btn" @click="close">Close</button></footer></section></div>

 <div v-if="formOpen" class="modal-backdrop" @click.self="close"><form class="modal treasury-dialog" v-dialog-focus="close" role="dialog" aria-modal="true" aria-labelledby="treasury-form-title" @submit.prevent="quote"><header class="modal-header"><div><h2 id="treasury-form-title">Test bank transfer</h2><p>{{simulation?'Use simulated funds to review the transfer flow.':'Review the receiving bank and transfer amount.'}}</p></div><button type="button" class="btn" aria-label="Close transfer" @click="close"><X :size="18"/></button></header><div class="modal-body"><div class="treasury-destination"><Landmark :size="22"/><div><strong>{{data.bank.holder}}</strong><small>{{data.bank.bank_name}} · ending {{data.bank.last4}}</small></div></div><label>{{data.bank.currency === 'AUD' && !data.bank.wise_route ? 'Amount the bank receives (AUD)' : 'Total to debit from Bookboll (AUD)'}}<input v-model="amount" inputmode="decimal" placeholder="0.00" required autocomplete="off"/></label><p class="treasury-explanation">Available: {{money(balances.available_minor)}}. {{simulation?'A simulated AUD 2 fee will be added.':'Wise will quote the transfer fee before you confirm.'}} No real transfer will be created.</p><label>Reference or notes <span class="treasury-optional">Optional</span><textarea v-model="notes" maxlength="500" rows="3" placeholder="For example, November company earnings"/></label><p v-if="error" role="alert" class="treasury-error">{{error}}</p></div><footer class="modal-footer"><button type="button" class="btn" @click="close" :disabled="busy">Cancel</button><button class="btn btn-primary" :disabled="busy">Review test transfer</button></footer></form></div>

 <div v-if="transfer" class="modal-backdrop" @click.self="close"><section class="modal treasury-dialog" v-dialog-focus="close" role="dialog" aria-modal="true" aria-labelledby="treasury-transfer-title"><header class="modal-header"><div><h2 id="treasury-transfer-title">{{transfer.transfer.status==='quoted'?'Review test transfer':'Bank transfer details'}}</h2><p>Reference {{transfer.transfer.external_id||transfer.transfer.id}} · {{status(transfer.transfer,transferSimulation)}}</p></div><button class="btn" aria-label="Close transfer details" @click="close"><X :size="18"/></button></header><div class="modal-body"><div class="treasury-lock"><FlaskConical :size="17"/><span>{{transferSimulation?'Simulation · no money will be sent.':'Test transfer · no money will be sent.'}}</span></div><div class="treasury-destination"><Landmark :size="22"/><div><strong>{{transfer.bank.holder}}</strong><small>{{transfer.bank.bank_name}} · ending {{transfer.bank.last4}}</small></div></div><dl class="treasury-breakdown"><dt>Quoted recipient amount</dt><dd>{{walletMoney(transfer.transfer.target_minor,transfer.transfer.target_currency,transfer.target_factor)}}<small v-if="transfer.swift">SWIFT intermediary or receiving bank charges may reduce the amount credited.</small></dd><dt>{{transferSimulation?'Simulated transfer fee':'Wise transfer fee'}}</dt><dd>{{money(transfer.transfer.fee_minor)}}<small>{{transfer.fee_source}}</small></dd><template v-if="transfer.reported_target_minor != null && transfer.reported_target_minor !== transfer.transfer.target_minor"><dt>Wise transfer amount<small v-if="transfer.wise_status === 'incoming_payment_waiting'">Awaiting funding</small></dt><dd>{{walletMoney(transfer.reported_target_minor,transfer.transfer.target_currency,transfer.target_factor)}}</dd></template><dt>Exchange rate</dt><dd>1 AUD = {{Number(transfer.transfer.exchange_rate)}} {{transfer.transfer.target_currency}}</dd><dt class="treasury-total">Total from Bookboll balance</dt><dd class="treasury-total">{{money(transfer.transfer.debit_minor)}}</dd><template v-if="transfer.transfer.status==='refunded'"><dt>Actually returned</dt><dd>{{money(transfer.transfer.returned_minor)}}</dd><dt>Unreturned costs</dt><dd>{{money(transfer.transfer.debit_minor-transfer.transfer.returned_minor)}}</dd></template></dl><p v-if="transfer.transfer.notes" class="treasury-explanation">{{transfer.transfer.notes}}</p>
 <details v-if="transfer.transfer_fields?.length" :open="incompleteDetails || detailsChanged" class="treasury-cancel"><summary>Bank transfer details</summary>
 <label v-for="field in transfer.transfer_fields" :key="field.key">{{field.name}}{{field.required?'':' (optional)'}}
 <select v-if="field.valuesAllowed?.length" :value="answer(field)" @change="editAnswer(field,$event.target.value);field.refreshRequirementsOnChange && applyDetails()"><option value="">Select…</option><option v-for="item in field.valuesAllowed" :key="item.key" :value="item.key">{{item.name}}</option></select>
 <input v-else :value="answer(field)" :maxlength="field.maxLength || 512" :placeholder="field.example || ''" @input="editAnswer(field,$event.target.value)" @change="field.refreshRequirementsOnChange && applyDetails()"/></label>
 <button type="button" class="btn" :disabled="busy || !detailsChanged" @click="applyDetails">Apply transfer details</button></details>
 <template v-if="transfer.transfer.status==='quoted'"><p class="treasury-explanation">Quote expires {{date(transfer.transfer.expires_at)}}. The reviewed destination is saved with this transfer.</p><label class="treasury-check"><input type="checkbox" v-model="confirmed"/> I have checked the destination, amount and fee. This is a test transfer.</label></template>
 <ol v-else class="treasury-history"><li v-for="(event,i) in transfer.transfer.history" :key="i"><CircleCheck :size="14"/><span>{{status(event,transferSimulation)}}</span><time>{{date(event.at)}}</time></li></ol>
 <p v-if="transfer.transfer.status==='sent'" class="treasury-explanation">“Sent” does not confirm receipt by the destination bank. {{transferSimulation?'The test receipt is not proof of payment.':'Verify receipt separately against the bank statement.'}}</p>
 <p v-if="['needs_review','bounced_back'].includes(transfer.transfer.status)" role="status" class="treasury-explanation">This transfer needs attention. Money stays reserved or deducted until Wise confirms the return in its balance records.</p><p v-if="transfer.return_error" class="treasury-explanation">{{transfer.return_error}}</p><p v-if="transfer.transfer.status==='refunded'" class="treasury-explanation">The confirmed return has been added to this balance. Any amount not returned remains deducted. The original transfer stays in the history.</p><p v-if="transfer.transfer.status==='cancelled'" class="treasury-explanation">This transfer is cancelled. No money was sent and any reservation is released.</p><p v-if="transfer.cancel_requested_at" class="treasury-explanation">Cancellation requested {{date(transfer.cancel_requested_at)}} · {{transfer.cancel_reason}}</p>
 <details v-if="transfer.can_cancel" class="treasury-cancel"><summary>{{transfer.transfer.status==='quoted'?'Cancel this request':'Request cancellation from Wise'}}</summary><p>Wise may refuse if processing has started. Money is only released after cancellation or the returned amount is confirmed.</p><label>Reason<textarea v-model="cancelReason" maxlength="2000"/></label><label class="treasury-check"><input type="checkbox" v-model="cancelConfirmed"/> Request cancellation of this transfer.</label><button class="btn" :disabled="busy||!cancelConfirmed||cancelReason.trim().length<5" @click="cancelTransfer">Request cancellation</button></details><p v-else-if="transfer.wise_url&&!transfer.transfer.sent_at&&!['refunded','cancelled'].includes(transfer.transfer.status)" class="treasury-explanation">Refresh for cancellation options. If Wise has started processing, open the transfer in Wise to ask support whether it can be stopped.</p>
 <p v-if="transfer.transfer.funding_action" class="treasury-explanation">{{transfer.transfer.funding_action==='authorize'?'Wise requires account-holder authorization to fund this transfer.':'Wise is waiting for funding.'}} The amount is reserved. After reviewing the transfer in Wise, refresh its status here.</p>
 <a v-if="transfer.wise_url" :href="transfer.wise_url" target="_blank" rel="noopener noreferrer" :class="['btn',{'btn-primary':transfer.transfer.funding_action}]">{{transfer.transfer.funding_action?'Review funding in Wise':'Open transfer in Wise'}} <ExternalLink :size="14"/></a>
 <div v-if="transferSimulation&&['processing','sent','bounced_back'].includes(transfer.transfer.status)" class="treasury-test-controls"><strong>Test an outcome</strong><div v-if="transfer.transfer.status==='processing'"><button class="btn" :disabled="busy" @click="simulateStatus('sent')">Simulate sent</button><button class="btn" :disabled="busy" @click="simulateStatus('failed')">Simulate failed</button></div><button v-if="transfer.transfer.status==='sent'" class="btn" :disabled="busy" @click="simulateStatus('bounced_back')">Simulate bank return</button><div v-if="transfer.transfer.status==='bounced_back'"><label>Amount returned to Wise (AUD)<input v-model="returnAmount" inputmode="decimal"/></label><button class="btn" :disabled="busy" @click="simulateStatus('refunded')">Record simulated return</button></div></div>
 <p v-if="error" role="alert" class="treasury-error">{{error}}</p></div><footer class="modal-footer"><button class="btn" :disabled="busy" @click="close">Close</button><button v-if="!transferSimulation&&transfer.transfer.external_id" class="btn" @click="refreshTransfer" :disabled="busy">Refresh Wise status</button><button v-if="transfer.has_receipt" class="btn" @click="receipt" :disabled="busy"><Download :size="15"/> {{transferSimulation?'Test receipt':'Wise receipt'}}</button><button v-if="transfer.transfer.status==='quoted'" class="btn btn-primary" :disabled="!confirmed||busy||detailsChanged||incompleteDetails" @click="submit">Confirm test transfer</button></footer></section></div>
</div></template>
<style scoped src="./bookboll-balance.css"></style>
