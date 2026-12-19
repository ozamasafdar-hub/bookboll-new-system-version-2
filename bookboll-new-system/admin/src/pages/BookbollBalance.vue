<script setup>
import SaleContributions from '../components/SaleContributions.vue'
import WalletMovement from '../components/WalletMovement.vue'
import WalletTrace from '../components/WalletTrace.vue'
import RefundReceipt from '../components/RefundReceipt.vue'
import {refundTitle,refundReason} from '../lib/walletMovements.js'
import PayoutCheck from '../components/PayoutCheck.vue'
import {monthRange,bankReady} from '../lib/walletPeriods.js'
import TreasuryCreditOverview from '../components/TreasuryCreditOverview.vue'
import TreasuryCreditDetails from '../components/TreasuryCreditDetails.vue'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP } from '../lib/permissions.js'
import StatementSortButton from '../components/StatementSortButton.vue'
import WalletOverview from '../components/WalletOverview.vue'
import WalletDrawer from '../components/WalletDrawer.vue'
import PayoutRecipient from '../components/PayoutRecipient.vue'
import CompanyPayoutBanks from '../components/CompanyPayoutBanks.vue'
import WalletAmount from '../components/WalletAmount.vue'
import { ref, computed, watch, onMounted, onUnmounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Landmark, ArrowUpRight, ArrowDownLeft, RefreshCw, LockKeyhole, FlaskConical, X, Download, Search, ChevronRight, Clock3, CircleCheck, Info, ExternalLink } from 'lucide-vue-next'
import { apiFetch, apiBaseUrl, getAdminToken } from '../lib/api.js'
import { dialogFocus as vDialogFocus } from '../lib/dialogFocus.js'
import { walletMoney } from '../lib/walletDirectory.js'
import { walletEarningsQuote as earningsQuote, walletStatusTone } from '../lib/walletAmounts.js'
import TransactionCustomer from '../components/TransactionCustomer.vue'
import RecordLinks from '../components/RecordLinks.vue'
import HandoverReceiptDetails from '../components/HandoverReceiptDetails.vue'

const route=useRoute(), router=useRouter()
const {can}=useCurrentUser()
const statementPanel=ref(null)
const movementOptions={adjusted:'Adjusted payments',advance:'Provider advances',evidence:'Awaiting Stripe evidence'}
const adjusted=computed(()=>tab.value==='statement' && filters.value.movement==='adjusted')
const evidence=computed(()=>tab.value==='statement' && filters.value.movement==='evidence')
const reasonOptions=['Fully refunded','Partially refunded','Refund pending','Dispute lost','Dispute in progress','Dispute adjustment','Payment reversal']
const rowStatus=row=>adjusted.value ? row.adjustment_reason : row.refund_status||row.state
function switchMovement(movement){
 Object.assign(filters.value,{movement,status:'',page:1,sort:'date',direction:'desc'})
 result.value=null
 load()
}
function showMovements(movement,status=''){
 tab.value='statement'
 result.value=null
 filters.value={search:'',from:'',to:'',channel:'',status,movement,page:1}
 load()
 statementPanel.value?.scrollIntoView({block:'start'})
}

const mode=ref('recorded'), tab=ref('statement'), data=ref(null), result=ref(null), error=ref(''), message=ref(''), busy=ref(false), loading=ref(false)
const filters=ref({search:'',from:'',to:'',channel:'',status:'',page:1})
const selected=ref(null), transfer=ref(null), formOpen=ref(false), amount=ref(''), notes=ref(''), confirmed=ref(false), returnAmount=ref('')
const simulation=computed(()=>mode.value==='simulation'), testing=computed(()=>mode.value!=='recorded'), balances=computed(()=>data.value?.balances||{}), rows=computed(()=>result.value?.data||[])
const banksOpen = ref(false)
const bankRequest=(path,options)=>call(path,{timeout:30000,...options})
const bankAttempted = ref(false), bankFailure = ref('')
const historyMonth=ref(''),sentTotal=ref(null)
function selectMonth(){
 Object.assign(filters.value,monthRange(historyMonth.value),{page:1})
 load()
}
const readyToPay=computed(()=>bankAttempted.value && bankReady(data.value?.payout_review) && balances.value.available_minor>0)
async function reviewCompany(){
 if(testing.value)return openForm()
 if(!readyToPay.value)await checkBank()
 else banksOpen.value=true
}
async function checkBank(){
 await action(async()=>{
   const seq=++request
   loading.value=false
   bankAttempted.value=false
   data.value={...data.value,payout_review:null}
   bankFailure.value=''
   try {
     const summary=await call('',{query:{mode:'recorded',check_bank:1}})
     if(seq!==request)return
     data.value=summary
     bankAttempted.value=true
     if(summary.payout_review?.bank_minor==null && !summary.payout_review?.blocked_reason){
       bankAttempted.value=false
       bankFailure.value='Bank balance unavailable. Review the payout again.'
     }
   } catch {
     if(seq===request)bankFailure.value='Bank check failed. Review the payout again before continuing.'
   }
 })
}
const coverageOpen=ref(false),coverage=ref(null),coverageLoading=ref(false),coverageError=ref('')
const coverageRows=computed(()=>coverage.value?.entries||[])
async function showCoverage(){coverageOpen.value=true;coverageLoading.value=true;coverageError.value='';try{coverage.value=await call('/coverage')}catch(e){coverageError.value=e.message}finally{coverageLoading.value=false}}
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
const pendingSearch=ref('')
async function load(){const seq=++request;pendingSearch.value=filters.value.search.trim();loading.value=true;try{
 const [summary,list]=await Promise.all([call('',{query:{mode:mode.value}}),call('/'+(tab.value==='cash'?'activity':tab.value),{query:{...filters.value,mode:mode.value}})])
 if(seq===request){
   // Keep a recent bank snapshot only while the underlying ledger is unchanged.
   const last=data.value?.payout_review, next=summary.payout_review
   if(last && next && bankAttempted.value && !next.blocked_reason &&
     ['credit_minor','company_held_minor','provider_held_minor'].every(key=>last[key]===next[key]) &&
     summary.balances.available_minor===balances.value.available_minor &&
     Date.parse(summary.checked_at)-Date.parse(last.checked_at)<60000) summary.payout_review=last
   else bankAttempted.value=false
   sentTotal.value=list.sent_minor ?? null
   data.value=summary;result.value=list.entries;error.value=''
 }
}catch(e){if(seq===request){bankAttempted.value=false;result.value=null;sentTotal.value=null;error.value=e.message}}finally{if(seq===request)loading.value=false}}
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
  if(testing.value){
    mode.value='wise_sandbox'
    tab.value='cash'
    filters.value={search:'',from:'',to:'',channel:'',status:'',page:1}
    await load()
    if(!error.value && data.value?.bank?.saved_bank_id===bankId)openForm()
    return
  }
  mode.value = 'recorded'
  tab.value = 'statement'
  selected.value = null
  transfer.value = null
  data.value = null
  result.value = null
  filters.value = {search:'', from:'', to:'', channel:'', status:'', page:1}
  await load()
  if (!readyToPay.value) await checkBank()
  if (!readyToPay.value) return
  if (data.value?.bank?.saved_bank_id === bankId) openForm()
  else if (!error.value) error.value = 'The receiving bank changed. Choose the recipient again.'
}
function closeRecipients() { if(!busy.value) recipientPicker.value=false }
async function cancelTransfer(){await action(async()=>{transfer.value=await call(`/transfers/${transfer.value.transfer.id}/cancel`,{method:'POST',body:{notes:cancelReason.value,confirmed:cancelConfirmed.value}});cancelConfirmed.value=false;await load()})}
async function refreshTransfer(){await action(async()=>{transfer.value=await call(`/transfers/${transfer.value.transfer.id}/refresh`,{method:'POST'});await load()})}
async function recorded(){mode.value='recorded';tab.value='statement';selected.value=null;transfer.value=null;result.value=null;data.value=null;filters.value={search:'',from:'',to:'',channel:'',status:'',page:1};await load()}
async function sandboxHistory() {
  mode.value='wise_sandbox'; tab.value='transfers'; selected.value=null; transfer.value=null
  data.value=null; result.value=null; filters.value={search:'',from:'',to:'',channel:'',status:'',page:1}
  await load()
}
function changeTab(value){if(loading.value||busy.value)return;if(value!==tab.value){historyMonth.value='';filters.value={search:'',from:'',to:'',channel:'',status:'',page:1}};tab.value=value;result.value=null;selected.value=null;transfer.value=null;filters.value.page=1;load()}
function sortBy(field){const current=filters.value;filters.value={...current,sort:field,direction:(current.sort||'date')===field&&(current.direction||'desc')==='desc'?'asc':'desc',page:1};load()}
function clearFilters(){historyMonth.value='';filters.value={search:'',from:'',to:'',channel:'',status:'',page:1};load()}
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
    message.value = transfer.value.transfer.funding_action === 'authorize' ? 'Wise created the transfer. Open it in Wise to review funding.' : 'Payout reserved.'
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
function csv(){const escape=v=>`"${String(v??'').replace(/^[=+@-]/,"'$&").replaceAll('"','""')}"`;const lines=[['Record date','Description','Reference','AUD amount',adjusted.value?'Reason':'Status',...(adjusted.value?['Share reversed (AUD)']:[])],...rows.value.map(r=>[date(r.created_at),r.description||'Company bank transfer',r.payment_ref||r.external_id||r.id,(r.amount_minor??r.debit_minor)==null?'':((r.amount_minor??-r.debit_minor)/100).toFixed(2),rowStatus(r)||statuses[r.status]||'Recorded',...(adjusted.value?[(-r.reversal_minor/100).toFixed(2)]:[])])];const url=URL.createObjectURL(new Blob([lines.map(x=>x.map(escape).join(',')).join('\r\n')],{type:'text/csv;charset=utf-8;'}));const a=document.createElement('a');a.href=url;a.download=`bookboll-${mode.value}-${tab.value}-page-${filters.value.page}.csv`;a.click();setTimeout(()=>URL.revokeObjectURL(url),1000)}
let earningRequest = 0
async function openLinked() {
 const id = route.query.payment
 const version = ++earningRequest
 if (!id) return
 selected.value = null
 try {
   const data = await call('/earnings/'+id)
   if (version===earningRequest && route.query.payment===id) {
     const group=tab.value==='statement' && rows.value.find(row=>row.allocation_payment_ids?.length>1 && row.allocation_payment_ids.includes(data.entry.payment_id))
     const match=!group && tab.value==='statement' && rows.value.find(row=>row.key===data.entry.key && row.type==='receipt' && row.amount_minor===data.entry.amount_minor)
     selected.value=group?{...data.entry,checkout:group}:match && match.balance_after_minor!=null?{...data.entry,balance_after_minor:match.balance_after_minor}:data.entry
   }
 } catch(e) { if(version===earningRequest) error.value=e.message }
}
watch(()=>route.query.payment,openLinked)
let timer
onMounted(async()=>{await load();await openLinked();timer=setInterval(()=>{if(!document.hidden&&!busy.value&&!transfer.value&&!formOpen.value&&!banksOpen.value&&!recipientPicker.value)load()},30000)})
onUnmounted(()=>clearInterval(timer))
</script>

<template><div class="page treasury-page">
 <header class="treasury-heading"><div><h1>Bookboll balance</h1><p>Track earnings and company payouts.</p></div><div class="treasury-actions"><router-link class="btn" to="/payment-setup">Provider wallets <ArrowUpRight :size="15"/></router-link><button class="btn" :disabled="loading||busy" @click="load"><RefreshCw :size="15"/> Refresh</button></div></header>
 <div v-if="data?.can_simulate && (testing || route.query.diagnostics==='transfers')" class="treasury-lock"><FlaskConical :size="17"/><span>{{simulation?'Transfer simulation':testing?'Wise sandbox · test funds':'Transfer diagnostics'}}</span><button v-if="data?.can_simulate&&!testing" class="btn" @click="startSimulation" :disabled="busy"><FlaskConical :size="15"/> Open transfer simulation</button><button v-if="data?.wise_sandbox_configured&&data?.wise_sandbox_has_destination&&!testing" class="btn" @click="startSandbox()" :disabled="busy">Open transfer preview</button><button v-if="route.query.diagnostics==='transfers' && data?.wise_sandbox_configured&&!simulation" class="btn" :disabled="busy" @click="listRecipients()">Choose Wise test bank</button><button v-if="testing" class="btn" @click="recorded" :disabled="busy">Back to recorded payments</button></div>
 <p v-if="error" role="alert" class="treasury-error">{{error}}</p><p v-if="message" role="status" class="treasury-message">{{message}}</p>
 <template v-if="data">
 <WalletOverview :title="testing?'Test balance':'Available for payout'" :available="balances.available_minor" :balances="balances" :testing="testing"
   @transactions="showMovements('', 'held')" @advances="showMovements('advance')" @payouts="changeTab('transfers')">
  <template #action>
   <button v-if="testing || data.can_pay_out" class="btn btn-primary wallet-pay-out" :disabled="busy || loading || (!testing && !data.wise_sandbox_configured) || (testing && balances.available_minor<=0)" @click="reviewCompany">
    <ArrowUpRight :size="16"/>{{testing?'Review test payout':readyToPay?'Pay out':'Review payout'}}
   </button>
  </template>
 </WalletOverview>
 <p v-if="testing || data.can_pay_out" class="wallet-sandbox">{{simulation?'Simulation only':'Wise sandbox'}} · No real bank transfers</p>
 <p v-if="!testing && bankFailure" class="treasury-error" role="alert">{{bankFailure}}</p>
 <PayoutCheck v-if="!testing && data.payout_review && (bankAttempted || data.payout_review.blocked_reason)" :review="data.payout_review" :busy="busy" :attempted="bankAttempted" :refreshable="data.wise_sandbox_configured" @refresh="checkBank"/>
 <TreasuryCreditOverview v-if="!testing && balances.statement_minor != null" :balances="balances"/>
 <div v-if="balances.negative_minor" class="treasury-error">Balance to recover: {{money(-balances.negative_minor)}}. Future cleared Bookboll income covers this before another payout. <button class="btn btn-sm" @click="showCoverage">View breakdown</button></div>
 <section class="treasury-context treasury-bank" aria-label="Bank transfer recipient">
  <Landmark :size="20" aria-hidden="true"/>
  <div><strong>{{ testing ? 'Sandbox recipient' : 'Bank transfer recipient' }}</strong>
   <span v-if="data.bank">{{data.bank.bank_name}} · ending {{data.bank.last4}} · {{data.bank.holder}}</span>
   <span v-else>Add a personal or business bank account to receive a transfer.</span>
  </div>
  <button v-if="data.can_simulate" class="btn" :class="{'btn-primary':!data.bank}" @click="banksOpen=true">{{data.bank?'Manage recipients':'Add payout bank'}}</button>
  <small v-if="data.can_simulate && !data.wise_sandbox_configured">Wise sandbox connection required for test transfers.</small><small>Updated {{date(data.checked_at)}}</small>
 </section>
 <div v-if="!testing && balances.pending_evidence_count" class="treasury-attention">
   <Info :size="16"/><button type="button" @click="showMovements('evidence')">Awaiting Stripe evidence ({{balances.pending_evidence_count}}) <ChevronRight :size="14"/></button>
 </div>
 <button v-if="!testing && tab==='transfers' && data.can_simulate && route.query.diagnostics==='transfers'" type="button" class="btn" @click="sandboxHistory">View sandbox transfers</button>
 <nav class="treasury-tabs" aria-label="Balance sections"><button :disabled="loading||busy" :aria-current="tab!=='transfers'?'page':undefined" @click="changeTab(testing?'cash':'statement')">Transactions</button><button :disabled="loading||busy" :aria-current="tab==='transfers'?'page':undefined" @click="changeTab('transfers')">Payout history</button></nav>
 <section ref="statementPanel" class="treasury-statement">
 <div v-if="tab==='statement'" class="movement-filter">
  <label>Show <select :value="filters.movement||''" @change="switchMovement($event.target.value)"><option value="">Bookboll transactions</option><option v-for="(label,key) in movementOptions" :key="key" :value="key">{{label}}</option></select></label>
  <button v-if="!adjusted && balances.adjusted_payment_count" class="adjusted-link" type="button" @click="showMovements('adjusted')">
    <ArrowDownLeft :size="16"/> Adjusted payments ({{balances.adjusted_payment_count}}) <ChevronRight :size="14"/>
  </button>
  <span v-if="adjusted">Each payment is shown separately. Reversed amounts are already included in the net share.</span>
  <span v-else-if="evidence">These payments are waiting for settlement details.</span>
  <span v-else>Running balance includes pending funds.</span>
 </div>
 <div class="history-period" v-if="tab==='transfers'">
  <label>Request month <input type="month" v-model="historyMonth" @change="selectMonth"/></label>
  <button v-if="historyMonth" class="btn" @click="historyMonth='';selectMonth()">All months</button>
  <span v-if="!loading && sentTotal!=null">{{testing?'Test funds sent':'Sent to bank'}} · <strong>{{money(sentTotal)}}</strong></span>
 </div>
 <form class="treasury-filters" @submit.prevent="filters.page=1;load()"><label class="treasury-search">Search<input type="search" v-model="filters.search" maxlength="100" :placeholder="tab==='statement'?'Payment #, reference or booking':tab==='transfers'?'Transfer ID, reference or notes':'Activity description'"/></label><label v-if="tab!=='transfers'">From<input v-model="filters.from" type="date"/></label><label v-if="tab!=='transfers'">To<input v-model="filters.to" type="date" :min="filters.from"/></label><label v-if="tab==='statement'">Source<select v-model="filters.channel"><option value="">All sources</option><option value="marketplace">Marketplace</option><option value="site">Own website</option></select></label><label v-if="adjusted">Reason<select v-model="filters.status"><option value="">All reasons</option><option v-for="reason in reasonOptions" :key="reason">{{reason}}</option></select></label><label v-else-if="tab==='statement' && !evidence">Status<select v-model="filters.status"><option value="">All transactions</option><option value="held">Under process</option><option value="Cleared for payout">Cleared for payout</option><option value="Cleared">Cleared credit</option><option value="Awaiting settlement">Awaiting settlement</option><option value="Fully refunded">Fully refunded</option><option value="Partially refunded">Partially refunded</option><option value="Refund pending">Refund pending</option><option value="Completed">Completed</option></select></label><label v-if="tab==='transfers'">Status<select v-model="filters.status"><option value="">All statuses</option><option v-for="(label,key) in statuses" :key="key" :value="key">{{label}}</option></select></label><button class="btn" :disabled="loading && filters.search.trim()===pendingSearch"><Search :size="15"/> Search</button><button type="button" class="btn" @click="clearFilters">Reset</button></form>
 <div class="treasury-table-heading"><p>{{tab==='statement'?(movementOptions[filters.movement]||'Bookboll transactions'):tab==='cash'?(mode==='wise_sandbox'?'Transfer preview activity':'Money in and out of the company balance'):'Transfers from Bookboll to saved recipients'}}<small>{{tab==='statement'?'':simulation?'Simulation only. The AUD 2 test fee is not a Wise quote.':''}}</small></p><button v-if="can(CAP.EXPORT_PAYMENTS)" class="btn" :disabled="!rows.length" @click="csv"><Download :size="14"/> Export page</button></div>
 <div class="treasury-table" :aria-busy="loading"><table><thead><tr><th><StatementSortButton field="date" :sort="filters.sort||'date'" :direction="filters.direction||'desc'" label="Record date" @sort="sortBy"/></th><th><StatementSortButton field="transaction" :sort="filters.sort||'date'" :direction="filters.direction||'desc'" :label="tab==='transfers'?'Transfer':'Transaction'" @sort="sortBy"/></th><th><StatementSortButton field="status" :sort="filters.sort||'date'" :direction="filters.direction||'desc'" :label="adjusted?'Reason':'Status'" @sort="sortBy"/></th><th class="number"><StatementSortButton field="amount" :sort="filters.sort||'date'" :direction="filters.direction||'desc'" :label="adjusted?'Net share (AUD)':tab==='statement'?'Movement':tab==='transfers'?'Total debit (AUD)':'Amount (AUD)'" @sort="sortBy"/></th><th v-if="tab!=='transfers' && !evidence" class="number"><StatementSortButton field="balance" :sort="filters.sort||'date'" :direction="filters.direction||'desc'" :label="adjusted?'Share reversed (AUD)':'Running balance (AUD)'" @sort="sortBy"/></th><th><span class="sr-only">Details</span></th></tr></thead><tbody>
 <tr v-for="row in rows" :key="row.key||row.id" class="treasury-data-row"><td class="treasury-row-date">{{date(row.created_at)}}</td><td class="treasury-row-description"><WalletMovement :row="row" :ledger="tab==='statement'?'company':tab" :title="refundTitle(row)||(simulation?'Simulated bank transfer':'Company bank transfer')"/><small class="refund-reason" v-if="row.refund_status">{{refundReason(row)}}</small><span class="credit-reference" v-if="row.credit_kind">{{row.provider_name || (row.credit_source==='event_earnings'?'Event host':'Customer wallet')}}<template v-if="row.credit_id"> · Credit #{{row.credit_id}}</template></span><small v-if="tab==='statement'"><b v-if="adjusted || evidence">Payment #{{row.payment_id}} · </b><router-link v-if="row.payment_id && can(CAP.VIEW_PAYMENTS)" :to="{path:'/payments',query:{payment:row.payment_id}}">{{row.payment_ref||((adjusted||evidence)?'View payment':'Payment #'+row.payment_id)}} ↗</router-link><template v-for="b in row.related_bookings||[]" :key="b.id"><br><router-link :to="{path:'/bookings',query:{booking:b.id}}">{{b.booking_id}} ↗</router-link></template><template v-if="row.listing_name"><br>{{row.listing_name}}</template></small><small v-else>{{row.external_id||`Reference ${row.id}`}}</small></td><td class="treasury-row-status"><span class="treasury-status" :data-tone="walletStatusTone(rowStatus(row) || row.status)">{{rowStatus(row)||(tab==='transfers'?status(row):'Recorded')}}</span><small v-if="!row.refund_status && row.stripe_availability">Payment gateway (Stripe): {{row.stripe_availability.balance_status==='available'?'Cleared':row.stripe_availability.balance_status==='pending'?'Under process':'Awaiting confirmation'}}</small><small v-if="!adjusted && row.adjustment_status && !row.refund_status">{{row.adjustment_status}}</small></td><td class="number treasury-row-amount" :class="{positive:row.amount_minor>0}"><template v-if="tab==='transfers'">{{money(row.debit_minor)}}</template><template v-else-if="adjusted">{{money(row.amount_minor)}}</template><WalletAmount v-else :minor="row.amount_minor" :quote="earningsQuote(row)" :recorded-minor="row.original_earnings_minor" signed/><small v-if="tab==='transfers'">Includes {{money(row.fee_minor)}} fee</small></td><td v-if="adjusted" class="number treasury-row-balance"><span class="treasury-mobile-label">Share reversed </span>{{money(-row.reversal_minor)}}</td><td v-else-if="tab!=='transfers' && !evidence" class="number treasury-row-balance" :class="{'wallet-negative':row.balance_after_minor<0}"><span class="treasury-mobile-label">Balance </span>{{money(row.balance_after_minor)}}</td><td class="treasury-row-details"><button v-if="tab==='transfers'||row.transfer_id" class="btn" :disabled="loading||busy" @click="openTransfer(row.transfer_id||row.id)">Details <ChevronRight :size="14"/></button><button v-else class="btn" :disabled="loading||busy" @click="row.type==='receipt'?router.push({query:{payment:row.refund_payment_ids?.[0] ?? row.payment_id}}):selected=row">Details <ChevronRight :size="14"/></button></td></tr>
 <tr v-if="!rows.length"><td colspan="6" class="treasury-empty"><Landmark :size="26"/><h3>{{loading?'Loading records…':tab==='statement'?'No matching transactions':tab==='transfers'?'No bank transfers yet':'No reconciled cash activity yet'}}</h3><p v-if="!loading">{{tab==='cash'&&!simulation?'No matching transactions.':simulation?'Create a test transfer to try fees, statuses and receipts.':'Try another date range or search. Earlier payment records are available in Payments.'}}</p></td></tr>
 </tbody></table></div><footer class="treasury-pagination"><span v-if="loading" role="status">Updating records…</span><span v-else>{{result?.total||0}} {{result?.total===1?'record':'records'}} · Page {{result?.current_page||1}} of {{result?.last_page||1}}</span><div><button class="btn" :disabled="loading||filters.page<=1" @click="filters.page--;load()">Previous</button><button class="btn" :disabled="loading||filters.page>=(result?.last_page||1)" @click="filters.page++;load()">Next</button></div></footer>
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
 <CompanyPayoutBanks v-if="banksOpen" :request="bankRequest" :wallet="!testing" :sandbox="data?.can_simulate && data?.wise_sandbox_configured" :can-transfer="testing || data?.can_pay_out" @transfer="transferToBank" @close="banksOpen=false" @changed="load"/>
 <WalletDrawer v-if="selected" :title="refundTitle(selected)" :subtitle="date(selected.created_at)" @close="close">
 <nav v-if="selected.checkout?.refund_payment_ids?.length" class="checkout-links" aria-label="Individual checkout receipts">
   <strong>Showing one payment from this checkout</strong>
   <RouterLink v-for="id in selected.checkout.allocation_payment_ids" :key="id" :aria-current="id===selected.payment_id?'page':undefined" :to="{query:{payment:id}}">Payment #{{id}}</RouterLink>
 </nav>
 <p v-if="selected.adjustment_reason && !selected.refund_status" class="treasury-explanation">{{selected.adjustment_reason}} · Payment #{{selected.payment_id}}</p>
 <RefundReceipt v-if="selected.refund_status" :row="selected"/>
 <div v-else class="treasury-detail-amount"><span>Bookboll wallet</span><WalletAmount :minor="selected.amount_minor" :quote="selectedQuote" :recorded-minor="selected.original_earnings_minor" signed/><small>{{selected.state}}</small></div>
 <WalletTrace v-if="!selected.refund_status || selected.balance_after_minor!=null" :row="selected" :ledger="tab==='cash' && selected.type!=='receipt'?'cash':'company'"/>
 <TreasuryCreditDetails v-if="selected.credit_kind" :row="selected" @navigate="selected=null"/>
 <SaleContributions :sale="selected.records?.reward_sale || undefined"/>
      <TransactionCustomer :record="selected.records" @navigate="selected=null"/>
 <HandoverReceiptDetails v-if="selected.handover" :handover="selected.handover"/>
 <dl v-if="selected.type==='receipt' && !selected.refund_status" class="treasury-breakdown">
 <dt>{{selected.ownership}} before adjustments</dt><dd><WalletAmount :minor="selected.income_minor" :quote="selectedQuote" signed/></dd>
 <dt>Processing costs paid by Bookboll</dt><dd><WalletAmount :minor="-selected.bookboll_processing_minor" :quote="selectedQuote" signed/></dd>
 <dt>Refund / dispute adjustment</dt><dd><WalletAmount :minor="selected.adjustment_minor" :quote="selectedQuote" signed/></dd>
 <dt>Exchange adjustment</dt><dd><WalletAmount :minor="selected.fx_adjustment_minor" :quote="selectedQuote" signed/></dd>
 <dt class="treasury-total">Net Bookboll share</dt><dd class="treasury-total"><WalletAmount :minor="selected.amount_minor" :quote="selectedQuote" :recorded-minor="selected.original_earnings_minor" signed/></dd>
 <dt>Original customer payment</dt><dd>{{walletMoney(selected.original_minor,selected.original_currency,selected.original_factor)}}</dd>
 <dt>Fee payer</dt><dd>{{selected.fee_payer==='provider'?'Provider':'Bookboll'}}</dd>
 </dl>
 <section v-if="selected.stripe_availability" class="wallet-clearing"><h3>Stripe clearing status</h3><dl class="treasury-breakdown"><dt>Payment</dt><dd>{{selected.stripe_availability.status}}</dd><dt>Balance transaction</dt><dd>{{selected.stripe_transaction||'Awaiting confirmation'}}</dd><dt>Automatic payout</dt><dd>{{selected.stripe_availability.payout_id||'Awaiting payout'}}</dd></dl><p v-if="selected.stripe_availability.sync_delayed">Stripe could not be refreshed. The last verified status is shown.</p><p v-if="selected.fx_held_minor">{{money(selected.fx_held_minor)}} exchange gain awaits clearing.</p></section>
 <template v-if="!selected.credit_kind && (selected.type==='system_fee_collection'||selected.type==='system_fee_reversal')"><p>{{selected.description}}<span v-if="selected.metadata?.provider_entry_id"> · Provider wallet entry #{{selected.metadata.provider_entry_id}}</span></p><router-link v-if="selected.metadata?.business_id" :to="{path:'/payment-setup',query:{business:selected.metadata.business_id}}">Open provider wallet</router-link></template>
 <p v-if="selected.type==='stripe_dispute_fee'">Dispute fee allocated to Bookboll using the original payment’s fee payer.</p>
 <RecordLinks v-if="selected.payment_id && !selected.credit_kind" :booking-id="selected.booking_id" :member-id="selected.records?.member_id" :booking-ref="selected.booking_ref" :payment-id="selected.payment_id" current="treasury" @navigate="selected=null"/>
 </WalletDrawer>

 <WalletDrawer v-if="coverageOpen" title="Balance to recover" subtitle="Bookboll funds · AUD" @close="coverageOpen=false">
  <p v-if="coverageLoading" role="status">Loading balance breakdown…</p><p v-else-if="coverageError" role="alert">{{coverageError}}</p>
  <template v-else-if="coverage"><div class="treasury-coverage-total"><strong>{{money(Math.max(0,-coverage.amount_minor))}}</strong><p>Company income, costs and bank transfers below reconcile to this balance. Provider funds and income still under process are excluded.</p></div>
   <article v-for="entry in coverageRows" :key="entry.key" class="treasury-coverage-entry"><div><strong>{{entry.label}}</strong><small v-if="entry.created_at">{{date(entry.created_at)}}</small><small v-if="entry.payment_ref">{{entry.payment_ref}}</small></div><b>{{signed(entry.amount_minor)}}</b><RecordLinks v-if="entry.payment_id" :payment-id="entry.payment_id" current="treasury" hide-wallet @navigate="coverageOpen=false"/><button v-if="entry.transfer_id" class="btn btn-sm" @click="coverageOpen=false;openTransfer(entry.transfer_id)">View bank transfer ↗</button></article>
   <div class="treasury-coverage-entry"><strong>Balance after these records</strong><b>{{signed(coverage.amount_minor)}}</b></div>
  </template>
 </WalletDrawer>
 <div v-if="formOpen" class="modal-backdrop" @click.self="close"><form class="modal treasury-dialog" v-dialog-focus="close" role="dialog" aria-modal="true" aria-labelledby="treasury-form-title" @submit.prevent="quote"><header class="modal-header"><div><h2 id="treasury-form-title">Pay out from Bookboll</h2><p>{{simulation?'Use simulated funds to review the transfer flow.':'Review the receiving bank and transfer amount.'}}</p></div><button type="button" class="btn" aria-label="Close transfer" @click="close"><X :size="18"/></button></header><div class="modal-body"><div class="treasury-destination"><Landmark :size="22"/><div><strong>{{data.bank.holder}}</strong><small>{{data.bank.bank_name}} · ending {{data.bank.last4}}</small></div></div><label>{{data.bank.currency === 'AUD' && !data.bank.wise_route ? 'Amount the bank receives (AUD)' : 'Total to debit from Bookboll (AUD)'}}<input v-model="amount" inputmode="decimal" placeholder="0.00" required autocomplete="off"/></label><p class="treasury-explanation">Available: {{money(balances.available_minor)}}. {{simulation?'A simulated AUD 2 fee will be added.':'Wise will quote the transfer fee before you confirm.'}} No real transfer will be created.</p><label>Reference or notes <span class="treasury-optional">Optional</span><textarea v-model="notes" maxlength="500" rows="3" placeholder="For example, November company earnings"/></label><p v-if="error" role="alert" class="treasury-error">{{error}}</p></div><footer class="modal-footer"><button type="button" class="btn" @click="close" :disabled="busy">Cancel</button><button class="btn btn-primary" :disabled="busy">Review test transfer</button></footer></form></div>

 <div v-if="transfer" class="modal-backdrop" @click.self="close"><section class="modal treasury-dialog" v-dialog-focus="close" role="dialog" aria-modal="true" aria-labelledby="treasury-transfer-title"><header class="modal-header"><div><h2 id="treasury-transfer-title">{{transfer.transfer.status==='quoted'?'Review test transfer':'Bank transfer details'}}</h2><p>Reference {{transfer.transfer.external_id||transfer.transfer.id}} · {{status(transfer.transfer,transferSimulation)}}</p></div><button class="btn" aria-label="Close transfer details" @click="close"><X :size="18"/></button></header><div class="modal-body"><div class="treasury-lock"><FlaskConical :size="17"/><span>{{transferSimulation?'Simulation · no money will be sent.':'Test transfer · no money will be sent.'}}</span></div><PayoutRecipient :bank="transfer.bank" :currency="transfer.transfer.target_currency" label="Saved with this transfer"/><dl class="treasury-breakdown"><dt>Recipient gets</dt><dd>{{walletMoney(transfer.transfer.target_minor,transfer.transfer.target_currency,transfer.target_factor)}}<small v-if="transfer.swift">SWIFT intermediary or receiving bank charges may reduce the amount credited.</small></dd><dt>{{transferSimulation?'Simulated transfer fee':'Wise transfer fee'}}</dt><dd>{{money(transfer.transfer.fee_minor)}}<small>{{transfer.fee_source}}</small></dd><template v-if="transfer.reported_target_minor != null && transfer.reported_target_minor !== transfer.transfer.target_minor"><dt>Wise transfer amount<small v-if="transfer.wise_status === 'incoming_payment_waiting'">Awaiting funding</small></dt><dd>{{walletMoney(transfer.reported_target_minor,transfer.transfer.target_currency,transfer.target_factor)}}</dd></template><dt>Exchange rate</dt><dd>1 AUD = {{Number(transfer.transfer.exchange_rate)}} {{transfer.transfer.target_currency}}</dd><dt class="treasury-total">Total from Bookboll balance</dt><dd class="treasury-total">{{money(transfer.transfer.debit_minor)}}</dd><template v-if="transfer.transfer.status==='refunded'"><dt>Actually returned</dt><dd>{{money(transfer.transfer.returned_minor)}}</dd><dt>Unreturned costs</dt><dd>{{money(transfer.transfer.debit_minor-transfer.transfer.returned_minor)}}</dd></template></dl><p v-if="transfer.transfer.notes" class="treasury-explanation">{{transfer.transfer.notes}}</p>
 <details v-if="transfer.transfer_fields?.length" :open="incompleteDetails || detailsChanged" class="treasury-cancel"><summary>Bank transfer details</summary>
 <label v-for="field in transfer.transfer_fields" :key="field.key">{{field.name}}{{field.required?'':' (optional)'}}
 <select v-if="field.valuesAllowed?.length" :value="answer(field)" @change="editAnswer(field,$event.target.value);field.refreshRequirementsOnChange && applyDetails()"><option value="">Select…</option><option v-for="item in field.valuesAllowed" :key="item.key" :value="item.key">{{item.name}}</option></select>
 <input v-else :value="answer(field)" :maxlength="field.maxLength || 512" :placeholder="field.example || ''" @input="editAnswer(field,$event.target.value)" @change="field.refreshRequirementsOnChange && applyDetails()"/></label>
 <button type="button" class="btn" :disabled="busy || !detailsChanged" @click="applyDetails">Apply transfer details</button></details>
 <template v-if="transfer.transfer.status==='quoted'"><PayoutCheck v-if="transfer.payout_review" :review="transfer.payout_review"/><p class="treasury-explanation">Quote expires {{date(transfer.transfer.expires_at)}}. The reviewed destination is saved with this transfer.</p><label class="treasury-check"><input type="checkbox" v-model="confirmed"/> I have checked the destination, amount and fee. Railway preview uses Wise sandbox funds.</label></template>
 <ol v-else class="treasury-history"><li v-for="(event,i) in transfer.transfer.history" :key="i"><CircleCheck :size="14"/><span>{{status(event,transferSimulation)}}</span><time>{{date(event.at)}}</time></li></ol>
 <p v-if="transfer.transfer.status==='sent'" class="treasury-explanation">“Sent” does not confirm receipt by the destination bank. {{transferSimulation?'The test receipt is not proof of payment.':'Verify receipt separately against the bank statement.'}}</p>
 <p v-if="['needs_review','bounced_back'].includes(transfer.transfer.status)" role="status" class="treasury-explanation">This transfer needs attention. Money stays reserved or deducted until Wise confirms the return in its balance records.</p><p v-if="transfer.return_error" class="treasury-explanation">{{transfer.return_error}}</p><p v-if="transfer.transfer.status==='refunded'" class="treasury-explanation">The confirmed return has been added to this balance. Any amount not returned remains deducted. The original transfer stays in the history.</p><p v-if="transfer.transfer.status==='cancelled'" class="treasury-explanation">This transfer is cancelled. No money was sent and any reservation is released.</p><p v-if="transfer.cancel_requested_at" class="treasury-explanation">Cancellation requested {{date(transfer.cancel_requested_at)}} · {{transfer.cancel_reason}}</p>
 <details v-if="transfer.can_cancel" class="treasury-cancel"><summary>{{transfer.transfer.status==='quoted'?'Cancel this request':'Request cancellation from Wise'}}</summary><p>Wise may refuse if processing has started. Money is only released after cancellation or the returned amount is confirmed.</p><label>Reason<textarea v-model="cancelReason" maxlength="2000"/></label><label class="treasury-check"><input type="checkbox" v-model="cancelConfirmed"/> Request cancellation of this transfer.</label><button class="btn" :disabled="busy||!cancelConfirmed||cancelReason.trim().length<5" @click="cancelTransfer">Request cancellation</button></details><p v-else-if="transfer.wise_url&&!transfer.transfer.sent_at&&!['refunded','cancelled'].includes(transfer.transfer.status)" class="treasury-explanation">Refresh for cancellation options. If Wise has started processing, open the transfer in Wise to ask support whether it can be stopped.</p>
 <p v-if="transfer.transfer.funding_action" class="treasury-explanation">{{transfer.transfer.funding_action==='authorize'?'Wise requires account-holder authorization to fund this transfer.':'Wise is waiting for funding.'}} The amount is reserved. After reviewing the transfer in Wise, refresh its status here.</p>
 <a v-if="transfer.wise_url" :href="transfer.wise_url" target="_blank" rel="noopener noreferrer" :class="['btn',{'btn-primary':transfer.transfer.funding_action}]">{{transfer.transfer.funding_action?'Review funding in Wise':'Open transfer in Wise'}} <ExternalLink :size="14"/></a>
 <div v-if="transferSimulation&&['processing','sent','bounced_back'].includes(transfer.transfer.status)" class="treasury-test-controls"><strong>Test an outcome</strong><div v-if="transfer.transfer.status==='processing'"><button class="btn" :disabled="busy" @click="simulateStatus('sent')">Simulate sent</button><button class="btn" :disabled="busy" @click="simulateStatus('failed')">Simulate failed</button></div><button v-if="transfer.transfer.status==='sent'" class="btn" :disabled="busy" @click="simulateStatus('bounced_back')">Simulate bank return</button><div v-if="transfer.transfer.status==='bounced_back'"><label>Amount returned to Wise (AUD)<input v-model="returnAmount" inputmode="decimal"/></label><button class="btn" :disabled="busy" @click="simulateStatus('refunded')">Record simulated return</button></div></div>
 <p v-if="error" role="alert" class="treasury-error">{{error}}</p></div><footer class="modal-footer"><button class="btn" :disabled="busy" @click="close">Close</button><button v-if="!transferSimulation&&transfer.transfer.external_id" class="btn" @click="refreshTransfer" :disabled="busy">Refresh Wise status</button><button v-if="transfer.has_receipt" class="btn" @click="receipt" :disabled="busy"><Download :size="15"/> {{transferSimulation?'Test receipt':'Wise receipt'}}</button><button v-if="transfer.transfer.status==='quoted'" class="btn btn-primary" :disabled="!confirmed||busy||detailsChanged||incompleteDetails" @click="submit">Confirm payout</button></footer></section></div>
</div></template>
<style scoped src="./bookboll-balance.css"></style>
<style scoped>
.wallet-sandbox{font-size:13px;color:var(--warning-ink);margin:10px 0}
.history-period,.history-period label{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
.history-period{padding:12px 16px;font-size:13px;border-bottom:1px solid var(--border)}
.history-period span{margin-inline-start:auto}
.history-period input{background:var(--surface);color:var(--text);border-radius:8px;border:1px solid var(--border);padding:8px;min-height:42px}
</style>
<style scoped>
.treasury-statement{scroll-margin-top:85px}.movement-filter{display:flex;align-items:center;gap:14px 24px;justify-content:space-between;padding:16px 20px;border-bottom:1px solid var(--border);color:var(--text-secondary);font-size:12px;line-height:1.5}.movement-filter label{display:flex;flex-direction:row;align-items:center;gap:10px;font-weight:600;color:var(--text)}.movement-filter select{padding:9px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:var(--text);font:inherit;min-height:40px}.credit-reference{display:block;color:var(--text-secondary);font-size:12px;line-height:1.6;margin:4px 0;overflow-wrap:anywhere}
@media(max-width:760px){.movement-filter{align-items:stretch;flex-direction:column;padding:14px}.movement-filter select{flex:1;min-width:0}}


.treasury-coverage-total strong{font-size:28px}.treasury-coverage-total p{font-size:12px;color:var(--text-secondary);line-height:1.6}.treasury-coverage-entry{display:flex;flex-wrap:wrap;justify-content:space-between;gap:8px 20px;padding:16px 0;border-bottom:1px solid var(--border);font-size:13px}.treasury-coverage-entry>div{display:grid;gap:5px}.treasury-coverage-entry small{color:var(--text-secondary);font-size:11px}.treasury-coverage-entry .record-links{flex-basis:100%;margin:0}
</style>

<style scoped>
.checkout-links{display:flex;flex-wrap:wrap;gap:8px;font-size:13px}.checkout-links strong{width:100%}.checkout-links a{padding:9px;color:var(--info-ink)}.checkout-links a[aria-current]{background:var(--info-bg);border-radius:6px}
.treasury-row-description .refund-reason{white-space:normal;line-height:1.4;margin-block:3px 6px;color:var(--text-secondary)}
.treasury-detail-amount>.wallet-amount{font-size:32px;font-weight:700}
.treasury-row-amount>.wallet-amount{font-weight:600}
</style>
