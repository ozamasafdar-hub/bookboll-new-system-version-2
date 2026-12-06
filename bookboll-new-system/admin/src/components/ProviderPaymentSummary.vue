<script setup>
import { computed } from 'vue'
import { money } from '../lib/paymentReport.js'
import RecordLinks from './RecordLinks.vue'
import PaymentCostBreakdown from './PaymentCostBreakdown.vue'
import PromotionBreakdown from './PromotionBreakdown.vue'
const props=defineProps({payment:{type:Object,required:true},refund:Object, platform:Boolean, share:Object,costs:Array})
const directPending=computed(()=>props.payment.method!=='online'&&!props.payment.is_adjustment&&props.payment.pending_amount>0)
const emit=defineEmits(['booking','navigate'])
const bookingRow=b=>b.allocations.find(r=>r.can_view_booking!==false)||b.allocations[0]
</script>
<template>
 <section class="provider-payment-summary" :aria-label="platform ? 'Provider payment breakdown' : 'Your payment breakdown'">
  <h3>{{payment.is_adjustment?'Booking adjustment':platform?'Provider payment breakdown':'Your payment breakdown'}}</h3>
  <PromotionBreakdown :promotion="payment.allocations?.find(row=>row.promotion)?.promotion" :currency="payment.currency"/>
  <dl v-if="directPending" class="provider-collection-summary"><div><dt>Already collected</dt><dd>{{money(payment.collected_amount,payment.currency)}}</dd></div><div class="provider-net"><dt>Due at the venue</dt><dd>{{money(payment.pending_amount,payment.currency)}}</dd></div></dl>
  <dl v-else>
   <div v-if="!payment.is_adjustment"><dt>{{payment.pending_amount && !payment.collected_amount?'Payment due':'Customer payment'}}</dt><dd>{{money(payment.amount,payment.currency)}}</dd></div>
   <div v-if="payment.pending_amount && payment.collected_amount"><dt>Collected so far</dt><dd>{{money(payment.collected_amount,payment.currency)}}</dd></div>
   <div v-if="payment.uncollected_amount"><dt>{{payment.status==='cancelled'?'Cancelled, not collected':'Not yet received'}}</dt><dd>−{{money(payment.uncollected_amount,payment.currency)}}</dd></div>
   <div v-if="payment.refunded_amount"><dt>Refunded to customer</dt><dd>−{{money(payment.refunded_amount,payment.currency)}}</dd></div>
   <div v-if="payment.fee_amount"><dt>{{refund?.retains_bookboll_fee?'Bookboll fee · earlier refund policy':'Bookboll fee'}}</dt><dd>−{{money(payment.fee_amount,payment.currency)}}</dd></div>
   <div v-if="share?.category==='provider_online' && share.status==='paid'"><dt>Provider share before gateway fees</dt><dd>{{ money(share.amount, share.currency) }}</dd></div>
   <div v-if="payment.processing_amount||payment.processing_pending||share?.gateway_fee"><dt>Processing and dispute costs</dt><dd>{{payment.processing_pending?'Awaiting Stripe confirmation':(share?.gateway_fee?.converted?'≈ ':'')+'−'+money(payment.processing_amount,payment.currency)}}</dd></div>
   <div class="provider-net"><dt>{{platform?'Provider net earnings':'Your net earnings'}}</dt><dd>{{payment.net_amount==null?'Needs review':money(payment.net_amount,payment.currency)}}</dd></div>
   <div v-if="payment.pending_amount"><dt>Your amount still to collect</dt><dd>{{money(payment.pending_amount,payment.currency)}}</dd></div>
  </dl>
  <PaymentCostBreakdown :costs="costs"/>
  <p v-if="directPending">Record the amount when it is received for this booking. Other bookings have their own arrival payment records.</p>
  <p v-else-if="payment.processing_pending">The net amount is provisional until Stripe confirms its processing fee.</p>
  <p v-else-if="payment.title==='Online deposit'">Bookboll takes the agreed booking fee from this deposit and covers its Stripe charge. Any provider share above that fee goes into the online wallet.</p>
  <p v-else-if="payment.method==='online'">These amounts use the payment currency. The provider wallet shows settlement amounts and bank payouts.</p>
  <p v-else-if="payment.is_adjustment">This charge reduces your online wallet. It is kept on its recorded date, separately from the customer’s payment.</p>
  <p v-else>Collected directly by your business. Any staff-booking fee is deducted from your online wallet.</p>
 </section>
 <section v-if="payment.booking_count" class="provider-payment-bookings" aria-label="Bookings in this payment">
  <h3>{{payment.booking_count===1?'Booking':'Bookings in this payment'}}</h3>
  <article v-for="b in payment.bookings" :key="b.id">
   <div><strong>{{b.listing_name||b.venue_name}}</strong><p>{{b.venue_name}}</p><small>{{b.reference}}</small></div>
   <button v-if="bookingRow(b).can_view_booking!==false" class="btn primary" @click="emit('booking',bookingRow(b))">View booking</button>
   <RecordLinks :booking-id="b.id" :booking-ref="b.reference" :payment-id="payment.source_payment_id" current="payment" hide-booking @navigate="emit('navigate')"/>
  </article>
 </section>
</template>
<style scoped>
.provider-payment-summary,.provider-payment-bookings{padding:22px 0;border-top:1px solid var(--border)}h3{font-size:15px;margin:0 0 16px}dl{margin:0}dl>div{display:flex;justify-content:space-between;gap:24px;padding:9px 0;font-size:13px;line-height:1.5}dt{color:var(--text-secondary)}dd{margin:0;font-weight:600;text-align:right;font-variant-numeric:tabular-nums}.provider-net{border-top:1px solid var(--border);margin-top:8px;padding-top:16px!important}.provider-net dt,.provider-net dd{color:var(--text);font-weight:700;font-size:15px}p{color:var(--text-muted);font-size:12px;line-height:1.65;margin:12px 0 0}.provider-payment-bookings article{display:flex;align-items:center;flex-wrap:wrap;gap:10px 16px;padding:16px 0;border-top:1px solid var(--border)}article>div{flex:1;min-width:160px}article strong{font-size:14px}article p{margin:4px 0}article small{color:var(--text-muted)}article .record-links{flex-basis:100%;margin:0}article .btn{font-size:12px}
</style>
