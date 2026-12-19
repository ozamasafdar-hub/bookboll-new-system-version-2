<script setup>
import {periodOf,periodRows,sentTotal} from '../lib/walletPeriods.js'
import {ref,computed,onMounted,onUnmounted,watch,nextTick} from 'vue'
import ProviderPayoutSettings from '../components/ProviderPayoutSettings.vue'
import {CalendarClock,RefreshCw,Landmark,X,Download,ChevronDown,Clock3,ArrowUpRight,Info} from 'lucide-vue-next'
import {apiFetch,getAdminToken} from '../lib/api.js'
import ProviderWalletOverview from '../components/ProviderWalletOverview.vue'
import ProviderWalletReport from '../components/ProviderWalletReport.vue'
import WalletActivity from '../components/WalletActivity.vue'
import WalletDirectory from '../components/WalletDirectory.vue'
import InfoTip from '../components/InfoTip.vue'
import { businessAudWallets, walletBusinessSelection, walletCurrency, walletMoney } from '../lib/walletDirectory.js'
import PayoutCheck from '../components/PayoutCheck.vue'
import PayoutRecipient from '../components/PayoutRecipient.vue'
import ProviderWisePayout from '../components/ProviderWisePayout.vue'
import { payoutStage, payoutLabel, payoutLabels } from '../lib/payoutState.js'
import { dialogFocus as vDialogFocus } from '../lib/dialogFocus.js'
import { useRoute, useRouter } from 'vue-router'
const route=useRoute(),router=useRouter()
const scheduleOpen=ref(false), scheduleSaved=ref(false)
function savedSchedule(){
  scheduleOpen.value=false
  scheduleSaved.value=true
  load()
}
const entriesLoading=ref(false), queueOpen=ref(route.query.payouts==='1'), rulesOpen=ref(false)
import BusinessBankFields from '../../../shared/BusinessBankFields.vue'
const data=ref(null),detail=ref(null),error=ref(''),busy=ref(false),businessId=ref(/^\d+$/.test(String(route.query.business||'')) ? String(route.query.business) : ''),walletId=ref(''),tab=ref('ledger')
const payoutStatus=ref(''), queueSearch=ref(''), queueStatus=ref('')
const replacementConfirmed=ref(false)
const activePayoutLabels=Object.fromEntries(Object.entries(payoutLabels).filter(([key])=>!['sent','returned','cancelled'].includes(key)))
function toggleQueue(){queueOpen.value=!queueOpen.value;router.replace({query:{...route.query,payouts:queueOpen.value?'1':undefined}})}
watch(()=>route.query.payouts,v=>{queueOpen.value=v==='1'})
const businessQueue=computed(()=>(data.value?.pending_payouts||[]).filter(p=>p.currency===walletCurrency && (!businessId.value||String(p.business_id)===businessId.value)))
const queue=computed(()=>businessQueue.value.filter(p=>(!queueStatus.value||payoutStage(p)===queueStatus.value)&&`${p.business_name} ${p.currency} ${p.cycle} ${p.period_label||""} ${p.id}`.toLowerCase().includes(queueSearch.value.toLowerCase())))
const payoutPeriod=ref('')
const allPayouts=computed(()=>detail.value?.payouts||[])
const periods=computed(()=>[...new Set(allPayouts.value.map(periodOf).filter(Boolean))])
const reviewTarget=computed(()=>allPayouts.value.find(p=>p.status==='pending' && payoutStage(p)==='approval'))
const payoutRows=computed(()=>periodRows(allPayouts.value,payoutPeriod.value).filter(p=>!payoutStatus.value||(payoutStatus.value==='pending'?['approval','processing','return_pending','needs_review','cancellation_pending'].includes(payoutStage(p)):payoutStage(p)===payoutStatus.value)))
const formatAmount = walletMoney
async function refreshPayout(){if(review.value)review.value=await call(`/admin/business-payouts/${review.value.payout.id}`);await load()}
async function reviewQueued(p){businessId.value=String(p.business_id);await nextTick();walletId.value=String(p.wallet_id);await openReview(p)}
let entryRequest=0, loadRequest=0, selectionInitialized=false, selecting=false, entriesTimer, indexAbort, entryAbort, activeEntryKey='', activeEntries
function closeManagement(){if(!busy.value){bankOpen.value=false;review.value=null}}
const filters=ref({sort:'date',direction:'desc',from:'',to:'',channel:'',type:'',state:'',search:'',booking_id:String(route.query.booking||''),entry_id:String(route.query.entry||''),page:1})
const bankOpen=ref(false),bank=ref({}),confirmed=ref(false),autoPayout=ref(true),review=ref(null),notes=ref(''),receipt=ref(null)
const business=computed(()=>data.value?.businesses.find(b=>String(b.id)===businessId.value))
const wallets=computed(()=>businessAudWallets(data.value,businessId.value))
const pendingDebts=computed(()=>(data.value?.pending_debts||[]).filter(d=>String(d.business_id)===businessId.value))
const pendingSettlements=computed(()=>(data.value?.pending_settlements||[]).filter(d=>String(d.business_id)===businessId.value))
const wallet=computed(()=>wallets.value.find(w=>String(w.id)===walletId.value))
const balances=computed(()=>detail.value?.balances||wallet.value?.balances||{})
const admin=computed(()=>!!data.value?.can_manage_payouts)
const money = minor => walletMoney(minor, walletCurrency, wallet.value?.minor_factor || 100)
const date=v=>v?new Date(v).toLocaleString(undefined,{timeZone:wallet.value?.timezone||undefined}):'—'
async function call(path,opts){const r=await apiFetch(path,opts);if(!r.success)throw Error(Object.values(r.errors||{}).flat()[0]||r.message);return r.data}
async function load(){
  const version=++loadRequest
  indexAbort?.abort(); indexAbort=new AbortController()
  try{
    const result=await call('/admin/business-wallets',{query:{business_id:businessId.value||undefined,directory:businessId.value?undefined:1},signal:indexAbort.signal})
    if(version!==loadRequest)return
    selecting=true
    data.value=result
    if(!selectionInitialized||(businessId.value&&!result.businesses.some(b=>String(b.id)===businessId.value))){businessId.value=walletBusinessSelection(result,route.query);selectionInitialized=true}
    await nextTick()
    if(!wallets.value.some(w=>String(w.id)===walletId.value))walletId.value=String((wallets.value.find(w=>String(w.id)===String(route.query.wallet))||wallets.value.find(w=>w.basis==='stripe_settlement')||wallets.value[0])?.id||'')
    await nextTick(); selecting=false; rememberWallet(); await entries(true)
  }catch(e){if(version===loadRequest)error.value=e.message}finally{if(version===loadRequest)selecting=false}
}
function entries(refreshOverview=false){
  clearTimeout(entriesTimer)
  const id=walletId.value, query={...filters.value,statement:1,overview:refreshOverview||!detail.value?.overview?1:undefined}, key=JSON.stringify([id,query])
  if(activeEntryKey===key&&activeEntries)return activeEntries
  const version=++entryRequest
  entryAbort?.abort(); entryAbort=new AbortController()
  if(!id){detail.value=null;entriesLoading.value=false;return Promise.resolve()}
  if(query.from&&query.to&&query.from>query.to){entriesLoading.value=false;return Promise.resolve()}
  entriesLoading.value=true; activeEntryKey=key
  activeEntries=(async()=>{try{const r=await call(`/admin/business-wallets/${id}/entries`,{query,signal:entryAbort.signal});if(id===walletId.value&&version===entryRequest){detail.value={...r,linkedEntry:query.entry_id||'',overview:r.overview??detail.value?.overview};error.value=''}}catch(e){if(id===walletId.value&&version===entryRequest)error.value=e.message}finally{if(version===entryRequest){entriesLoading.value=false;activeEntryKey='';activeEntries=null}}})()
  return activeEntries
}
function scheduleEntries(delay=0){if(selecting)return;clearTimeout(entriesTimer);entriesTimer=setTimeout(entries,delay)}
watch(businessId,()=>{if(selecting)return;walletId.value='';detail.value=null;filters.value={...filters.value,search:'',booking_id:String(route.query.business)===businessId.value?String(route.query.booking||''):'',entry_id:String(route.query.business)===businessId.value?String(route.query.entry||''):'',page:1};if(String(route.query.business||'')!==businessId.value)rememberWallet();load()})
watch(walletId,()=>{detail.value=null;payoutPeriod.value='';payoutStatus.value='';review.value=null;bankOpen.value=false;filters.value.page=1;if(!walletId.value)return;scheduleEntries();if(!selecting)rememberWallet()})
function rememberWallet(){
  const query = {...route.query, business:businessId.value||undefined, wallet:walletId.value||undefined, booking:filters.value.booking_id||undefined, entry:filters.value.entry_id||undefined}
  if (String(route.query.wallet || '') !== walletId.value) delete query.entry
  router.replace({query})
}
watch(()=>JSON.stringify(filters.value),(value,previous)=>{scheduleEntries(JSON.parse(value).search!==JSON.parse(previous||'{}').search?250:0);if(!selecting&&walletId.value)rememberWallet()})
watch(()=>[route.query.business,route.query.wallet,route.query.booking,route.query.entry],async([bid,wid,booking,entry])=>{if(!data.value||selecting)return;const selected=walletBusinessSelection(data.value,{business:bid,wallet:wid});if(selected!==businessId.value){businessId.value=selected;return}if(wid&&wallets.value.some(w=>String(w.id)===String(wid))&&String(wid)!==walletId.value)walletId.value=String(wid);if(String(entry||'')!==String(filters.value.entry_id||'')){filters.value={...filters.value,entry_id:String(entry||''),page:1};tab.value='ledger'}if(String(booking||'')!==filters.value.booking_id){filters.value={...filters.value,booking_id:String(booking||''),page:1};tab.value='ledger'}})
function openDirectoryWallet(row){tab.value='ledger';router.push({path:'/payment-setup',query:{...route.query,business:String(row.business.id),wallet:row.wallet?String(row.wallet.id):undefined,booking:undefined,entry:undefined}})}
async function action(fn){if(busy.value)return;busy.value=true;error.value='';try{await fn()}catch(e){error.value=e.message}finally{busy.value=false}}
const replacingBank=ref(false)
function editBank(){const source=wallet.value||business.value;replacingBank.value=!source.bank_last4;bank.value={country:source.bank_country||'',bank_name:'',holder:'',iban:'',account:'',routing:'',swift:''};confirmed.value=false;autoPayout.value=source.auto_payout??true;bankOpen.value=true}
async function saveBank(){await action(async()=>{const path=wallet.value?'/admin/business-wallets/'+walletId.value+'/bank':'/admin/business-wallet-banks/'+businessId.value;await call(path,{method:'PUT',body:{bank:bank.value,auto_payout:autoPayout.value,confirmed:confirmed.value}});bankOpen.value=false;await load()})}
async function openReview(p){await action(async()=>{review.value=admin.value?await call(`/admin/business-payouts/${p.id}`):{payout:p,wise:p.wise,bank:{bank_name:p.bank_name,account:'•••• '+p.bank_last4,country:p.bank_country},can_use_wise:false,can_pay:false};notes.value='';confirmed.value=false;replacementConfirmed.value=false;receipt.value=null})}
async function markPaid(){await action(async()=>{const body=new FormData();body.append('fingerprint',review.value.fingerprint);body.append('confirmed',confirmed.value?'1':'0');body.append('notes',notes.value);if(receipt.value)body.append('receipt',receipt.value);await call(`/admin/business-payouts/${review.value.payout.id}/paid`,{method:'POST',body});review.value=null;await load()})}
async function cancelPayout(){await action(async()=>{await call(`/admin/business-payouts/${review.value.payout.id}/cancel`,{method:'POST',body:{notes:notes.value}});review.value=null;await load()})}
async function replacePayout(){await action(async()=>{const r=await call(`/admin/business-payouts/${review.value.payout.id}/replacement`,{method:'POST',body:{notes:notes.value,confirmed:replacementConfirmed.value}});review.value=await call(`/admin/business-payouts/${r.payout.id}`);notes.value='';confirmed.value=false;replacementConfirmed.value=false;await load()})}
async function download(p){await action(async()=>{const base=(import.meta.env.VITE_API_URL||'http://localhost:8000/api').replace(/\/$/,'');const r=await fetch(`${base}/admin/business-payouts/${p.id}/receipt`,{headers:{Authorization:`Bearer ${getAdminToken()}`}});if(!r.ok)throw Error('Could not download receipt.');const blob=await r.blob(),url=URL.createObjectURL(blob),a=document.createElement('a');a.href=url;a.download=`payout-${p.id}.${blob.type==='application/pdf'?'pdf':blob.type==='image/png'?'png':'jpg'}`;a.click();setTimeout(()=>URL.revokeObjectURL(url),1000)})}
let timer;onMounted(()=>{load();timer=setInterval(()=>{if(!busy.value&&!review.value&&!bankOpen.value&&!document.hidden)load()},15000)});onUnmounted(()=>{++loadRequest;++entryRequest;clearInterval(timer);clearTimeout(entriesTimer);indexAbort?.abort();entryAbort?.abort()})
const displayWallet=computed(()=>wallet.value||{id:'unsettled',business_id:business.value?.id,currency:walletCurrency,minor_factor:100})
const payoutBank=computed(()=>wallet.value||business.value||{})

const walletTabs=ref(null)
const report=ref(null)
const openRequest=ref(0)
watch(walletId,()=>{report.value=null})
async function showRecord(id){
  report.value=null
  openRequest.value++
  tab.value='ledger'
  filters.value={sort:'date',direction:'desc',from:'',to:'',channel:'',type:'',state:'',search:'',booking_id:'',entry_id:String(id),page:1}
  await router.push({query:{...route.query,business:businessId.value,wallet:walletId.value,entry:String(id),booking:undefined}})
  await nextTick()
  walletTabs.value?.scrollIntoView({block:'start'})
}
async function showUnderProcess(state='held') {
  tab.value='ledger'
  filters.value={from:'',to:'',channel:'',type:'',state,search:'',booking_id:'',page:1}
  await nextTick()
  walletTabs.value?.scrollIntoView({behavior:'smooth',block:'start'})
}
async function showPayouts(status=''){tab.value='payouts';payoutPeriod.value='';payoutStatus.value=status;await nextTick();walletTabs.value?.scrollIntoView({behavior:'smooth',block:'start'})}
async function showEntryPayout(id){
  await showPayouts()
  const payout = detail.value?.payouts?.find(p => String(p.id) === String(id))
  if (payout) report.value={payout}
  else if (id && walletId.value) {
    try {
      const result = await call('/admin/business-wallets/'+walletId.value+'/entries', {query:{payout_id:id}})
      if (result.payouts.length) report.value={payout:result.payouts[0]}
      else error.value = 'This payout record is unavailable.'
    } catch (e) { error.value = e.message }
  }
}
// An inbox or email link must open only its own business, wallet and request.
watch(()=>[route.query.report,route.query.business,route.query.wallet,businessId.value,walletId.value,detail.value],async ([id,bid,wid,b,w,loaded],old,onCleanup)=>{
  if(!loaded || !/^\d+$/.test(String(id)) || bid!==b || wid!==w)return
  let cancelled=false
  onCleanup(()=>{cancelled=true})
  try{
    const payout=loaded.payouts?.find(p=>String(p.id)===id) ||
       (await call('/admin/business-wallets/'+w+'/entries',{query:{payout_id:id}})).payouts.find(p=>String(p.id)===id)
    if(cancelled)return
    if(payout)report.value={payout}
    else error.value='This payout is unavailable in this wallet.'
    await router.replace({query:{...route.query,report:undefined}})
  }catch(e){if(!cancelled)error.value=e.message}
})
const manualPending=computed(()=>admin.value&&review.value?.payout.status==='pending'&&!review.value?.can_use_wise&&!review.value?.wise)
const bankLabels={holder:'Account holder',country:'Bank country',bank_name:'Bank',iban:'IBAN',account:'Account number',routing:'Routing / branch code',swift:'SWIFT / BIC'}
</script>
<template><div class="page business-wallet">
 <header class="page-header wallet-header"><div><h1>{{admin?'Online wallets':'Online wallet'}}</h1><p>{{admin?'View business payouts and transactions in AUD.':'View your payouts and transactions in AUD.'}}</p></div><div class="wallet-header-actions"><button v-if="data?.can_edit_schedule" class="btn wallet-schedule" @click="scheduleSaved=false;scheduleOpen=true"><CalendarClock :size="16"/> Payout schedule</button><button v-if="admin&&data" class="btn btn-primary payout-requests-button" :aria-expanded="queueOpen" @click="toggleQueue"><Landmark :size="16"/> Payout requests <span class="wallet-count">{{businessQueue.length}}</span></button><button class="btn" :disabled="busy" @click="load"><RefreshCw :size="16"/> Refresh</button></div></header>
 <ProviderPayoutSettings v-if="scheduleOpen && data?.can_edit_schedule" :business="business" @close="scheduleOpen=false" @saved="savedSchedule"/>
 <p v-if="scheduleSaved" role="status" class="schedule-saved">Payout schedule saved.<button aria-label="Dismiss" @click="scheduleSaved=false"><X :size="16"/></button></p>
 <p v-if="error" class="wallet-error" role="alert">{{error}}</p><p v-if="!data" role="status">Loading wallets…</p>
 <template v-else>
  <div class="wallet-context"><label v-if="admin">Business<select v-model="businessId"><option value="">All businesses</option><option v-for="b in data.businesses" :key="b.id" :value="String(b.id)">{{b.name}}</option></select></label><div v-else class="wallet-business-name"><Landmark :size="18"/><strong>{{business?.name}}</strong></div><span class="wallet-live"><span/> Updates automatically</span></div>
  <section v-if="admin&&queueOpen" class="payout-queue"><div class="queue-heading"><div><h2>Payout requests</h2><p>{{business?.name||'All businesses'}} · approvals, transfers in progress and returns that need attention.</p></div><div class="queue-filters"><label>Find a request<input v-model="queueSearch" placeholder="Business, request or period"/></label><label>Status<select v-model="queueStatus"><option value="">All active requests</option><option v-for="(label,key) in activePayoutLabels" :key="key" :value="key">{{label}}</option></select></label></div></div><div class="wallet-table"><table><thead><tr><th>Business</th><th>Period</th><th>Status</th><th class="number">Payout amount</th><th></th></tr></thead><tbody><tr v-for="p in queue" :key="p.id" class="wallet-data-row"><td class="wallet-row-title">{{p.business_name}}<small>Request #{{p.id}}</small></td><td data-label="Period">{{p.period_label||p.cycle}}</td><td data-label="Status"><span class="payout-state" :class="payoutStage(p)">{{payoutLabel(p)}}</span></td><td class="number" data-label="Payout amount">{{formatAmount(p.amount_minor,p.currency,p.minor_factor)}}</td><td><button class="btn btn-primary" :disabled="busy" @click="reviewQueued(p)">{{p.wise?.submitted_at?'View transfer':'Review payout'}}</button></td></tr><tr v-if="!queue.length"><td colspan="5" class="wallet-empty">{{queueSearch||queueStatus?'No requests match your search.':'No active payout requests for this selection. Requests follow each wallet’s schedule.'}}</td></tr></tbody></table></div></section>
  <WalletDirectory v-if="admin&&!businessId" :data="data" @open="openDirectoryWallet"/>
  <template v-if="business">
   <section class="bank-destination" :class="{missing:!payoutBank.bank_last4}" aria-label="Payout bank account">
     <Landmark :size="21" aria-hidden="true"/>
     <div><strong>{{payoutBank.bank_last4 ? 'Payout bank ending '+payoutBank.bank_last4 : 'Bank account needed for payouts'}}</strong>
       <p v-if="!payoutBank.bank_last4">{{business.can_edit_bank ? 'Add the account where you want to receive your payouts.' : 'A business owner needs to add the receiving bank account.'}}</p>
     </div>
     <button v-if="business.can_edit_bank" type="button" :class="payoutBank.bank_last4?'wallet-text-button':'btn btn-primary'" @click="editBank">{{payoutBank.bank_last4?'Manage bank details':'Add bank account'}}</button>
     <button class="wallet-text-button wallet-rules-trigger" :aria-expanded="rulesOpen" @click="rulesOpen=!rulesOpen">How payouts work <ChevronDown :size="14"/></button>
   </section>
   <div v-if="rulesOpen" class="wallet-rules"><h2>How this wallet works</h2><p>Stripe transfers cleared funds to the pooled bank account on Wednesdays. Bank delays can affect timing. After each period closes, Bookboll requests eligible funds automatically and reviews each transfer. Refunds, fees and earlier requests reduce the available balance.</p><p>Full online payments deduct Bookboll’s fee and actual Stripe processing costs from provider earnings. For deposit + on-arrival bookings, Bookboll covers Stripe costs. Dispute fees and exchange differences follow the payment’s original processing-fee payer.</p><p>Wallet balances are in AUD. System fees in another currency use your latest verified Stripe settlement rate, saved once. If no rate is available, the fee stays pending. Open a transaction to see the original amount and saved conversion. Bank changes apply to future requests; existing requests keep their saved account.</p><p v-if="wallet" class="wallet-help">Opening balance: zero on {{date(wallet.created_at)}}. Earlier payments stay in their original records.</p><p v-else>No settled funds yet. Offline fees appear below while they await conversion. Your AUD wallet opens after the first settlement. You can add bank details now.</p></div>
   <ProviderWalletOverview :key="displayWallet.id" :wallet="displayWallet" :bank="payoutBank" :balances="balances" :overview="detail?.overview" :reviewable="admin && !!reviewTarget" :needs-attention="allPayouts.some(p=>p.status==='pending' && payoutStage(p)==='needs_review')" @review="reviewTarget && openReview(reviewTarget)" @available="showUnderProcess('available')" @processing="showUnderProcess()" @payouts="showPayouts" @entry="showRecord" @report="report={}"/>
   <ProviderWalletReport v-if="report && wallet" :wallet="wallet" :payout="report.payout" @close="report=null" @receipt="download" @entry="showRecord"/>

   <div v-if="balances.awaiting_payout_minor>0 && balances.available_minor<0" class="wallet-attention" role="status"><Info :size="17"/><p>Refunds or charges reduced the funds for a pending payout. Bookboll must review that request before it can be sent. <button class="wallet-text-button" @click="showPayouts('pending')">View payout requests →</button></p></div>

   <div v-if="balances.processing_costs_pending" class="wallet-attention"><Info :size="17"/><div><p v-if="balances.processing_costs_pending">{{balances.processing_costs_pending}} settlements or fee conversions awaiting confirmation. Payouts resume once resolved.</p></div></div>
   <div v-if="balances.payout_return_pending_minor>0" class="wallet-attention"><Info :size="16"/><p>{{money(balances.payout_return_pending_minor)}} in sent transfers needs return confirmation. These funds remain deducted until Wise confirms the credit. <button class="wallet-text-button" @click="showPayouts('pending')">View affected payouts →</button></p></div>

  </template>
  <details v-if="pendingSettlements.length" class="pending-debts" open><summary><Clock3 :size="17"/><strong>{{pendingSettlements.length}} online payments being settled</strong><ChevronDown :size="16"/></summary><p>Stripe is confirming the settlement amount and fees. These payments are not yet included in the wallet balance.</p><ul><li v-for="p in pendingSettlements" :key="p.payment_id"><router-link :to="{path:'/payments',query:{payment:String(p.payment_id)}}">View payment #{{p.payment_id}} ↗</router-link><strong>{{p.currency}} {{Number(p.amount).toFixed(2)}}</strong></li></ul></details>
  <details v-if="pendingDebts.length" class="pending-debts" open><summary><Info :size="17"/><strong>{{pendingDebts.length}} offline fees awaiting conversion</strong><ChevronDown :size="16"/></summary><p>Each fee is converted once using this business’s next actual Stripe settlement rate for the original currency. Payouts wait until conversion is complete.</p><ul><li v-for="d in pendingDebts" :key="d.id"><span><router-link v-if="d.booking_id" :to="{path:'/bookings',query:{booking:String(d.booking_id)}}">{{d.booking_ref}} ↗</router-link><router-link v-else-if="d.member_id && d.receipt_id" :to="{path:'/payments',query:{member:d.member_id,memberReceipt:d.receipt_id}}">Receipt #{{d.receipt_id}} ↗</router-link><template v-else>{{d.booking_ref}}</template><small>{{date(d.created_at)}}</small></span><strong>{{formatAmount(d.amount_minor,d.currency,d.minor_factor)}}</strong></li></ul></details>
  <template v-if="business">
   <nav ref="walletTabs" class="wallet-tabs" aria-label="Wallet sections"><button :aria-current="tab==='ledger'?'page':undefined" @click="tab='ledger'">Transactions <span v-if="detail?.entries">{{detail.entries.total}}</span></button><button :aria-current="tab==='payouts'?'page':undefined" @click="tab='payouts'">Payout history <span v-if="(detail?.payouts||[]).some(p=>p.status==='pending')">{{(detail?.payouts||[]).filter(p=>p.status==='pending').length}} pending</span></button></nav>
   <WalletActivity :open-request="openRequest" v-if="tab==='ledger'" :key="displayWallet.id" :wallet="displayWallet" :detail="detail" :admin="admin" :loading="entriesLoading" v-model:filters="filters" @updated="load" @payouts="showEntryPayout"/>
   <section v-else class="wallet-payouts"><div class="payout-heading"><div><h2>Payout history</h2><p>Sent to bank · <strong>{{money(sentTotal(payoutRows))}}</strong></p><small v-if="allPayouts.length===100">Showing the latest 100 requests</small></div>
    <label>Period<select v-model="payoutPeriod"><option value="">All listed periods</option><option v-for="period in periods" :key="period" :value="period">{{period}}</option></select></label>
    <label>Status<select v-model="payoutStatus"><option value="">All requests</option><option value="pending">Approval / processing</option><option v-for="(label,key) in payoutLabels" :key="key" :value="key">{{label}}</option></select></label></div><div class="wallet-table"><table><thead><tr><th>Period</th><th>Receiving bank</th><th>Status</th><th class="number">Amount</th><th>Notes / receipt</th><th></th></tr></thead><tbody><tr v-for="p in payoutRows" :key="p.id" class="wallet-data-row"><td data-label="Period">{{p.period_label||p.cycle}}<small>Request #{{p.id}}</small></td><td data-label="Receiving bank">{{p.bank_name}}<small>{{p.bank_country}} · ending {{p.bank_last4}}</small></td><td data-label="Status"><span class="payout-state" :class="payoutStage(p)">{{payoutLabel(p)}}</span><small v-if="p.wise">{{p.wise.external_id?'Wise #'+p.wise.external_id:'Quote ready'}} · Fee {{money(p.wise.fee_minor)}}</small><small v-if="p.paid_at">{{date(p.paid_at)}}</small></td><td class="number" data-label="Payout amount">{{money(p.amount_minor)}}<small v-if="p.wise?.status==='returned'">{{money(p.wise.returned_minor)}} returned to wallet</small><small v-else-if="p.wise&&!p.wise.resolved_at">Quoted bank amount {{money(p.wise.target_minor)}}</small></td><td data-label="Notes / receipt">{{p.notes||'—'}}<button v-if="p.has_receipt" class="btn btn-sm" @click="download(p)"><Download :size="14"/> Receipt</button></td><td><button class="btn btn-sm" @click="report={payout:p}">Track payout</button><button v-if="admin||p.wise" class="btn btn-primary" @click="openReview(p)">{{admin&&p.status==='pending'&&!p.wise?.submitted_at?'Review payout':'View request'}}</button></td></tr><tr v-if="!payoutRows.length"><td colspan="6" class="wallet-empty"><Landmark :size="25"/><h3>{{payoutStatus?'No matching payout requests':'No payouts yet'}}</h3><p>Eligible funds are requested after each payout period closes. Completed transfers and receipts will appear here.</p></td></tr></tbody></table></div></section>
  </template>
 </template>
<div v-if="bankOpen||review" class="modal-backdrop"><form v-dialog-focus="closeManagement" class="modal wallet-dialog" role="dialog" aria-modal="true" aria-labelledby="provider-payout-heading" @submit.prevent="bankOpen?(replacingBank && confirmed && saveBank()):manualPending&&markPaid()"><header class="modal-header"><div><h2 id="provider-payout-heading">{{bankOpen?'Receiving bank account':admin?'Review bank payout':'Payout details'}}</h2><p>{{business?.name}} · {{wallet?.currency}} <strong v-if="review">{{money(review.payout.amount_minor)}} · {{review.payout.period_label||review.payout.cycle}}</strong></p></div><button type="button" class="btn-icon" :disabled="busy" aria-label="Close" @click="closeManagement"><X/></button></header><div class="modal-body"><p v-if="error" class="wallet-error" role="alert">{{error}}</p><template v-if="bankOpen">
  <PayoutRecipient v-if="payoutBank.bank_last4" :bank="{...payoutBank,...payoutBank.recipient}" :currency="wallet?.currency" label="Current receiving bank"/>
  <button v-if="!replacingBank" type="button" class="btn" @click="replacingBank=true"><Landmark :size="16"/> Replace bank account</button>
  <template v-else>
   <BusinessBankFields :form="bank" :countries="data.countries"/><label class="check"><input v-model="autoPayout" type="checkbox"/> Request payouts automatically when funds are eligible</label><label class="check"><input v-model="confirmed" type="checkbox" required/> These details belong to this business and can receive payouts{{wallet?.currency?' in '+wallet.currency:''}}. Existing payout requests keep their saved account.</label>
  </template>
 </template>
 <template v-else>
  <PayoutRecipient v-if="review.bank" :bank="review.bank" :currency="review.payout.currency || wallet?.currency" label="Saved with this request"/>
  <PayoutCheck v-if="review.payout_review" :review="review.payout_review" :manual="manualPending" :busy="busy" :refreshable="review.can_use_wise" @refresh="openReview(review.payout)"/><ProviderWisePayout :blocked="!review.can_pay" v-if="review.can_use_wise||review.wise" :payout="review.payout" :transfer="review.wise" :can-send="review.can_use_wise" @updated="refreshPayout"/><p v-if="manualPending && review.can_pay">Transfer to the account saved with this request, then record the completed transfer.</p><details v-if="admin" class="recipient-details" :open="manualPending"><summary>Bank details</summary><dl><template v-for="(value,key) in review.bank" :key="key"><dt>{{bankLabels[key]||key}}</dt><dd>{{value||'—'}}</dd></template></dl></details><template v-if="manualPending"><p v-if="!review.can_pay && !review.payout_review" class="wallet-error">This request cannot be paid while Stripe settlement or fee conversion is pending or the available balance is insufficient. Wait for confirmation; if the balance has fallen, cancel the request and review a replacement with its recalculated balance.</p><label>Notes<textarea v-model="notes" maxlength="2000" placeholder="Transfer reference or cancellation reason"/></label><label>Receipt (optional, PDF/JPG/PNG, 5 MB)<input type="file" accept="application/pdf,image/png,image/jpeg" @change="receipt=$event.target.files?.[0]||null"/></label><label class="check"><input v-model="confirmed" type="checkbox" :disabled="!review.can_pay"/> I have transferred {{money(review.payout.amount_minor)}} to the account above.</label></template><p v-if="review.payout.status==='cancelled'&&!review.wise" class="wallet-help">This request is cancelled. Its reservation was released. This period won’t retry automatically. Future scheduled requests continue.</p><section v-if="review.can_replace" class="replacement-review"><h3>Create a replacement request</h3><p>The amount is recalculated from the eligible wallet balance. The request uses the business’s current bank details and needs a separate approval before any transfer.</p><label>Reason<textarea v-model="notes" maxlength="2000" placeholder="Why this payout should be retried"/></label><label class="check"><input type="checkbox" v-model="replacementConfirmed"/> Create a new request for review, without sending a transfer.</label><button type="button" class="btn" :disabled="busy||!replacementConfirmed||notes.trim().length<5" @click="replacePayout">Create replacement request</button></section><button v-else-if="review.replacement_id" type="button" class="btn" @click="openReview({id:review.replacement_id})">Open replacement #{{review.replacement_id}}</button></template></div><footer v-if="manualPending || (bankOpen && replacingBank)" class="modal-footer"><button v-if="manualPending" type="button" class="btn" :disabled="busy||notes.trim().length<5" @click="cancelPayout">Cancel request</button><button v-if="bankOpen||manualPending" class="btn btn-primary" :disabled="busy||!confirmed||(review&&!review.can_pay)">{{bankOpen?'Save bank details':'Mark as paid'}}</button></footer></form></div>
</div></template>
<style scoped>
.wallet-payouts .payout-heading{display:flex;flex-wrap:wrap;align-items:center;gap:14px}
.wallet-payouts .payout-heading>div{flex:1 1 210px}
.wallet-payouts .payout-heading select{max-width:100%;min-height:42px}
.queue-filters{display:flex;gap:12px;flex-wrap:wrap}.queue-filters label{width:auto;max-width:none;min-width:180px}.replacement-review{border-top:1px solid var(--border);margin-top:20px;padding-top:18px}.replacement-review h3{font-size:15px}.replacement-review p{font-size:12px;line-height:1.7;color:var(--text-secondary)}.payout-state.approval,.payout-state.processing,.payout-state.return_pending,.payout-state.needs_review,.payout-state.cancellation_pending{background:var(--warning-bg);color:var(--warning-ink)}.payout-state.sent,.payout-state.returned{background:var(--positive-bg);color:var(--positive-ink)}

.business-wallet{max-width:1500px}.wallet-header h1{font-size:26px;letter-spacing:-.65px;margin:0}.wallet-header p{color:var(--text-muted);font-size:13px;margin:8px 0 0;line-height:1.6}.wallet-header-actions{display:flex;gap:8px;flex-wrap:wrap}.wallet-count{padding:2px 6px;background:var(--primary-soft);color:var(--primary);font-size:11px;border-radius:4px}.wallet-context{display:flex;align-items:end;gap:16px;margin:0 0 20px}.wallet-context label,.queue-heading label,.payout-heading label,.wallet-dialog label{display:flex;flex-direction:column;gap:7px;font-size:12px;font-weight:550;color:var(--text-secondary)}.wallet-context label:first-child{width:min(360px,40%)}.wallet-context select{width:100%}.wallet-context label:nth-child(2){min-width:205px}.wallet-live{margin-left:auto;font-size:11px;color:var(--text-muted);display:flex;align-items:center;gap:6px;padding-bottom:12px;white-space:nowrap}.wallet-live>span{width:5px;height:5px;border-radius:50%;background:var(--positive-ink)}.wallet-business-name{display:flex;align-items:center;gap:9px;padding-bottom:11px}.wallet-overview{display:grid;grid-template-columns:1.35fr 1fr 1fr;background:var(--surface);border:1px solid var(--border);border-radius:12px;overflow:hidden}.wallet-balance,.wallet-metric{padding:22px 26px;text-align:left;color:var(--text);border:0;background:transparent;display:flex;flex-direction:column;align-items:flex-start;gap:12px}.wallet-balance{border-left:3px solid var(--primary)}.wallet-balance>span,.wallet-metric>span{font-size:12px;color:var(--text-secondary)}.wallet-balance>strong{font-size:32px;letter-spacing:-.8px;font-variant-numeric:tabular-nums}.wallet-metric{border-left:1px solid var(--border)}.wallet-metric>span{display:flex;align-items:center;gap:7px}.wallet-metric>span>svg:last-child{color:var(--text-muted)}.wallet-metric>strong{font-size:26px;font-variant-numeric:tabular-nums;letter-spacing:-.5px;line-height:1.45}.metric-heading{display:flex;align-items:center;justify-content:space-between;gap:6px;align-self:stretch;font-size:13px;font-weight:600;color:var(--text-secondary)}.metric-heading :deep(.infotip){width:28px;height:28px}.wallet-metric .wallet-text-button{margin-top:auto}.wallet-overview small{font-size:11px;color:var(--text-muted);line-height:1.5}.wallet-forecast{grid-column:1/-1;display:flex;align-items:center;justify-content:space-between;gap:20px;padding:14px 26px;border-top:1px solid var(--border);background:var(--bg)}.wallet-forecast strong{font-size:14px;font-variant-numeric:tabular-nums}.wallet-forecast strong span{font-weight:400;color:var(--text-secondary);font-size:12px}.wallet-forecast small{display:block;margin-top:4px}.wallet-auto{font-size:11px;color:var(--text-muted);white-space:nowrap}.wallet-attention{display:flex;gap:9px;align-items:flex-start;padding:12px 16px;background:var(--warning-bg);color:var(--warning-ink);font-size:12px;border-radius:8px;margin-top:12px}.wallet-attention svg{flex-shrink:0;margin-top:2px}.wallet-attention p{margin:0;line-height:1.7}.wallet-bank-line{display:flex;align-items:center;gap:9px;font-size:12px;padding:17px 0;color:var(--text-secondary);flex-wrap:wrap}.wallet-owner-note{font-size:11px;color:var(--text-muted)}.wallet-text-button{display:inline-flex;align-items:center;gap:5px;border:0;background:transparent;padding:3px 0;color:var(--primary);cursor:pointer;font-size:12px}.wallet-rules-trigger{margin-left:auto;color:var(--text-muted)}.wallet-rules{padding:20px 24px;background:var(--surface);border:1px solid var(--border);border-radius:9px;margin-bottom:18px}.wallet-rules h2{font-size:15px;margin-top:0}.wallet-rules p{max-width:90ch;font-size:12px;line-height:1.7;color:var(--text-secondary)}.wallet-help{color:var(--text-muted)!important}.wallet-tabs{display:flex;gap:24px;border-bottom:1px solid var(--border);margin-top:6px}.wallet-tabs button{display:flex;align-items:center;gap:8px;padding:14px 0;border:0;border-bottom:2px solid transparent;background:transparent;color:var(--text-muted);font-size:13px;font-weight:600;cursor:pointer}.wallet-tabs button[aria-current=page]{border-bottom-color:var(--info-ink);color:var(--info-ink)}.wallet-tabs span{font-size:10px;font-weight:500;padding:2px 6px;border-radius:4px;background:var(--bg-subtle);color:var(--text-muted)}.payout-queue,.wallet-payouts{border:1px solid var(--border);border-radius:12px;background:var(--surface);overflow:hidden}.payout-queue{margin-bottom:22px}.wallet-payouts{border-radius:0 0 12px 12px}.queue-heading,.payout-heading{display:flex;align-items:center;justify-content:space-between;gap:20px;padding:20px}.queue-heading h2,.payout-heading h2{font-size:16px;margin:0}.queue-heading p,.payout-heading p{font-size:12px;line-height:1.6;color:var(--text-muted);margin:6px 0 0}.queue-heading label{width:260px;max-width:40%}.payout-heading label{width:180px}.wallet-table{overflow:auto}.wallet-table table{width:100%;border-collapse:collapse;font-size:12px}.wallet-table th{text-align:left;background:var(--bg);color:var(--text-muted);font-weight:500;white-space:nowrap}.wallet-table th,.wallet-table td{padding:16px 20px;border-bottom:1px solid var(--border);vertical-align:middle}.wallet-table small{display:block;color:var(--text-muted);margin-top:6px;font-size:11px;line-height:1.6}.wallet-table .number{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}.wallet-table td .btn{margin-top:8px}.payout-state{display:inline-block;border-radius:5px;padding:4px 8px;background:var(--bg);color:var(--text-muted);text-transform:capitalize;font-size:11px}.payout-state.pending{background:var(--warning-bg);color:var(--warning-ink)}.payout-state.paid{background:var(--positive-bg);color:var(--positive-ink)}.wallet-empty{text-align:center;padding:38px!important;color:var(--text-muted)}.wallet-empty h3{font-size:15px;color:var(--text);margin-bottom:8px}.wallet-empty p{max-width:58ch;margin:0 auto;line-height:1.7}.wallet-welcome{text-align:center;border:1px solid var(--border);border-radius:12px;padding:56px 24px;background:var(--surface)}.wallet-welcome>svg{color:var(--primary)}.wallet-welcome h2{font-size:20px}.wallet-welcome p{font-size:13px;line-height:1.7;color:var(--text-muted);max-width:56ch;margin:14px auto}.wallet-welcome button{margin-top:10px}.pending-debts{margin:14px 0;padding:16px 20px;background:var(--warning-bg);border:1px solid var(--warning-border);border-radius:9px}.pending-debts summary{display:flex;align-items:center;gap:9px;cursor:pointer;list-style:none;font-size:12px;color:var(--warning-ink)}.pending-debts summary::-webkit-details-marker{display:none}.pending-debts summary>svg:last-child{margin-left:auto}.pending-debts[open] summary>svg:last-child{transform:rotate(180deg)}.pending-debts p{font-size:12px;line-height:1.7;max-width:80ch;color:var(--text-secondary)}.pending-debts ul{list-style:none;padding:0;margin:12px 0 0}.pending-debts li{display:flex;justify-content:space-between;gap:20px;padding:10px 0;font-size:12px;border-top:1px solid var(--warning-border)}.pending-debts small{display:block;font-size:11px;color:var(--text-muted);margin-top:5px}.wallet-error{padding:14px;background:var(--danger-bg);color:var(--danger-ink);border:1px solid var(--danger-border);border-radius:8px;font-size:13px;line-height:1.6}.wallet-dialog{width:min(720px,95vw);max-height:92dvh}.wallet-dialog .modal-body{display:flex;flex-direction:column;gap:20px;overflow:auto}.wallet-dialog .check{flex-direction:row;align-items:start;line-height:1.6;font-weight:400}.wallet-dialog .check input{width:18px;flex-shrink:0;margin-top:3px}.wallet-dialog dl{display:grid;grid-template-columns:150px 1fr;gap:12px;background:var(--bg);padding:18px;border-radius:8px;font-size:13px}.wallet-dialog dt{color:var(--text-muted)}.wallet-dialog dd{margin:0;overflow-wrap:anywhere}.business-wallet :is(button,input,select,textarea,summary):focus-visible{outline:2px solid var(--primary);outline-offset:3px}
@media(max-width:900px){.wallet-header{align-items:flex-start!important;gap:14px;flex-wrap:wrap}.wallet-balance,.wallet-metric{padding:20px}.wallet-balance>strong{font-size:28px}.wallet-metric>strong{font-size:24px}.wallet-live{display:none}.wallet-overview{grid-template-columns:1.2fr 1fr 1fr}.wallet-context label:first-child{width:auto;flex:1}.wallet-context label:nth-child(2){min-width:180px}.wallet-auto{white-space:normal;text-align:right;max-width:140px}}
@media(max-width:600px){.wallet-header h1{font-size:24px}.wallet-header-actions{width:100%}.wallet-header-actions .btn{font-size:12px}.wallet-context{flex-wrap:wrap;gap:12px}.wallet-context label:first-child{min-width:100%}.wallet-context label:nth-child(2){width:100%}.wallet-overview{grid-template-columns:1fr 1fr}.wallet-balance{grid-column:1/-1;gap:8px;border-bottom:1px solid var(--border);padding:20px}.wallet-metric{padding:18px 16px;gap:10px;border-left:0}.wallet-metric+button{border-left:1px solid var(--border)}.wallet-metric>strong{font-size:23px}.wallet-metric>span{font-size:11px}.wallet-metric>span>svg:last-child{display:none}.wallet-forecast{padding:16px;align-items:start;flex-direction:column;gap:8px}.wallet-auto{max-width:none;text-align:left}.wallet-rules-trigger{margin-left:0}.wallet-bank-line{gap:8px}.wallet-owner-note{width:100%;padding-left:26px}.queue-heading,.payout-heading{align-items:start;flex-direction:column}.queue-heading label,.payout-heading label{max-width:none;width:100%}.wallet-table table{min-width:650px}.wallet-dialog dl{grid-template-columns:1fr;gap:6px}.wallet-dialog dd{margin-bottom:12px}}

.wallet-overview{grid-template-columns:1.1fr 1fr 1.15fr}.wallet-metric small{line-height:1.7}.wallet-history-link{color:var(--primary)!important;font-size:12px!important;font-weight:600}.wallet-forecast{grid-column:1/-1}.wallet-tabs{scroll-margin-top:100px}.pending-debts a{color:var(--primary);text-decoration:none;font-weight:600}.wallet-forecast strong{font-size:13px}.wallet-forecast small{line-height:1.6}@media(max-width:1100px){.wallet-overview{grid-template-columns:1fr 1fr}.wallet-balance{grid-column:auto}.wallet-metric{border-bottom:1px solid var(--border)}.wallet-bank-payouts{grid-column:1/-1;border-top:1px solid var(--border);border-left:0}}@media(max-width:600px){.wallet-overview{grid-template-columns:1fr}.wallet-balance{grid-column:auto}.wallet-metric{border-left:0!important;text-align:left}.wallet-metric>strong{font-size:25px}.wallet-forecast{align-items:flex-start}}
.bank-destination{display:flex;align-items:center;gap:12px 16px;margin-bottom:16px;color:var(--text-secondary);flex-wrap:wrap;font-size:13px}
.bank-destination.missing{background:var(--warning-bg);border:1px solid var(--warning-ink);border-inline-start-width:4px;border-radius:8px;padding:16px 20px;color:var(--warning-ink)}
.bank-destination p{margin:3px 0 0;color:var(--text-secondary);line-height:1.5}.bank-destination strong{color:var(--text);font-weight:650}
.payout-requests-button .wallet-count{background:#fff;color:#1847c7;font-weight:650}
@media(max-width:600px){.bank-destination.missing{display:grid;grid-template-columns:auto 1fr;align-items:start;padding:14px}.bank-destination.missing button{grid-column:2;justify-self:start;margin:0}.wallet-balance>strong{font-size:28px}}
.wallet-payout-totals{align-self:stretch;margin:0;display:grid;gap:12px}.wallet-payout-totals>div{display:flex;justify-content:space-between;align-items:center;gap:16px}.wallet-payout-totals dt{display:flex;align-items:center;gap:8px;font-size:12px;color:var(--text-secondary)}.wallet-payout-totals dd{margin:0;font-size:16px;font-weight:650;font-variant-numeric:tabular-nums;white-space:nowrap}.wallet-payout-totals small{display:block;font-size:10px;font-weight:400}.wallet-payout-totals .wallet-payout-sent{padding-top:12px;border-top:1px solid var(--border)}.wallet-payout-sent dd{color:var(--positive-ink)}.payout-dot{width:7px;height:7px;border-radius:50%;flex-shrink:0;background:var(--primary)}.payout-dot.approval{background:var(--warning-ink)}.payout-dot.sent{background:var(--positive-ink)}
.wallet-table{position:relative}
@media(max-width:650px){
 .wallet-table table,.wallet-table tbody{display:block;min-width:0;width:100%}.wallet-table thead{display:none}
 .wallet-table .wallet-data-row{display:grid;gap:12px;padding:18px 16px;border-top:1px solid var(--border)}
 .wallet-table .wallet-data-row td{display:block;padding:0!important;border:0;min-width:0;text-align:start;white-space:normal;overflow-wrap:anywhere}
 .wallet-data-row td[data-label]{display:grid;grid-template-columns:minmax(85px,.7fr) minmax(0,1fr);gap:6px 12px;align-items:start}
 .wallet-data-row td[data-label]::before{content:attr(data-label);color:var(--text-muted);grid-column:1;grid-row:1 / span 4;font-size:12px}
 .wallet-data-row td[data-label]>small{grid-column:2;margin:0}.wallet-data-row .payout-state{justify-self:start}
 .wallet-table td .btn{min-height:44px;margin:0;width:100%}.wallet-row-title{font-weight:650;font-size:14px}
 .queue-filters,.queue-filters label{width:100%;min-width:0}.queue-heading,.payout-heading{padding:18px 16px}
}
.business-wallet .wallet-text-button{color:var(--info-ink)}
@media(max-width:600px){
 .business-wallet .wallet-tabs{gap:14px;align-items:stretch}
 .wallet-tabs button{font-size:12px;gap:5px}
 .wallet-header p{display:none}
 .wallet-header .wallet-header-actions{justify-content:space-between}
 .wallet-header .wallet-header-actions .btn{min-height:44px}
}
.schedule-saved{display:flex;align-items:center;gap:12px;color:var(--positive-ink);font-size:14px}.schedule-saved button{display:flex;background:none;border:none;color:inherit;cursor:pointer;padding:8px}
@media(max-width:600px){.wallet-header-actions .wallet-schedule{order:1;width:100%;justify-content:center}}
.wallet-dialog .recipient-details summary{cursor:pointer;min-height:42px;display:flex;align-items:center;color:var(--info-ink);font-weight:600}
.wallet-dialog .recipient-details summary::before{content:'▸';margin-inline-end:8px}.wallet-dialog .recipient-details[open] summary::before{content:'▾'}
.wallet-dialog .recipient-details dd{overflow-wrap:anywhere}
.wallet-dialog .modal-body>*{min-width:0}
</style>
