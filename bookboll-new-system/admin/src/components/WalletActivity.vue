<script setup>
import StatementSortButton from './StatementSortButton.vue'
import WalletDrawer from "./WalletDrawer.vue"
import WalletAmount from './WalletAmount.vue'
import { walletEntryQuote, walletStatusTone } from '../lib/walletAmounts.js'
import RefundAttribution from './RefundAttribution.vue'
import HandoverReceiptDetails from './HandoverReceiptDetails.vue'
import { computed, ref, watch, onUnmounted, nextTick } from 'vue'
import { Wallet, ArrowDownLeft, Undo2, HandCoins, Landmark, Percent, List } from 'lucide-vue-next'
import { Search, SlidersHorizontal, X, ArrowUpRight, ChevronRight, Copy, Check, CalendarDays, ReceiptText } from 'lucide-vue-next'
import BookingDetailModal from './BookingDetailModal.vue'
import StripeProcessingCost from './StripeProcessingCost.vue'
import { apiFetch } from '../lib/api.js'
import { originalEntryFee, originalPlatformFee, processingEquivalent, netEquivalent } from '../lib/settlementEstimates.js'
import InfoTip from './InfoTip.vue'
import { walletMoney } from '../lib/walletDirectory.js'
import { shortPaymentRef } from '../lib/paymentReport.js'
import TransactionCustomer from './TransactionCustomer.vue'
import RecordLinks from './RecordLinks.vue'
import { dialogFocus as vDialogFocus } from '../lib/dialogFocus.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP } from '../lib/permissions.js'

const props = defineProps({ openRequest:Number, wallet: Object, detail: Object, filters: Object, loading: Boolean, admin: Boolean })
const emit = defineEmits(['update:filters','updated','payouts'])
const { can } = useCurrentUser()
const focusedStatement=ref(''), tableElement=ref(null)
const selected=ref(null),bookingId=ref(null),moreFilters=ref(false),copied=ref(false)
const customerRecord=ref(null), recordError=ref('')
watch(()=>[props.wallet.id,selected.value?.id],async ([wallet,id],old,onCleanup)=>{
  let active=true
  onCleanup(()=>{active=false})
  customerRecord.value=null;recordError.value=''
  if(!id || !(selected.value.payment_id || selected.value.booking_id || selected.value.metadata?.member_payment_id))return
  const r=await apiFetch('/admin/business-wallets/'+wallet+'/entries/'+id+'/records')
  if(active){if(r.success)customerRecord.value=r.data;else recordError.value=r.message}
})
// Use the parent's scoped result, even when the linked entry is part of a group.
watch([()=>props.filters.entry_id,()=>props.detail?.linkedEntry,()=>props.openRequest],async ([entry,loaded])=>{
  focusedStatement.value=''
  recordError.value=''
  if(!entry || String(entry)!==String(loaded))return
  const rows=props.detail.entries.data
  if(rows.length!==1){recordError.value='This wallet entry is unavailable.';return}
  focusedStatement.value=rows[0].statement_id
  open(rows[0])
  await nextTick()
  tableElement.value?.querySelector('.wa-focused')?.scrollIntoView({block:'center'})
},{immediate:true})
function closeEntry(){
  selected.value=null
  // Keep the linked adjustment visible after closing its details. Clear filters returns to all entries.
}
const search=ref(props.filters.search||'')
let searchTimer
onUnmounted(()=>clearTimeout(searchTimer))
const shortcuts={earnings:'Earnings',refunds:'Refunds',credit:'Customer credit',fees:'Fees',advance:'Advances',payouts:'Payouts'}
const icons={earnings:ArrowDownLeft,refunds:Undo2,credit:Wallet,fees:Percent,advance:HandCoins,payouts:Landmark}
const movementIcon=e=>({payment:ArrowDownLeft,credit_payment:Wallet,advance:HandCoins,refund:Undo2,refund_reversed:Undo2,payout:Landmark,payout_return:Landmark,offline_fee:Percent,dispute_fee:Percent,cancellation_fee:Percent}[e.kind]||ReceiptText)
const feeRate=e=>e.gross_minor>0 && e.platform_minor<0?' · '+Number((-e.platform_minor*100/e.gross_minor).toFixed(2))+'%':''
const types={...shortcuts,credit_payment:'Credit sales',payment:'Online payments',refund:'Refunds only',refund_reversed:'Refund reversals',offline_fee:'Offline system fees',cancellation_fee:'Cancellation fees',dispute_fee:'Stripe dispute fees',payout:'Bank payouts',payout_return:'Payout returns',adjustment:'Adjustments'}
const sources={marketplace:'Marketplace',site:'Own website',admin:'Dashboard',dashboard:'Dashboard'}
const money = value => walletMoney(value, props.wallet.currency, props.wallet.minor_factor)
const date=v=>v?new Date(v).toLocaleDateString(undefined,{day:'numeric',month:'short',year:'numeric',timeZone:props.wallet.timezone||undefined}):'—'
const time=v=>v?new Date(v).toLocaleTimeString(undefined,{hour:'2-digit',minute:'2-digit',timeZone:props.wallet.timezone||undefined}):''
const bookingDate=v=>v?new Date(String(v).slice(0,10)+'T12:00:00').toLocaleDateString(undefined,{day:'numeric',month:'short',year:'numeric'}):'—'
const original = e => walletMoney(e.metadata.original_amount_minor, e.metadata.original_currency, e.original_minor_factor)
const isMembership = entry => Boolean(entry.metadata?.membership_reference || entry.metadata?.member_payment_id || entry.metadata?.fee_type === 'membership_fee' || (entry.kind === 'offline_fee' && entry.description?.startsWith('Offline membership fee')))
function title(entry) {
  if (entry.kind==='advance') return 'Bookboll covered '+money(entry.advance_minor)
  if (entry.type==='booking_credit_return') return 'Customer credit returned'
  if (entry.kind==='credit_payment') return (isMembership(entry)?'Membership':'Booking')+' paid with Bookboll credit'
  if (entry.kind==='refund' && /membership/i.test(entry.description||'')) return 'Membership refund'
  if (entry.kind==='payment' && entry.booking_count>1) return 'Online payment · '+entry.booking_count+' bookings'
  if (entry.metadata?.handover_lot_id) return entry.metadata.component?.startsWith('backing')?'Financial handover · cash backing':'Financial handover · contract rights'
  if (entry.kind==='dispute_fee') return entry.amount_minor>0?'Stripe dispute fee returned':'Stripe dispute fee'
  if (isMembership(entry)) {
    if (entry.kind === 'payment') return 'Online membership payment'
    if (entry.kind === 'refund') return 'Membership refund'
    if (entry.kind === 'offline_fee' || entry.kind === 'adjustment' && entry.metadata?.member_payment_id) return entry.amount_minor > 0 ? 'Membership system fee reversal' : 'Offline membership system fee'
  }
  return bookingOrWalletTitle(entry)
}
const bookingOrWalletTitle=e=>e.type==='stripe_fx_adjustment'?'Refund exchange-rate adjustment':e.kind==='payment'?(e.channel==='site'?'Website booking':e.channel==='marketplace'?'Marketplace booking':'Online booking payment'):e.kind==='cancellation_fee'?(e.amount_minor>0?'Retained refund fee returned':'Retained refund fee'):({refund:'Booking refund',refund_reversed:'Refund reversed',offline_fee:'Offline booking system fee',payout:'Bank payout',payout_return:'Bank payout returned',adjustment:'Balance adjustment'}[e.kind]||'Wallet adjustment')
function explanation(entry) {
  const membership = isMembership(entry)
  const credit = entry.amount_minor > 0
  switch (entry.kind) {
    case 'dispute_fee': return credit ? 'Stripe returned this dispute fee. The same amount was credited back to your wallet.' : 'Stripe charged this dispute fee to the payment’s original fee payer. It is separate from the disputed booking or membership amount.'
    case 'advance': return 'Bookboll covered the shortfall for the refund. The matching amount owed is already recorded. Future cleared earnings cover it automatically.'
    case 'credit_payment': return 'Bookboll pays your share from customer credit. Nothing else is due for this portion.'
    case 'payment': return 'The customer paid online. This credit is your share after the fees shown in the breakdown.'
    case 'offline_fee':
      if (membership) return credit ? 'The offline membership collection was voided. Its system fee was credited back.' : 'Your team recorded a membership payment received offline. Bookboll deducted the system fee on the amount collected.'
      return credit ? 'A previously deducted offline booking fee was credited back.' : 'Your team added this booking in the dashboard. Bookboll deducted the system fee from your wallet.'
    case 'refund': return 'A customer refund reduced your wallet balance. Open the breakdown to see the amount and any fees returned.'
    case 'refund_reversed': return 'The refund was reversed. The corresponding amount was restored to your wallet.'
    case 'cancellation_fee': return credit ? 'A cancellation fee previously deducted was returned to your wallet.' : 'Bookboll retained a cancellation fee under the terms of the original booking.'
    case 'payout': return 'This amount left your wallet for a bank payout. Open the payout record for the transfer details.'
    case 'payout_return': return 'The bank transfer was returned and the money was credited back to your wallet.'
    default:
      if (entry.type === 'processor_reversal') return 'The payment processor reversed part or all of a payment. This reduces your wallet balance.'
      if (entry.type === 'processor_recovery') return 'The payment processor restored funds from an earlier reversal.'
      return credit ? 'This adjustment adds money to your wallet. Open the entry for its recorded details.' : 'This adjustment changes your wallet balance. Open the entry for its recorded details.'
  }
}
function viewPayout(entry) {
  closeEntry()
  emit('payouts', entry.payout_id)
}
const held=e=>['payment','credit_payment'].includes(e.kind) && ['Under process','Awaiting Stripe confirmation','Awaiting Wednesday payout','Transfer in progress','Transfer delayed'].includes(e.statement_status)
const mayOpen=e=>e.can_view_booking&&[CAP.VIEW_BOOKINGS,CAP.MANAGE_BOOKINGS,CAP.VIEW_CALENDAR].some(cap=>can(cap))
const selectedQuote = computed(() => walletEntryQuote(selected.value, props.wallet.currency))
const entries=computed(()=>props.detail?.entries?.data||[])
watch(entries,rows=>{if(selected.value){const fresh=rows.find(e=>e.statement_id===selected.value.statement_id);if(fresh)selected.value=fresh}})
const pagination=computed(()=>props.detail?.entries||{})
const filterCount=computed(()=>['from','to','channel','type','state'].filter(k=>props.filters[k]).length)
const filtered=computed(()=>filterCount.value||props.filters.search||props.filters.booking_id||props.filters.entry_id)
const invalidDates=computed(()=>props.filters.from&&props.filters.to&&props.filters.from>props.filters.to)
function sortBy(field){emit('update:filters',{...props.filters,sort:field,direction:(props.filters.sort||'date')===field&&(props.filters.direction||'desc')==='desc'?'asc':'desc',page:1})}
function setFilter(k,v){emit('update:filters',{...props.filters,[k]:v,page:1})}
function clearFilters(){clearTimeout(searchTimer);search.value='';emit('update:filters',{from:'',to:'',channel:'',type:'',state:'',search:'',booking_id:'',page:1})}
function searchChanged(){clearTimeout(searchTimer);searchTimer=setTimeout(()=>setFilter('search',search.value.trim()),300)}
function clearSearch(){clearTimeout(searchTimer);search.value='';setFilter('search','')}
watch(()=>props.filters.search,v=>{if(v!==search.value.trim())search.value=v||''})
watch(()=>props.wallet.id,()=>{clearTimeout(searchTimer);selected.value=null;bookingId.value=null})
function related(e){clearTimeout(searchTimer);search.value='';emit('update:filters',{from:'',to:'',channel:'',type:'',state:'',search:'',booking_id:e.booking_id,page:1});selected.value=null}
function openBooking(e){bookingId.value=String(e.booking_id)}
function closeBooking(options={}){bookingId.value=null;if(options.navigating)selected.value=null}
function open(e){selected.value=e;copied.value=false}
async function copyReference(){try{await navigator.clipboard.writeText(selected.value.booking?.booking_id||selected.value.payment?.payment_id||String(selected.value.id));copied.value=true}catch{copied.value=false}}
function dateRange(value){
 const parts=new Intl.DateTimeFormat('en-CA',{timeZone:props.wallet.timezone||undefined,year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(new Date()),get=k=>parts.find(p=>p.type===k).value
 const end=get('year')+'-'+get('month')+'-'+get('day');let from=end
 if(value==='month')from=end.slice(0,7)+'-01'
 if(value==='last30'){const start=new Date(end+'T12:00:00Z');start.setUTCDate(start.getUTCDate()-29);from=start.toISOString().slice(0,10)}
 return {from:value==='all'?'':from,to:value==='all'?'':end}
}
const periods={all:'All time',month:'This month',last30:'Last 30 days'}
const activePeriod=computed(()=>Object.keys(periods).find(key=>{
 const range=dateRange(key)
 return range.from===(props.filters.from||'')&&range.to===(props.filters.to||'')
})||'custom')
function period(key){
 if(key==='custom'){moreFilters.value=true;return}
 emit('update:filters',{...props.filters,...dateRange(key),page:1})
}
</script>
<template>
<section class="wa" aria-label="Wallet transactions">
  <div class="wa-compact">
    <select aria-label="Transaction type" :value="filters.type||''" @change="setFilter('type',$event.target.value)">
      <option value="">All transactions</option>
      <option v-for="(label,key) in types" :key="key" :value="key">{{label}}</option>
    </select>
    <select aria-label="Transaction dates" :value="activePeriod" @change="period($event.target.value)">
      <option v-for="(label,key) in periods" :key="key" :value="key">{{label}}</option>
      <option value="custom">Custom dates</option>
    </select>
  </div>
  <nav class="wa-quick" aria-label="Transaction type">
    <button :aria-pressed="!filters.type" @click="setFilter('type','')"><List :size="15"/>All</button>
    <button v-for="(label,key) in shortcuts" :key="key" :aria-pressed="filters.type===key" @click="setFilter('type',key)"><component :is="icons[key]" :size="15"/>{{label}}</button>
  </nav>
  <small v-if="filters.type==='fees'" class="wa-muted">Sales include their fees. Open a transaction to see each deduction.</small>
  <div class="wa-periods"><span>Transaction dates</span><button v-for="(label,key) in periods" :key="key" :aria-pressed="activePeriod===key" @click="period(key)">{{label}}</button></div>
 <p v-if="recordError && !selected" role="alert">{{ recordError }}</p>
 <div class="wa-toolbar">
  <label class="wa-search"><Search :size="17"/><input v-model="search" @input="searchChanged" aria-label="Search wallet transactions" placeholder="Search by reference" maxlength="100"/><button v-if="search" class="wa-icon" aria-label="Clear search" @click="clearSearch"><X :size="15"/></button></label>
  <button class="btn" :aria-expanded="moreFilters" @click="moreFilters=!moreFilters"><SlidersHorizontal :size="16"/> Filters <span v-if="filterCount" class="wa-count">{{filterCount}}</span></button>
 </div>
 <div v-if="moreFilters" class="wa-filter-panel">

  <div class="wa-filters">
   <label>From<input :value="filters.from" @change="setFilter('from',$event.target.value)" type="date"/></label><label>To<input :value="filters.to" @change="setFilter('to',$event.target.value)" type="date"/></label>
   <label>Source<select :value="filters.channel" @change="setFilter('channel',$event.target.value)"><option value="">All sources</option><option v-for="(label,key) in sources" :key="key" :value="key">{{label}}</option></select></label>
   <label class="wa-full-type">Transaction<select :value="filters.type" @change="setFilter('type',$event.target.value)"><option value="">All transactions</option><option v-for="(label,key) in types" :key="key" :value="key">{{label}}</option></select></label>
   <label>Funds<select :value="filters.state" @change="setFilter('state',$event.target.value)"><option value="">All funds</option><option value="held">Under process</option><option value="available">Cleared / posted</option></select></label>
  </div><p v-if="invalidDates" role="alert" class="wa-error">Choose an end date on or after the start date.</p>
 </div>
 <div class="wa-result-bar"><span role="status">{{loading?'Updating…':(pagination.total||0)+' '+(pagination.total===1?'transaction':'transactions')}} · {{wallet.currency||'Settlement currency not assigned yet'}}</span><span v-if="['held','next_month'].includes(filters.state)" class="wa-filter-chip">Under process <button class="wa-icon" aria-label="Clear processing filter" @click="setFilter('state','')"><X :size="13"/></button></span><span v-if="filters.booking_id" class="wa-filter-chip">One booking <button class="wa-icon" aria-label="Show all bookings" @click="setFilter('booking_id','')"><X :size="13"/></button></span><span v-if="filters.entry_id" class="wa-filter-chip">Linked adjustment / entry</span><button v-if="filtered" class="wa-text-button" @click="clearFilters">Clear filters</button></div>
 <div v-if="detail?.statement_summary && pagination.total" class="wa-flow">
   <span>In <b class="incoming">{{money(detail.statement_summary.money_in_minor)}}</b></span>
   <span>Out <b class="outgoing">{{money(detail.statement_summary.money_out_minor)}}</b></span>
   <span>Net change <b :class="{outgoing:detail.statement_summary.net_minor<0}">{{money(detail.statement_summary.net_minor)}}</b></span>
 </div>
 <div ref="tableElement" class="wa-table-wrap" :aria-busy="loading"><table class="wa-table wa-statement">
  <thead><tr><th><StatementSortButton field="date" :sort="filters.sort||'date'" :direction="filters.direction||'desc'" label="Record date" @sort="sortBy"/></th><th><StatementSortButton field="transaction" :sort="filters.sort||'date'" :direction="filters.direction||'desc'" label="Transaction" @sort="sortBy"/></th><th>Status</th><th class="wa-number"><StatementSortButton field="amount" :sort="filters.sort||'date'" :direction="filters.direction||'desc'" label="Amount" @sort="sortBy"/></th><th class="wa-number"><StatementSortButton field="balance" :sort="filters.sort||'date'" :direction="filters.direction||'desc'" label="Balance after" @sort="sortBy"/></th><th><span class="wa-sr">Details</span></th></tr></thead>
  <tbody><tr v-for="e in entries" :key="e.statement_id" :class="{'wa-focused':e.statement_id===focusedStatement}" :aria-current="e.statement_id===focusedStatement ? 'true' : undefined">
   <td class="ws-date">{{date(e.created_at)}}<small>{{time(e.created_at)}}</small></td>
   <td class="ws-description">
     <div class="ws-title"><component :is="movementIcon(e)" class="wa-movement" :class="{incoming:e.amount_minor>0,outgoing:e.amount_minor<0}" :size="16" aria-hidden="true"/><button class="wa-activity" @click="open(e)">{{title(e)}}</button><InfoTip :label="'About '+title(e)" :text="explanation(e)"/></div>
     <small v-if="e.booking_count<=1 && (e.booking?.listing?.name || e.description)" class="wa-truncate">{{e.booking?.listing?.name || e.description}}</small>
     <nav v-if="mayOpen(e) || e.source_payment_id || e.receipt_member_id || e.payout_id" class="ws-links" aria-label="Source records">
       <router-link v-if="e.source_payment_id" :to="{path:'/payments',query:{payment:e.source_payment_id,share:e.kind==='payment' && e.booking_count<=1?'provider':undefined}}">{{shortPaymentRef({id:e.source_payment_id})}} <ArrowUpRight :size="12"/></router-link>
       <router-link v-for="b in e.related_bookings||[]" :key="b.id" :to="{path:'/bookings',query:{booking:b.id}}">{{b.booking_id}} <ArrowUpRight :size="12"/></router-link>
       <router-link v-if="e.receipt_member_id" :to="{path:'/payments',query:{member:e.receipt_member_id,memberReceipt:e.metadata.member_payment_id}}">Receipt #{{e.metadata.member_payment_id}} <ArrowUpRight :size="12"/></router-link>
       <button v-if="e.payout_id" class="wa-text-button" @click="viewPayout(e)">Payout #{{e.payout_id}} <ArrowUpRight :size="12"/></button>
     </nav>
   </td>
   <td class="ws-status"><span class="wa-state" :data-tone="walletStatusTone(e.statement_status)">{{e.statement_status}}</span><small v-if="e.kind==='credit_payment' && held(e)">Available from {{date(e.available_at)}} · subject to cleared funding</small><small v-if="e.stripe_availability">Payment gateway (Stripe): {{e.stripe_availability.balance_status==='available'?'Cleared':e.stripe_availability.balance_status==='pending'?'Under process':'Awaiting confirmation'}}</small><small v-if="held(e) && e.stripe_availability?.available_on">Stripe availability: {{date(e.stripe_availability.available_on)}}</small><small v-if="e.stripe_availability?.sync_delayed">Status refresh delayed</small></td>
   <td class="wa-number ws-amount"><WalletAmount :class="{'wa-credit':e.amount_minor>0}" :minor="e.amount_minor" :quote="walletEntryQuote(e,wallet.currency)" :recorded-minor="originalEntryFee(e)" :allocated-minor="netEquivalent(e)" :currency="wallet.currency" :factor="wallet.minor_factor" signed/></td>
   <td class="wa-number ws-balance" :class="{'wallet-negative':e.balance_after_minor<0}"><span class="ws-mobile-label">Balance </span>{{money(e.balance_after_minor)}}</td>
   <td class="ws-details"><button class="wa-text-button" :aria-label="'View details for '+title(e)+' '+(e.booking?.booking_id||e.id)" @click="open(e)">View details</button></td>
  </tr></tbody>
 </table><div v-if="!entries.length" class="wa-empty"><Search :size="26"/><h3>{{loading?'Loading transactions…':filtered?'No matching transactions':'No wallet transactions yet'}}</h3><p>{{filtered?'Try another reference or clear your filters.':'Your booking and membership earnings, fees and bank payouts will appear here.'}}</p><button v-if="filtered" class="btn" @click="clearFilters">Clear filters</button></div></div>
 <footer class="wa-pagination"><span>{{pagination.total?pagination.from+'–'+pagination.to+' of '+pagination.total:'0 transactions'}}</span><div><button class="btn btn-sm" :disabled="loading||filters.page<=1" @click="emit('update:filters',{...filters,page:filters.page-1})">Previous</button><span>{{pagination.current_page||1}} / {{pagination.last_page||1}}</span><button class="btn btn-sm" :disabled="loading||filters.page>=(pagination.last_page||1)" @click="emit('update:filters',{...filters,page:filters.page+1})">Next</button></div></footer>
</section>
<WalletDrawer v-if="selected&&!bookingId" :title="title(selected)" :subtitle="date(selected.created_at)+' · '+time(selected.created_at)" @close="closeEntry">
<div class="wa-transaction-amount"><WalletAmount :class="{'wa-credit':selected.amount_minor>0}" :minor="selected.amount_minor" :quote="selectedQuote" :recorded-minor="originalEntryFee(selected)" :allocated-minor="netEquivalent(selected)" :currency="wallet.currency" :factor="wallet.minor_factor" signed/><span v-if="selected.amount_minor===0">No net change to wallet</span><span v-else>{{selected.amount_minor>=0?'Added to':'Deducted from'}} the online wallet</span><span class="wa-state" :data-tone="walletStatusTone(selected.statement_status)">{{selected.statement_status}}<template v-if="held(selected) && selected.stripe_availability?.available_on"> · Stripe availability {{date(selected.stripe_availability.available_on)}}</template></span></div>
  <section v-if="selected.kind==='advance'" class="wa-breakdown"><h3>Refund advance</h3>
    <div><span>Bookboll covered</span><strong>+{{money(selected.advance_minor)}}</strong></div>
    <div><span>Recorded as owed</span><strong>{{money(selected.amount_minor-selected.advance_minor)}}</strong></div>
    <p>{{explanation(selected)}}</p>
  </section>
  <section v-if="selected.kind==='credit_payment'" class="wa-breakdown">
    <h3>Paid with customer credit</h3><p>{{explanation(selected)}}</p>
    <div><span>Credit used</span><WalletAmount :minor="selected.gross_minor" :quote="selectedQuote" :recorded-minor="selected.statement_conversion?.originalMinor" :currency="wallet.currency" :factor="wallet.minor_factor"/></div>
    <div><span>Bookboll fee{{feeRate(selected)}}</span><WalletAmount :minor="selected.platform_minor" :quote="selectedQuote" :currency="wallet.currency" :factor="wallet.minor_factor" signed/></div>
    <div class="wa-net"><span>Your share</span><WalletAmount :minor="selected.amount_minor" :quote="selectedQuote" :currency="wallet.currency" :factor="wallet.minor_factor" signed/></div>
    <p v-if="selected.available_at && held(selected)">Eligible from {{date(selected.available_at)}} once funding clears.</p>
  </section>
  <section v-if="selected.booking_count>1" class="wa-booking-card"><h3>Payment &amp; bookings</h3><router-link v-if="selected.source_payment_id" class="btn btn-primary" :to="{path:'/payments',query:{payment:selected.source_payment_id}}">View payment {{shortPaymentRef({id:selected.source_payment_id})}} <ArrowUpRight :size="14"/></router-link><div v-for="b in selected.related_bookings" :key="b.id" class="wa-card-actions"><router-link class="btn" :to="{path:'/bookings',query:{booking:b.id}}">{{b.booking_id}} <ArrowUpRight :size="14"/></router-link><span>{{b.listing?.name}} · {{bookingDate(b.date)}}</span></div></section>
  <TransactionCustomer :record="customerRecord" @navigate="selected=null"/>
  <HandoverReceiptDetails v-if="selected.handover" :handover="selected.handover"/>
  <p v-if="recordError" role="alert">{{recordError}}</p>
  <RecordLinks v-if="!selected.booking && selected.source_payment_id" :payment-id="selected.source_payment_id" :member-id="customerRecord?.member_id" :provider-share="selected.kind==='payment'" current="wallet" @navigate="selected=null"/>
  <RefundAttribution class="wa-refund" :refund="selected.refund" :fee-payer="selected.payment?.processing_cost?.payer" show-receipt/>
  <section v-if="selected.stripe_availability" class="wa-breakdown"><h3>Payment gateway (Stripe) clearing status</h3><div><span>Payment balance</span><strong>{{selected.stripe_availability.balance_status}}</strong></div><div v-if="selected.stripe_availability.payout_status"><span>Automatic bank transfer</span><strong>{{selected.stripe_availability.payout_status}}</strong></div><p v-if="selected.stripe_availability.checked_at">Last checked {{date(selected.stripe_availability.checked_at)}} {{time(selected.stripe_availability.checked_at)}}</p><p v-if="selected.stripe_availability.sync_delayed">{{selected.stripe_availability.balance_status === 'unknown' ? 'Stripe status has not been verified for this payment. Funds remain under process.' : 'Stripe status could not be refreshed. The last verified status is shown.'}}</p></section>
  <section v-if="selected.kind==='payment'" class="wa-breakdown"><h3>How this amount was calculated</h3><div><span>Payment received</span><WalletAmount :minor="selected.gross_minor" :quote="selectedQuote" :recorded-minor="selected.statement_conversion?.originalMinor ?? selected.metadata?.original_amount_minor" :currency="wallet.currency" :factor="wallet.minor_factor"/></div><div><span>{{selected.payment?.financial_context?.collection_fee?'Online collection platform fee':isMembership(selected)?'Membership commission platform fee':'Booking commission platform fee'}}{{feeRate(selected)}}</span><WalletAmount :minor="selected.platform_minor" :quote="selectedQuote" :recorded-minor="originalPlatformFee(selected)" :currency="wallet.currency" :factor="wallet.minor_factor" signed/></div><div><span>Stripe processing fee<small v-if="selected.payment?.processing_cost?.payer"> · Paid by {{selected.payment.processing_cost.payer==='provider'?'your business':'Bookboll'}}</small></span><WalletAmount v-if="selected.payment?.processing_cost?.status==='confirmed' || isMembership(selected) && selected.metadata?.balance_transaction_id" :minor="selected.processing_minor" :quote="selectedQuote" :allocated-minor="processingEquivalent(selected)" :currency="wallet.currency" :factor="wallet.minor_factor" signed/><strong v-else>{{selected.payment?.financial_context?.processing_fee_policy?'Awaiting confirmation':'Original terms apply'}}</strong></div><div class="wa-net"><span>Added to wallet</span><WalletAmount :minor="selected.amount_minor" :quote="selectedQuote" :allocated-minor="netEquivalent(selected)" :currency="wallet.currency" :factor="wallet.minor_factor" signed/></div><p v-if="selected.statement_status==='Refunded'||selected.statement_status==='Refund pending'">This payment has a separate refund transaction below. The original credit stays in your history.</p></section>
  <section v-else-if="selected.kind==='refund'" class="wa-breakdown"><h3>Refund breakdown</h3><div><span>{{selected.retained_fee_minor?'Provider share returned':isMembership(selected)?'Refund deducted from wallet':'Online payment refunded'}}</span><WalletAmount :minor="selected.refunded_minor+(selected.retained_fee_minor?selected.returned_fee_minor:0)" :quote="selectedQuote" :currency="wallet.currency" :factor="wallet.minor_factor" signed/></div><div v-if="selected.returned_fee_minor && !selected.retained_fee_minor"><span>Original Bookboll fee returned</span><WalletAmount :minor="selected.returned_fee_minor" :quote="selectedQuote" :currency="wallet.currency" :factor="wallet.minor_factor" signed/></div><div v-if="selected.retained_fee_minor"><span>Retained refund fee</span><WalletAmount :minor="selected.retained_fee_minor" :quote="selectedQuote" :currency="wallet.currency" :factor="wallet.minor_factor" signed/></div><div class="wa-net"><span>Wallet change</span><WalletAmount :minor="selected.amount_minor" :quote="selectedQuote" :currency="wallet.currency" :factor="wallet.minor_factor" signed/></div><p v-if="selected.payment?.processing_cost?.payer==='provider'">Non-returned Payment gateway (Stripe) processing fees remain in the original payment's breakdown.</p></section>
  <section v-if="selected.booking && selected.booking_count<=1" class="wa-booking-card"><div class="wa-card-heading"><CalendarDays :size="18"/><h3>Booking</h3><span class="wa-booking-status">{{selected.booking.status}}</span></div><strong>{{selected.booking.listing?.name||'Venue booking'}}</strong><p>{{selected.booking.venue?.name}}</p><p>{{bookingDate(selected.booking.date)}} · {{selected.booking.start_time?.slice(0,5)}}–{{selected.booking.end_time?.slice(0,5)}}</p><div class="wa-reference"><span>{{selected.booking.booking_id}}</span><button class="wa-icon" :aria-label="copied?'Reference copied':'Copy booking reference'" @click="copyReference"><Check v-if="copied" :size="15"/><Copy v-else :size="15"/></button></div><div class="wa-card-actions"><button v-if="mayOpen(selected)" class="btn btn-primary" @click="openBooking(selected)">View booking</button><button class="btn" @click="related(selected)">All booking transactions</button></div><RecordLinks :booking-id="selected.booking_id" :booking-ref="selected.booking.booking_id" :payment-id="selected.source_payment_id" :member-id="customerRecord?.member_id" :provider-share="selected.kind==='payment'" current="wallet" :hide-booking="true" @navigate="selected=null"/></section>
  <section v-if="selected.kind==='payout_return'" class="wa-breakdown"><p>The return is confirmed against Wise’s balance records. The original payout is kept separately in your history.</p><div class="wa-net"><span>Credited to your wallet</span><strong>{{money(selected.amount_minor)}}</strong></div><p>Wise transfer #{{selected.metadata?.wise_transfer_id}}</p><button class="btn" @click="viewPayout(selected)">View payout record</button></section>
  <section v-if="selected.kind==='payout'" class="wa-breakdown"><p>{{selected.description}}</p><template v-if="selected.metadata?.wise_transfer_id"><div><span>Quoted bank amount</span><strong>{{money(selected.metadata.recipient_minor)}}</strong></div><div><span>Wise transfer fee</span><strong>{{money(selected.metadata.wise_fee_minor)}}</strong></div><div class="wa-net"><span>Total wallet debit</span><strong>{{money(-selected.amount_minor)}}</strong></div><p>Wise transfer #{{selected.metadata.wise_transfer_id}}</p></template><p v-if="selected.metadata?.notes">{{selected.metadata.notes}}</p><button class="btn" @click="viewPayout(selected)">View payout record</button></section>
  <dl><dt>Wallet record</dt><dd><router-link class="wa-record-link" :to="{path:'/payment-setup',query:{business:String(wallet.business_id),wallet:String(wallet.id),entry:String(selected.id)}}" :aria-label="'Open wallet record #'+selected.id">#{{selected.id}} <ArrowUpRight :size="13" aria-hidden="true"/></router-link></dd><dt>Balance before transaction</dt><dd>{{money(selected.balance_after_minor-selected.amount_minor)}}</dd><dt>Balance after transaction</dt><dd :class="{'wallet-negative':selected.balance_after_minor<0}">{{money(selected.balance_after_minor)}}</dd><template v-if="selected.booking_count<=1 && selected.metadata?.original_currency"><dt>{{selected.kind==='offline_fee'?'Original fee':'Original payment'}}</dt><dd>{{original(selected)}}</dd></template><dt>Source</dt><dd>{{sources[selected.channel]||'Online wallet'}}</dd><template v-if="selected.payment?.payment_id"><dt>Payment reference</dt><dd>{{selected.payment.payment_id}}</dd></template></dl>
  <p v-if="selected.kind==='offline_fee'" class="wa-muted">{{isMembership(selected) ? 'This fee applies to a collected membership payment. Voiding the collection reverses its fee.' : 'This fee applies when staff create the booking. It still applies after cancellation.'}} Converted amounts use the saved Stripe rate shown in the record.</p>
  <details v-if="selected.source_payment_id && selected.payment?.processing_cost?.payer==='provider'" class="wa-proof"><summary><ReceiptText :size="18"/> Payment gateway (Stripe) fee evidence <ChevronRight :size="16"/></summary><StripeProcessingCost :payment-id="selected.source_payment_id" scope="booking"/></details>
  <details v-if="selected.metadata?.balance_transaction_id" class="wa-proof"><summary>Settlement reference <ChevronRight :size="16"/></summary><dl><dt>Stripe transaction</dt><dd>{{selected.metadata.balance_transaction_id}}</dd><dt>Exchange rate</dt><dd>{{selected.metadata.exchange_rate ?? (selected.metadata.original_currency === wallet.currency ? 'Same currency' : 'Unavailable')}}</dd></dl></details>

</WalletDrawer>
<BookingDetailModal v-if="bookingId" :booking-id="bookingId" :return-label="selected?'Back to wallet transaction':''" @close="closeBooking" @view-booking="bookingId=String($event)" @updated="emit('updated')"/>
</template>
<style scoped>
.wa-flow{display:flex;gap:10px 28px;flex-wrap:wrap;color:var(--text-muted);font-size:12px;padding:14px 20px;background:var(--bg);border-block:1px solid var(--border);font-variant-numeric:tabular-nums}
.wa-flow b{display:inline-block;color:var(--text);margin-inline-start:4px;font-variant-numeric:tabular-nums}
.wa-flow .incoming{color:var(--positive-ink)}.wa-flow .outgoing{color:var(--danger-ink)}
.wa-quick{display:flex;gap:7px;flex-wrap:wrap;padding:16px 20px 0}
.wa-quick button{display:inline-flex;align-items:center;gap:6px;padding:9px 12px;border:1px solid var(--border);background:var(--surface);color:var(--text-secondary);border-radius:20px;white-space:nowrap;cursor:pointer;font-size:12px;font-weight:600}
.wa-quick button[aria-pressed=true]{background:var(--primary);border-color:var(--primary);color:white}
.wa-movement{color:var(--info-ink);flex:none}.wa-movement.incoming{color:var(--positive-ink)}.wa-movement.outgoing{color:var(--danger-ink)}
.wa-compact{display:none}
.wa-record-link{display:inline-flex;align-items:center;gap:4px;min-height:30px;color:var(--primary);font-weight:600;text-decoration:none}.wa-record-link:hover{text-decoration:underline}.wa-record-link:focus-visible{outline:2px solid var(--primary);outline-offset:3px;border-radius:3px}
.wa{background:var(--surface);border:1px solid var(--border);border-radius:0 0 12px 12px;overflow:hidden}.wa-toolbar{display:flex;gap:12px;align-items:center;padding:18px 20px 12px}.wa-search{display:flex;align-items:center;gap:9px;border:1px solid var(--border);border-radius:8px;padding:0 12px;flex:1;min-width:180px;max-width:560px;color:var(--text-muted)}.wa-search input{border:0!important;background:transparent!important;box-shadow:none!important;min-width:0;width:100%;padding:11px 0;font-size:13px}.wa-search:focus-within{outline:2px solid var(--primary);outline-offset:2px}.wa-icon{display:inline-flex;align-items:center;justify-content:center;border:0;background:transparent;color:var(--text-muted);border-radius:6px;padding:6px;cursor:pointer;flex-shrink:0}.wa-switch{display:flex;padding:3px;border:1px solid var(--border);border-radius:8px;margin-left:auto}.wa-switch button{border:0;border-radius:5px;padding:8px 12px;background:transparent;color:var(--text-muted);font-size:12px;font-weight:600;cursor:pointer}.wa-switch [aria-pressed=true]{background:var(--primary-soft);color:var(--primary)}.wa-count{background:var(--primary-soft);color:var(--primary);padding:2px 6px;border-radius:4px;font-size:11px}.wa-filter-panel{padding:0 20px 18px;border-bottom:1px solid var(--border)}.wa-periods{display:flex;align-items:center;gap:12px;margin:10px 0 14px;font-size:12px;color:var(--text-muted)}.wa-periods button,.wa-text-button{border:0;padding:3px 0;background:transparent;color:var(--primary);font-size:12px;cursor:pointer}.wa-filters{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:12px}.wa-filters label{display:flex;flex-direction:column;gap:6px;font-size:12px;color:var(--text-secondary)}.wa-filters :is(input,select){width:100%;min-width:0}.wa-error{color:var(--danger-ink);font-size:12px;margin-bottom:0}.wa-result-bar{display:flex;align-items:center;gap:12px;padding:4px 20px 14px;font-size:12px;color:var(--text-muted);min-height:38px}.wa-view-note{margin-left:auto;font-size:11px}.wa-filter-chip{display:flex;align-items:center;gap:5px;background:var(--primary-soft);color:var(--primary);border-radius:5px;padding:1px 6px}.wa-filter-chip .wa-icon{color:inherit}.wa-table-wrap{overflow-x:auto}.wa-table{border-collapse:collapse;width:100%;font-size:12px}.wa-table th{background:var(--bg);color:var(--text-muted);font-weight:500;text-align:left;white-space:nowrap}.wa-table th,.wa-table td{padding:12px 16px;border-bottom:1px solid var(--border);vertical-align:middle}.wa-table th:first-child,.wa-table td:first-child{padding-left:20px}.wa-table th:last-child,.wa-table td:last-child{padding-right:12px;width:40px}.wa-table tbody tr:last-child td{border-bottom:0}.wa-table small{display:block;font-size:11px;color:var(--text-muted);margin-top:5px;line-height:1.45}.wa-time{margin-left:5px}.wa-activity{display:block;text-align:left;color:var(--text);font-weight:650;border:0;background:transparent;padding:0;cursor:pointer;font-size:13px;white-space:nowrap}.wa-activity:hover,.wa-booking-link:hover{text-decoration:underline;text-underline-offset:3px}.wa-booking-link{display:inline-flex;align-items:center;gap:5px;color:var(--primary);border:0;background:transparent;padding:0;font-weight:550;font-size:12px;cursor:pointer}.wa-truncate{max-width:240px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.wa-number{text-align:right!important;font-variant-numeric:tabular-nums;white-space:nowrap}.wa-number strong{font-size:14px;font-weight:650}.wa-number small{font-size:10px;white-space:normal;max-width:180px;margin-left:auto}.wa-credit{color:var(--positive-ink)}.wa-source{font-size:11px;padding:4px 7px;border-radius:5px;background:var(--bg);color:var(--text-secondary);white-space:nowrap}.wa-source.marketplace{color:var(--info-ink);background:var(--info-bg)}.wa-source.site{color:var(--positive-ink);background:var(--positive-bg)}.wa-state{display:inline-flex;align-items:center;gap:6px;font-size:11px;color:var(--text-muted);white-space:nowrap}.wa-state>span{width:5px;height:5px;border-radius:50%;background:var(--text-muted)}.wa-state.held{color:var(--warning-ink)}.wa-state.held>span{background:var(--warning-ink)}.wa-details{display:flex;align-items:center;justify-content:center;width:32px;height:32px;border:1px solid var(--border);border-radius:7px;color:var(--text-muted);background:var(--surface);cursor:pointer}.wa-details:hover{color:var(--primary);border-color:var(--primary)}.wa-pagination{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:14px 20px;border-top:1px solid var(--border);font-size:12px;color:var(--text-muted)}.wa-pagination>div{display:flex;gap:12px;align-items:center}.wa-empty{text-align:center;padding:50px 20px;color:var(--text-muted)}.wa-empty h3{font-size:16px;color:var(--text)}.wa-empty p{font-size:13px}.wa-empty .btn{margin-top:10px}.wa-muted{color:var(--text-muted)}.wa-sr{position:absolute;width:1px;height:1px;padding:0;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap}
.wa-backdrop{position:fixed;inset:0;z-index:980;background:#0b182952;display:flex;justify-content:flex-end}.wa-drawer{display:flex;flex-direction:column;width:min(560px,100vw);height:100dvh;background:var(--surface);color:var(--text);box-shadow:-12px 0 50px #0002;outline:none}.wa-drawer>header{display:flex;align-items:center;justify-content:space-between;padding:24px 28px;border-bottom:1px solid var(--border);gap:20px}.wa-drawer>header span{font-size:12px}.wa-drawer h2{font-size:21px;line-height:1.4;margin:5px 0 0;letter-spacing:-.4px}.wa-drawer h3{font-size:14px;margin:0 0 16px}.wa-drawer-body{padding:26px 28px;overflow:auto;overscroll-behavior:contain;display:flex;flex-direction:column;gap:26px}.wa-transaction-amount{display:flex;flex-direction:column;gap:9px}.wa-transaction-amount>.wallet-amount{font-size:34px;letter-spacing:-1px;font-variant-numeric:tabular-nums}.wa-transaction-amount>span:not(.wa-state):not(.wallet-amount){color:var(--text-muted);font-size:12px}.wa-booking-card{padding:20px;border:1px solid var(--border);border-radius:10px;background:var(--bg)}.wa-card-heading{display:flex;align-items:center;gap:8px;margin-bottom:18px;color:var(--text-secondary)}.wa-card-heading h3{margin:0}.wa-booking-status{margin-left:auto;font-size:11px;text-transform:capitalize;color:var(--text-muted)}.wa-booking-card>strong{font-size:14px;line-height:1.5}.wa-booking-card p{font-size:12px;color:var(--text-muted);line-height:1.6;margin:6px 0}.wa-reference{display:flex;align-items:center;gap:8px;font-size:12px;margin:10px 0;color:var(--text-secondary)}.wa-card-actions{display:flex;gap:8px;margin-top:16px;flex-wrap:wrap}.wa-card-actions .btn{font-size:12px}.wa-breakdown>div{display:flex;justify-content:space-between;gap:20px;padding:9px 0;font-size:13px}.wa-breakdown strong{text-align:right;font-variant-numeric:tabular-nums}.wa-net{border-top:1px solid var(--border);margin-top:8px;padding-top:16px!important;font-weight:650}.wa-breakdown p,.wa-entry-facts>p{font-size:12px;color:var(--text-muted);line-height:1.65;margin-bottom:0}.wa-drawer dl{display:grid;grid-template-columns:1fr 1.3fr;gap:13px 20px;font-size:12px;line-height:1.6;margin:0}.wa-drawer dt{color:var(--text-muted)}.wa-drawer dd{margin:0;text-align:right;overflow-wrap:anywhere}.wa-proof{border-top:1px solid var(--border);padding-top:18px}.wa-proof summary{display:flex;align-items:center;gap:9px;cursor:pointer;list-style:none;font-size:13px;font-weight:600}.wa-proof summary::-webkit-details-marker{display:none}.wa-proof summary>svg:last-child{margin-left:auto}.wa-proof[open] summary>svg:last-child{transform:rotate(90deg)}.wa-proof[open] summary{margin-bottom:18px}.wa-proof :deep(.stripe-processing-cost){border:0;padding:0}.wa :is(button,input,select):focus-visible,.wa-drawer :is(button,summary):focus-visible{outline:2px solid var(--primary);outline-offset:3px}
@media(max-width:1100px){.wa-view-note{display:none}.wa-table th,.wa-table td{padding-inline:12px}.wa-truncate{max-width:175px}.wa-time{display:none}.wa-filters{grid-template-columns:repeat(3,minmax(0,1fr))}}
.wa{min-width:0;max-width:100%}.wa-search input:focus-visible{outline:none!important}
.wa-table-wrap{position:relative}
@media(max-width:700px){
  .wa-toolbar{flex-wrap:wrap;padding:16px 14px 10px;gap:8px}
  .wa-search{max-width:none;flex-basis:100%;min-width:0}
  .wa-switch{margin-left:auto}.wa-result-bar{padding-inline:14px;flex-wrap:wrap}
  .wa-table{display:block;min-width:0}.wa-table thead{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0)}
  .wa-table tbody{display:block}
  .wa-table tbody tr{display:grid;grid-template-columns:minmax(0,1fr) auto;grid-template-areas:'activity amount' 'booking details' 'source state';align-items:center;gap:12px 8px;padding:18px 14px;border-top:1px solid var(--border)}
  .wa-table tbody td,.wa-table tbody td:first-child,.wa-table tbody td:last-child{padding:0!important;border:0;width:auto;min-width:0}
  .wa-activity-cell{grid-area:activity}.wa-table .wa-number{grid-area:amount;align-self:start}
  .wa-booking-cell{grid-area:booking}.wa-details-cell{grid-area:details;justify-self:end}
  .wa-source-cell{grid-area:source}.wa-state-cell{grid-area:state;text-align:right}
  .wa-table .wa-activity{white-space:normal;line-height:1.4}.wa-table .wa-truncate{max-width:none;white-space:normal;overflow-wrap:anywhere}
  .wa-table .wa-number small{max-width:120px}.wa-details{width:40px;height:40px}.wa-time{display:inline}
  .wa-filters{grid-template-columns:repeat(2,minmax(0,1fr))}.wa-filter-panel{padding-inline:14px}
  .wa-periods{flex-wrap:wrap}.wa-periods>span{width:100%}.wa-pagination{padding:12px 14px;flex-wrap:wrap}.wa-pagination>div{gap:8px}
  .wa-drawer>header{padding:20px}.wa-drawer-body{padding:22px 20px}.wa-booking-card{padding:16px}.wa-drawer dl{grid-template-columns:1fr 1.2fr;gap:12px}
}
.ws-description .wa-booking-link{margin-top:7px}.wa-statement .ws-details{width:100px!important;white-space:nowrap}.ws-date{white-space:nowrap;color:var(--text-secondary)}.ws-balance{font-weight:500;color:var(--text-secondary)}.ws-mobile-label{display:none}.wa-statement tbody tr:hover{background:var(--bg)}
@media(max-width:700px){.wa-statement tbody tr{grid-template-areas:'description amount' 'description balance' 'status details' 'date date';gap:10px 12px;padding:18px 14px}.wa-statement .ws-description{grid-area:description}.wa-statement .ws-date{grid-area:date;display:flex;gap:8px;font-size:11px;color:var(--text-muted)}.wa-statement .ws-date small{margin:0}.wa-statement .ws-amount{grid-area:amount}.wa-statement .ws-balance{grid-area:balance;font-size:11px;align-self:start}.wa-statement .ws-status{grid-area:status}.wa-statement .ws-details{grid-area:details;justify-self:end;width:auto!important}.wa-statement .ws-mobile-label{display:inline}.wa-statement .wa-truncate{font-size:10px}.wa-statement .ws-details button{min-height:32px}}
.wa>.wa-periods{padding:12px 20px 0;margin:0;flex-wrap:wrap;gap:6px}@media(max-width:700px){.wa>.wa-periods{padding-inline:14px}}
.ws-title,.ws-links{display:flex;align-items:center;gap:4px 10px}.ws-links{flex-wrap:wrap;margin-top:3px}.ws-links a,.ws-links button{display:inline-flex;align-items:center;gap:3px;min-height:26px;font-size:12px;font-weight:600;color:var(--primary);text-decoration:none}.ws-links a:hover,.ws-links a:focus-visible{text-decoration:underline}.ws-title :deep(.infotip){min-width:28px;min-height:28px;margin:0}.ws-title .wa-activity{min-width:0;text-align:start}
.wa-table-wrap :deep(tr.wa-focused td){background:var(--primary-soft,#eef4ff);border-top:2px solid var(--primary);border-bottom:2px solid var(--primary)}.wa-table-wrap :deep(tr.wa-focused td:first-child){box-shadow:inset 4px 0 var(--primary)}
@media(max-width:700px){
 .wa-statement tbody tr{grid-template-columns:minmax(0,1fr) minmax(0,1fr);grid-template-areas:'description description' 'amount balance' 'status details' 'date date'}
 .wa-statement .ws-amount{text-align:left!important}.wa-statement .ws-amount small{margin-inline-start:0}
 .wa-statement .ws-balance{white-space:normal;overflow-wrap:anywhere}
 .wa-statement .ws-status .wa-state{white-space:normal}
 .wa-statement .ws-details button,.ws-links a,.ws-links button{min-height:44px}
 .wa-statement .ws-description .wa-truncate{font-size:12px}
}

.wa .wa-periods button,.wa .wa-text-button,.wa .ws-links :is(button,a),.wa-record-link,.wa-refund :deep(a),.wa .wa-count,.wa .wa-filter-chip{color:var(--info-ink)}
.wa .wa-periods button{padding:8px 10px;border-radius:7px}
.wa .wa-periods [aria-pressed=true]{font-weight:600;background:var(--info-bg)}
.wa>.wa-muted{display:block;margin:12px 20px 0}
.wa-refund{margin:0;border-color:var(--primary-ink)}
.wa-refund :deep(a){min-height:36px;display:inline-flex;align-items:center}
@media(max-width:800px){
 .wa .wa-quick,.wa>.wa-periods,.wa .wa-full-type{display:none}
 .wa .wa-compact{display:grid;grid-template-columns:minmax(0,1.2fr) minmax(0,1fr);gap:8px;padding:14px 14px 0}
 .wa-compact select{width:100%;min-width:0;min-height:44px;color:var(--text);background-color:var(--surface);border:1px solid var(--border);border-radius:8px;font-size:13px;padding-inline:8px}
 .wa .wa-toolbar{padding:9px 14px;flex-wrap:nowrap;gap:8px}
 .wa .wa-search{min-width:0;flex:1;min-height:44px;padding:0 8px;gap:5px}
 .wa-search svg{flex:none}.wa .wa-toolbar>.btn{min-height:44px;padding-inline:10px}
 .wa .wa-result-bar{padding:0 14px 8px;gap:6px;flex-wrap:wrap}
 .wa .wa-flow{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px 8px;padding:12px 14px}
 .wa-flow span{display:grid;gap:3px;overflow-wrap:anywhere}
 .wa-flow b{margin:0;font-size:13px}
 .wa-flow span:last-child{grid-column:1/-1;display:flex;justify-content:space-between;border-top:1px solid var(--border);padding-top:8px}
 .wa .ws-details .wa-text-button{font-weight:600;padding:0 10px;background:var(--info-bg);border-radius:8px}
}
</style>

<style scoped>
.wa-transaction-amount>.wallet-amount{font-size:34px;font-weight:700}
.wa-breakdown>div>.wallet-amount{text-align:right;flex-shrink:0;max-width:55%;font-weight:600}
.ws-amount>.wallet-amount{font-weight:600}
</style>
