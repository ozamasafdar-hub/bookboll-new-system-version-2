<script setup>
import {computed} from 'vue'
import {ArrowUpRight, ArrowRightLeft} from 'lucide-vue-next'
import RecordLinks from './RecordLinks.vue'
import {useCurrentUser} from '../lib/currentUser.js'
import {CAP} from '../lib/permissions.js'
import {walletMoney} from '../lib/walletDirectory.js'
const props=defineProps({row:Object})
defineEmits(['navigate'])
const {can}=useCurrentUser()
const money=v=>walletMoney(v,'AUD',100)
const explanation=computed(()=>{
 const r=props.row
 if(r.credit_kind==='bank'){
  if(r.state?.startsWith('Failed'))return 'The card refund failed. The customer can use the credit again.'
  if(r.amount_minor>0)return 'The card return was reversed and the credit is back in the pool.'
  return r.state==='Completed'?'Bookboll returned unused credit to the original card. The provider was already charged when the credit was issued.':'The customer’s credit is reserved while the card refund is checked.'
 }
 if(r.credit_kind==='advance'){
  if(r.type==='system_fee_collection')return 'Cleared provider earnings repaid a previous advance. This reduces what the provider owes Bookboll.'
  if(r.type==='system_fee_reversal')return 'The payment funding this repayment was reversed. The provider owes this amount again.'
  return 'The provider had too little available to cover the refund. Bookboll covered the difference and will recover it from eligible provider earnings.'
 }
 if(r.type.includes('_fx'))return 'The exchange rate changed between the original payment and the new purchase. Bookboll covers the difference.'
 if(r.credit_kind==='issued'){
  if(r.amount_minor<0)return 'The original payment was reversed or adjusted. This reduces the credit backing in the statement.'
  return r.credit_source==='event_earnings'?'The host earned this credit from event payments. They can spend it once released. It cannot go to a bank.':'The customer received credit from a refund. The full amount stays protected until spent or returned to the original card.'
 }
 if(r.credit_kind==='returned')return r.type==='credit_backing'?'The cancelled purchase restored the original customer credit. The customer can spend it again.':'This cancels the Bookboll share of the credit purchase.'
 if(r.type==='booking_credit_income')return r.business_id?'This is Bookboll’s share of the new sale. The provider receives the rest.':'Bookboll received payment for its own sale from customer credit.'
 return r.business_id?'The customer spent credit. The provider earns its share and Bookboll records commission separately.':'The customer used their wallet balance to pay for this purchase.'
})
</script>
<template>
<section class="credit-detail">
 <h3><ArrowRightLeft :size="17"/>What happened</h3>
 <p>{{explanation}}</p>
 <dl v-if="row.provider_share_minor!=null && row.credit_kind==='spent'">
  <dt>Credit applied at checkout</dt><dd>{{money(row.sale_minor)}}</dd>
  <dt>Bookboll commission</dt><dd>{{money(row.sale_fee_minor)}}</dd>
  <dt>Provider earns</dt><dd><b>{{money(row.provider_share_minor)}}</b></dd>
 </dl>
 <dl v-if="row.balance_after_minor!=null">
  <dt>Balance before</dt><dd>{{money(row.balance_after_minor-row.amount_minor)}}</dd>
  <dt>This movement</dt><dd>{{money(row.amount_minor)}}</dd>
  <dt>Balance after</dt><dd><b>{{money(row.balance_after_minor)}}</b></dd>
 </dl>
 <template v-if="row.recovery">
  <h3>Provider recovery</h3>
  <dl>
   <dt>Advanced</dt><dd>{{money(row.recovery.advanced_minor)}}</dd>
   <dt>Recovered</dt><dd>{{money(row.recovery.recovered_minor)}}</dd>
   <dt>Still owed</dt><dd>{{money(row.recovery.owed_minor)}}</dd>
  </dl>
  <router-link v-if="row.payment_id && can(CAP.VIEW_PAYMENTS)" :to="{path:'/payments',query:{payment:row.payment_id}}" @click="$emit('navigate')">View original refund {{row.recovery.refund_id ? '#'+row.recovery.refund_id : 'payment'}} <ArrowUpRight :size="14"/></router-link>
 </template>
 <h3>Related records</h3>
 <nav>
  <router-link v-if="row.customer_id && can(CAP.VIEW_CUSTOMER_WALLETS)" :to="{path:'/customer-wallets',query:{customer:row.customer_id}}">Customer wallet · Credit #{{row.credit_id}} <ArrowUpRight/></router-link>
  <router-link v-if="row.business_id && (can(CAP.VIEW_WALLET)||can(CAP.MANAGE_PAYOUTS))" :to="{path:'/payment-setup',query:{payouts:1,business:row.business_id}}">{{row.provider_name||'Provider'}} · Wallet <ArrowUpRight/></router-link>
  <router-link v-if="row.source_payment_id && can(CAP.VIEW_PAYMENTS)" :to="{path:'/payments',query:{payment:row.source_payment_id}}">Original payment #{{row.source_payment_id}} <ArrowUpRight/></router-link>
 </nav>
 <RecordLinks :booking-id="row.booking_id" :booking-ref="row.booking_ref" :member-id="row.member_id" :payment-id="row.credit_payment_id || (row.payment_id!==row.source_payment_id?row.payment_id:null)" current="treasury" @navigate="$emit('navigate')"/>
</section>
</template>
<style scoped>
.credit-detail h3{display:flex;align-items:center;gap:9px}.credit-detail p{font-size:14px;line-height:1.6;color:var(--text-secondary);margin:0 0 20px}.credit-detail dl{padding:16px;border-radius:10px;background:var(--bg);margin-bottom:20px;font-variant-numeric:tabular-nums}.credit-detail nav{display:flex;flex-wrap:wrap;gap:8px}.credit-detail nav a{display:inline-flex;align-items:center;gap:5px;padding:10px 12px;background:color-mix(in srgb,var(--primary) 8%,var(--surface));border-radius:8px;color:var(--primary);font-size:13px;overflow-wrap:anywhere}.credit-detail nav svg{width:15px;height:15px;flex-shrink:0}
</style>
